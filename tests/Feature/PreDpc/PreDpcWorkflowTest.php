<?php

declare(strict_types=1);

namespace Tests\Feature\PreDpc;

use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\Dpc\Models\VacancyPosition;
use App\Domain\Dpc\Services\VacancyMasterService;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\Master\Models\PayScale;
use App\Domain\Master\Models\RecruitmentRule;
use App\Domain\Notification\Services\NewItemTracker;
use App\Domain\PreDpc\Enums\PreDpcStatus;
use App\Domain\PreDpc\Models\PreDpcProposal;
use App\Domain\PreDpc\Models\PreDpcSectionAgreement;
use App\Domain\PreDpc\Services\PreDpcProposalService;
use App\Domain\Shared\Workflow\WorkflowException;
use App\Domain\Shared\Workflow\WorkflowTransition;
use App\Enums\MasterStatus;
use App\Enums\Role;
use App\Enums\ServiceClass;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\OpensPreDpcs;
use Tests\Concerns\PrescribesQualifications;
use Tests\Concerns\UsesPptPromotionRules;
use Tests\TestCase;

/**
 * The Pre-DPC lifecycle as one promotion exercise (PPT S7–S11, reshaped by change
 * items 8–11 on 2026-08-24).
 *
 * The exercise-level rules — the DPC Year, the single active approved proposal per
 * exercise, the Pre-DPC Number, and item 5's auto-population — are asserted in
 * {@see PreDpcExerciseTest}. This file is the workflow: draft, submit, approve,
 * return, cancel, amend, and what approval projects.
 */
class PreDpcWorkflowTest extends TestCase
{
    use OpensPreDpcs;
    use PrescribesQualifications;
    use RefreshDatabase;
    use UsesPptPromotionRules;

    private Department $department;

    private User $ao;

    private User $ah;

    /** The Department Admin, who builds and sends the Pre-DPC (2026-12-08). */
    private User $da;

    private DepartmentPost $fromPost;

    private DepartmentPost $toPost;

    private PayScale $feederScale;

    protected function setUp(): void
    {
        parent::setUp();
        // Not about the Vacancy Management record that goes with a submission (CombinedPreDpcVacancyTest).
        config(['dpc.pre_dpc_submission.with_vacancy' => false]);
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->department = Department::query()->create(['code' => 'HE', 'name' => 'Higher Education Department', 'status' => 'active']);
        $this->ao = User::factory()->assignedTo($this->department, Role::AuthorizedOfficer)->create();
        $this->ah = User::factory()->assignedTo($this->department, Role::AdministrativeHead)->create();
        $this->da = $this->departmentAdminOf((int) $this->department->id);

        $scale = PayScale::query()->create([
            'code' => 'L12', 'label' => 'Level-12 (₹56,100)', 'minimum_pay' => 78800, 'status' => MasterStatus::Active->value,
        ]);
        // A feeder is on a lower scale (MoM of 2026-10-29).
        $this->feederScale = PayScale::query()->create([
            'code' => 'L10', 'label' => 'Level-10', 'minimum_pay' => 56100, 'status' => MasterStatus::Active->value,
        ]);

        /*
         | Both posts must exist before a proposal can name them, and that is the
         | order of operations the reshape introduced: a Pre-DPC no longer *mints*
         | a post on approval, it points at one the CGPSC Administrator registered
         | (change items 1 and 8-11).
         |
         | The two derived values are set here so the auto-population has something
         | real to derive: the Promotion To Post carries the pay scale and class,
         | the Promotion From Post carries the promotion duration.
         */
        $this->fromPost = DepartmentPost::query()->create([
            'department_id' => $this->department->id,
            'name' => 'Under Secretary',
            'class_level' => 'I',
            'pay_scale_id' => $this->feederScale->id,
            'promotion_duration_years' => 5, 'retirement_age' => 62,
            'status' => MasterStatus::Active->value,
        ]);

        $this->toPost = DepartmentPost::query()->create([
            'department_id' => $this->department->id,
            'name' => 'Deputy Secretary',
            'class_level' => 'I',
            'pay_scale_id' => $scale->id,
            'status' => MasterStatus::Active->value,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_replace([
            'cr_channel_count' => '3', // officers in the CR channel (2026-11-30)
            'declaration' => '1', // the preparer's declaration (2026-10-30)
            'dpc_year' => 2026,
            'promotion_to_post_id' => $this->toPost->id,
            'direct_recruitment_pct' => 0,
            'promotion_recruitment_pct' => 100,

            // One Promotion From Post taking the whole promotion quota. An order may
            // name several — `PreDpcExerciseTest` covers that — but a workflow test
            // wants the simplest order that is valid.
            'promotion_sources' => [
                [
                    'promotion_from_post_id' => $this->fromPost->id,
                    'promotion_percentage' => 100,
                    'min_experience_years' => 5,
                    'cr_years' => 5, 'qualifying_total' => 25,
                    'qualification_ids' => $this->qualificationIds(),
                ],
            ],

            'government_order_number' => 'GO/2026/HE/1',
            'effective_from' => '2026-01-01',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function draft(array $overrides = []): PreDpcProposal
    {
        $this->storePreDpc($this->ao, $this->payload($overrides));

        return PreDpcProposal::query()->latest('id')->firstOrFail();
    }

    /**
     * The opened draft renders with its year fixed (A1, 2026-10-26) and its
     * Promotion To Post open to the Department Admin (2026-12-15): a draft never
     * sent, nothing yet saved against the post.
     */
    public function test_the_opened_draft_renders_with_its_year_locked_and_its_post_changeable(): void
    {
        $this->autoSeniorityLists = false; // as the app: no list until one is uploaded
        $opened = $this->openPreDpc($this->ao, 2026, $this->toPost->id);

        $page = (string) $this->actingAs($this->da)->get(route('pre-dpc.edit', $opened))->assertOk()->getContent();
        $this->assertStringContainsString('name="dpc_year" readonly', $page);
        $this->assertStringNotContainsString('<input type="hidden" name="promotion_to_post_id"', $page);
        $this->assertMatchesRegularExpression('/<select[^>]*id="promotion_to_post_id"[^>]*name="promotion_to_post_id"[^>]*required/s', $page);
        $this->assertDoesNotMatchRegularExpression('/<select[^>]*id="promotion_to_post_id"[^>]*disabled/s', $page);
        $this->assertStringNotContainsString('id="to-post-locked"', $page);

        // A crafted request cannot move the year.
        $this->actingAs($this->da)->put(route('pre-dpc.update', $opened), $this->payload(['dpc_year' => 2025]));
        $this->assertSame(2026, (int) $opened->fresh()->dpc_year);
    }

    /**
     * A post the Department Admin may correct (2026-12-15): changed on a draft, and
     * the order takes the new post's own pay scale and class.
     */
    public function test_the_department_admin_changes_the_promotion_to_post_on_a_draft(): void
    {
        $this->autoSeniorityLists = false; // as the app: no list until one is uploaded
        $proposal = $this->draft();
        $other = $this->otherToPost();

        $this->actingAs($this->da)->put(route('pre-dpc.update', $proposal), $this->payload(['promotion_to_post_id' => $other->id]))
            ->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertSame($other->id, $fresh->promotion_to_post_id);
        $this->assertSame($other->pay_scale_id, $fresh->pay_scale_id);
        $this->assertSame(2026, (int) $fresh->dpc_year);
    }

    /**
     * Each thing that fixes the post (2026-12-15), and what does not: an empty
     * Vacancy Management record, opened by saving the details.
     */
    public function test_the_promotion_to_post_is_fixed_once_anything_hangs_on_it(): void
    {
        $this->autoSeniorityLists = false; // as the app: no list until one is uploaded
        $service = app(PreDpcProposalService::class);
        $vacancies = app(VacancyMasterService::class);
        $other = $this->otherToPost();

        // An empty record, opened by saving the details, does not fix it.
        $proposal = $this->draft();
        $vacancies->openDraft($this->department, $this->toPost, 2026, $this->da);
        $this->assertNotNull($vacancies->recordForPreDpc($proposal->fresh()));
        $this->assertTrue($service->promotionToPostChangeable($proposal->fresh()));

        // A figure saved on it does.
        $vacancies->recordForPreDpc($proposal->fresh())?->forceFill(['sanctioned_strength' => 4])->save();
        $this->assertLocked($proposal, $other);

        // A "Post promoted to" seniority list does.
        VacancyPosition::query()->update(['sanctioned_strength' => null]);
        $this->assertTrue($service->promotionToPostChangeable($proposal->fresh()));
        Storage::fake((string) config('dpc.documents.disk', 'local'));
        $this->actingAs($this->da)->put(route('pre-dpc.update', $proposal), $this->payload([
            'seniority_to' => UploadedFile::fake()->create('seniority.pdf', 20, 'application/pdf'),
        ]))->assertSessionHasNoErrors();
        $this->assertLocked($proposal, $other);

        // Sent once and returned: fixed, though it is editable again.
        $returned = $this->draft(['government_order_number' => 'GO/2026/HE/2', 'promotion_to_post_id' => $this->thirdToPost()->id]);
        $this->assertTrue($service->promotionToPostChangeable($returned->fresh()));
        $returned->forceFill(['status' => PreDpcStatus::Returned->value])->save();
        $this->assertFalse($service->promotionToPostChangeable($returned->fresh()));

        // An amendment of an approved order: fixed.
        $returned->forceFill(['status' => PreDpcStatus::Draft->value, 'parent_version_id' => $proposal->id])->save();
        $this->assertFalse($service->promotionToPostChangeable($returned->fresh()));
    }

    /**
     * The service judges it again under the row lock: a change that raced the
     * figures being saved is refused, not written.
     */
    public function test_the_service_refuses_a_post_change_once_it_is_fixed(): void
    {
        $this->autoSeniorityLists = false; // as the app: no list until one is uploaded
        $proposal = $this->draft();
        $proposal->forceFill(['status' => PreDpcStatus::Returned->value])->save();

        try {
            app(PreDpcProposalService::class)->updateDraft($proposal->fresh(), $this->payload(['promotion_to_post_id' => $this->otherToPost()->id]));
            $this->fail('A fixed post was changed.');
        } catch (WorkflowException $e) {
            $this->assertSame(__('predpc.validation.to_post_locked'), $e->getMessage());
            $this->assertSame('promotion_to_post_id', $e->field);
        }

        $this->assertSame($this->toPost->id, $proposal->fresh()->promotion_to_post_id);
    }

    /**
     * A returned Pre-DPC keeps its post, and the Department Admin's other corrections
     * go through as before — with the post the form posts, and with a crafted one,
     * which is put back to the stored post rather than refusing the correction.
     */
    public function test_a_returned_pre_dpc_takes_its_other_corrections_with_its_post_fixed(): void
    {
        $this->autoSeniorityLists = false; // as the app: no list until one is uploaded
        $proposal = $this->draft();
        $proposal->forceFill(['status' => PreDpcStatus::Returned->value, 'submitted_at' => now()])->save();

        $this->actingAs($this->da)->put(route('pre-dpc.update', $proposal), $this->payload([
            'government_order_number' => 'GO/2026/HE/1-CORRECTED',
        ]))->assertSessionHasNoErrors();
        $fresh = $proposal->fresh();
        $this->assertSame('GO/2026/HE/1-CORRECTED', $fresh->government_order_number);
        $this->assertSame($this->toPost->id, $fresh->promotion_to_post_id);
        $this->assertSame(PreDpcStatus::Returned, $fresh->status);

        $this->actingAs($this->da)->put(route('pre-dpc.update', $proposal), $this->payload([
            'promotion_to_post_id' => $this->otherToPost()->id,
            'government_order_number' => 'GO/2026/HE/1-SECOND',
        ]))->assertSessionHasNoErrors();
        $fresh = $proposal->fresh();
        $this->assertSame('GO/2026/HE/1-SECOND', $fresh->government_order_number);
        $this->assertSame($this->toPost->id, $fresh->promotion_to_post_id);
        $this->assertSame($this->toPost->pay_scale_id, $fresh->pay_scale_id);
    }

    private function assertLocked(PreDpcProposal $proposal, DepartmentPost $other): void
    {
        $this->assertFalse(app(PreDpcProposalService::class)->promotionToPostChangeable($proposal->fresh()));

        $page = (string) $this->actingAs($this->da)->get(route('pre-dpc.edit', $proposal))->assertOk()->getContent();
        $this->assertStringContainsString('<input type="hidden" name="promotion_to_post_id" value="'.$this->toPost->id.'">', $page);
        $this->assertMatchesRegularExpression('/<select[^>]*id="promotion_to_post_id"[^>]*disabled/s', $page);
        $this->assertStringContainsString('id="to-post-locked"', $page);

        // A crafted request cannot move it either.
        $this->actingAs($this->da)->put(route('pre-dpc.update', $proposal), $this->payload(['promotion_to_post_id' => $other->id]));
        $this->assertSame($this->toPost->id, $proposal->fresh()->promotion_to_post_id);
    }

    private function otherToPost(): DepartmentPost
    {
        return DepartmentPost::query()->firstOrCreate(['department_id' => $this->department->id, 'name' => 'Joint Secretary'], [
            'class_level' => 'I', 'pay_scale_id' => $this->toPost->pay_scale_id, 'status' => MasterStatus::Active->value,
        ]);
    }

    private function thirdToPost(): DepartmentPost
    {
        return DepartmentPost::query()->firstOrCreate(['department_id' => $this->department->id, 'name' => 'Additional Secretary'], [
            'class_level' => 'I', 'pay_scale_id' => $this->toPost->pay_scale_id, 'status' => MasterStatus::Active->value,
        ]);
    }

    // -------------------------------------------- deleting a draft (2026-09-06)

    /**
     * > *Give an option to delete a draft Pre-DPC. However we will always make it a
     * > soft delete, and only a draft Pre-DPC can be deleted.*
     *
     * Both halves are asserted, because the second is the one that can silently
     * stop holding: a hard delete looks identical from the screen.
     */
    public function test_the_officer_deletes_a_draft_and_the_row_is_kept(): void
    {
        $proposal = $this->draft();
        $number = $proposal->pre_dpc_number;

        // Back to the Department Admin's own Pre-DPC list, which opens (UAT,
        // 2026-12-16): pre-dpc.index is the AO's list and refused the Department Admin,
        // so a delete that had worked ended on an error page.
        $list = route('department.allotments.index', ['view' => 'pre-dpc']);

        $this->actingAs($this->da)
            ->delete(route('pre-dpc.destroy', $proposal))
            ->assertRedirect($list);

        $this->actingAs($this->da)->get($list)
            ->assertOk()
            ->assertSee(__('predpc.show.draft_deleted', ['number' => $number]), escape: false);

        // Gone from every ordinary query...
        $this->assertNull(PreDpcProposal::query()->find($proposal->id));

        // ...and still on the record, with the number it drew from the department's
        // sequence. A number issued and then vanished would leave a hole in the
        // series that nobody could account for.
        $kept = PreDpcProposal::withTrashed()->findOrFail($proposal->id);

        $this->assertNotNull($kept->deleted_at);
        $this->assertSame($number, $kept->pre_dpc_number);

        // The feeders stay attached to it — they carry no `deleted_at` of their own,
        // so removing them would have been the hard delete the instruction rules out.
        $this->assertSame(1, $kept->promotionSources()->count());
    }

    /**
     * A deleted draft is deleted (2026-11-03): the same exercise may be drafted
     * again, as version 1, and the deleted draft stays on the record.
     */
    public function test_the_same_exercise_may_be_drafted_again_after_its_draft_is_deleted(): void
    {
        $deleted = $this->draft();
        $this->actingAs($this->da)->delete(route('pre-dpc.destroy', $deleted))->assertRedirect(route('department.allotments.index', ['view' => 'pre-dpc']));

        $again = $this->draft();

        $this->assertNotSame($deleted->id, $again->id);
        $this->assertSame(1, (int) $again->version);
        $this->assertNotSame($deleted->pre_dpc_number, $again->pre_dpc_number);
        $this->assertSoftDeleted($deleted);
    }

    /**
     * Effective On is always 1 January of the DPC year (2026-11-04): a date posted
     * by the form is not kept, and the form shows it without a field to change it.
     */
    public function test_effective_on_is_always_the_first_of_january_of_the_dpc_year(): void
    {
        $proposal = $this->draft(['effective_from' => '2026-05-17']);
        $this->assertSame('2026-01-01', $proposal->fresh()->effective_from?->toDateString());

        $this->actingAs($this->da)->get(route('pre-dpc.edit', $proposal))->assertOk()
            ->assertSee('value="01-01-2026"', false)
            ->assertDontSee('name="effective_from"', false)
            ->assertSee(__('predpc.form.effective_on_rule'));
    }

    public function test_the_deletion_is_recorded(): void
    {
        $proposal = $this->draft();

        $this->actingAs($this->da)->delete(route('pre-dpc.destroy', $proposal));

        $this->assertDatabaseHas('activity_timelines', [
            'event' => 'pre_dpc.deleted',
            'subject_id' => $proposal->id,
        ]);
    }

    /**
     * Everything past draft is cancelled, not deleted.
     *
     * A submitted proposal is with the Administrative Head; an approved one is a
     * Government Order. Neither is the officer's to discard.
     */
    public function test_only_a_draft_may_be_deleted(): void
    {
        $proposal = $this->draft();
        $this->actingAs($this->da)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1']);

        $this->actingAs($this->da)
            ->delete(route('pre-dpc.destroy', $proposal))
            ->assertForbidden();

        $this->assertNotNull(PreDpcProposal::query()->find($proposal->id));
    }

    public function test_the_administrative_head_cannot_delete_a_draft(): void
    {
        $proposal = $this->draft();

        $this->actingAs($this->ah)
            ->delete(route('pre-dpc.destroy', $proposal))
            ->assertForbidden();

        $this->assertNotNull(PreDpcProposal::query()->find($proposal->id));
    }

    /**
     * The button is offered on a draft and on nothing else, so the screen agrees
     * with the policy rather than inviting a 403.
     */
    public function test_the_delete_button_appears_only_on_a_draft(): void
    {
        $proposal = $this->draft();

        $this->actingAs($this->da)->get(route('pre-dpc.show', $proposal))
            ->assertOk()
            ->assertSee(__('predpc.show.delete_draft'));

        $this->actingAs($this->da)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1']);

        $this->actingAs($this->da)->get(route('pre-dpc.show', $proposal))
            ->assertOk()
            ->assertDontSee(__('predpc.show.delete_draft'));
    }

    // ---------------------------------- promotion goes up (business, 2026-09-06)

    /**
     * > *A Pre-DPC always goes from a lower grade to a higher grade, never the other
     * > way. The one exemption is Class-I to Class-I, and that only to a higher pay
     * > scale. Class-II to Class-I, Class-III to Class-II — but never Class-I to
     * > Class-II.*
     *
     * **The rule existed and was asked far too late.** `PromotionHierarchyService`
     * has judged post pairs since 2026-08-27, but only `DpcCalculationService`
     * consulted it — so a Class-I into Class-II exercise could be drafted, approved
     * by the Administrative Head, raised into a DPC and populated with a seniority
     * list before anything objected. Asked here, it is refused while somebody is
     * still choosing the feeder.
     *
     * The error is on the **feeder's own field**, because a Schedule-IV post is fed
     * from several and "one of your feeders is wrong" is not actionable with five
     * rows on screen.
     */
    public function test_a_feeder_above_the_promotion_post_is_refused(): void
    {
        $lower = DepartmentPost::query()->create([
            'department_id' => $this->department->id,
            'name' => 'Section Officer',
            'class_level' => 'II',
            'status' => MasterStatus::Active->value,
        ]);

        $this->storePreDpc($this->ao, $this->payload([
            // Class-I feeding Class-II: the pair the business named as never allowed.
            'promotion_to_post_id' => $lower->id,
        ]))->assertSessionHasErrors('promotion_sources.0.promotion_from_post_id');

        // The Department Admin's draft stands; the refused form saved nothing on it.
        $this->assertSame(0, PreDpcProposal::query()->sole()->promotionSources()->count());
    }

    public function test_a_feeder_below_the_promotion_post_is_accepted(): void
    {
        $lower = DepartmentPost::query()->create([
            'department_id' => $this->department->id,
            'name' => 'Section Officer',
            'class_level' => 'II',
            'pay_scale_id' => $this->feederScale->id,
            'promotion_duration_years' => 5, 'retirement_age' => 62,
            'status' => MasterStatus::Active->value,
        ]);

        $this->storePreDpc($this->ao, $this->payload([
            'promotion_sources' => [[
                'promotion_from_post_id' => $lower->id,
                'promotion_percentage' => 100,
                'min_experience_years' => 5,
                'experience_unit' => 'years',
                'qualification_ids' => $this->qualificationIds(),
            ]],
        ]))->assertSessionHasNoErrors();
    }

    /**
     * Within one class the pay scale has to do the promoting.
     *
     * Both directions are asserted from one setup, because the difference between
     * them is a single integer — and a rule that refused *both* would be
     * indistinguishable from one that refused neither if only the failing case were
     * pinned.
     */
    public function test_a_same_class_feeder_needs_a_lower_pay_scale_than_the_post_it_feeds(): void
    {
        $lowerScale = PayScale::query()->create([
            'code' => 'L11', 'label' => 'Level-11', 'level' => 11, 'minimum_pay' => 67700, 'status' => MasterStatus::Active->value,
        ]);
        $sameScale = PayScale::query()->create([
            'code' => 'L13', 'label' => 'Level-13', 'level' => 13, 'minimum_pay' => 123100, 'status' => MasterStatus::Active->value,
        ]);

        $this->toPost->forceFill(['pay_scale_id' => $sameScale->id])->save();

        // Same class, same scale — not a promotion at all.
        $this->fromPost->forceFill(['pay_scale_id' => $sameScale->id])->save();

        $this->storePreDpc($this->ao, $this->payload())
            ->assertSessionHasErrors('promotion_sources.0.promotion_from_post_id');

        // Same class, lower scale — the Class-I to Class-I exemption.
        $this->fromPost->forceFill(['pay_scale_id' => $lowerScale->id])->save();

        $this->storePreDpc($this->ao, $this->payload())
            ->assertSessionHasNoErrors();
    }

    /**
     * Only from a lower pay scale to a higher one, on the entry pay (MoM of
     * 2026-10-29) — even from a lower class.
     */
    public function test_a_promotion_must_rise_in_pay_scale(): void
    {
        $higher = PayScale::query()->create(['code' => 'L14', 'label' => 'Level-14', 'minimum_pay' => 144200, 'status' => MasterStatus::Active->value]);
        $feeder = DepartmentPost::query()->create([
            'department_id' => $this->department->id, 'name' => 'Section Officer', 'class_level' => 'II',
            'pay_scale_id' => $higher->id, 'promotion_duration_years' => 5, 'retirement_age' => 62, 'status' => MasterStatus::Active->value,
        ]);

        $this->storePreDpc($this->ao, $this->payload(['promotion_sources' => [[
            'promotion_from_post_id' => $feeder->id, 'promotion_percentage' => 100, 'min_experience_years' => 5,
            'experience_unit' => 'years', 'qualification_ids' => $this->qualificationIds(),
        ]]]))->assertSessionHasErrors(['promotion_sources.0.promotion_from_post_id' => __('predpc.validation.pay_scale_not_higher', [
            'from' => 'Section Officer', 'from_scale' => 'Level-14', 'to' => 'Deputy Secretary', 'to_scale' => 'Level-12 (₹56,100)',
        ])]);
    }

    public function test_a_post_without_a_pay_scale_is_refused(): void
    {
        $this->fromPost->forceFill(['pay_scale_id' => null])->save();

        $this->storePreDpc($this->ao, $this->payload())
            ->assertSessionHasErrors(['promotion_sources.0.promotion_from_post_id' => __('predpc.validation.pay_scale_not_mapped', ['post' => 'Under Secretary'])]);
    }

    /**
     * The summary states the class and pay scale of the post being promoted *into*
     * (business instruction, 2026-09-06).
     *
     * The card carried only the feeders' figures until then — correct for judging
     * eligibility, and confusing beside the Promotion To Post named two lines above
     * it, because the class and scale on display belonged to a different post.
     */
    /**
     * The Bharti Niyam PDF is uploaded with the Pre-DPC, and the AO's declaration is
     * on the Pre-DPC page itself, carried to the eSign screen (2026-10-30).
     */
    /**
     * MoM of 27 November 2026, point 3: the Updated Recruitment Rules PDF carries its
     * title — required with the PDF, and before submitting.
     */
    public function test_the_rules_document_needs_its_title(): void
    {
        Storage::fake((string) config('dpc.documents.disk', 'local'));
        $proposal = $this->draft();

        // A PDF without a title: refused.
        $this->actingAs($this->da)->put(route('pre-dpc.update', $proposal), $this->payload([
            'rules_document' => UploadedFile::fake()->create('bharti-niyam.pdf', 30, 'application/pdf'),
        ]))->assertSessionHasErrors('rules_document_title');
        $this->assertNull($proposal->fresh()->rules_document_path);

        $this->put(route('pre-dpc.update', $proposal), $this->payload([
            'rules_document' => UploadedFile::fake()->create('bharti-niyam.pdf', 30, 'application/pdf'),
            'rules_document_title' => 'Chhattisgarh Secretariat Service Recruitment Rules, 2024',
        ]))->assertSessionHasNoErrors();
        $this->assertSame('Chhattisgarh Secretariat Service Recruitment Rules, 2024', $proposal->fresh()->rules_document_title);
        $this->get(route('pre-dpc.show', $proposal))->assertOk()->assertSee('Chhattisgarh Secretariat Service Recruitment Rules, 2024');

        // Once the PDF is on file, a later save still needs the title.
        $this->put(route('pre-dpc.update', $proposal), $this->payload(['rules_document_title' => '']))->assertSessionHasErrors('rules_document_title');

        // A PDF on file from before the title existed: the submission says so.
        DB::table('pre_dpc_proposals')->where('id', $proposal->id)->update(['rules_document_title' => null]);
        $this->assertContains(__('predpc.form.rules_document_title_required'), app(PreDpcProposalService::class)->submitBlockers($proposal->fresh()));
    }

    /**
     * MoM of 27 November 2026, point 1: the seniority list of the post promoted to and
     * of each post promoted from are uploaded on the Pre-DPC, and it is not submitted
     * without every one of them.
     */
    public function test_the_seniority_lists_are_required_one_per_post(): void
    {
        $this->autoSeniorityLists = false;
        Storage::fake((string) config('dpc.documents.disk', 'local'));
        $proposal = $this->draft();
        $fromPost = $proposal->promotionSources()->sole()->promotionFromPost;

        $blockers = app(PreDpcProposalService::class)->submitBlockers($proposal->fresh());
        $this->assertContains(__('predpc.seniority.missing_to', ['post' => $this->toPost->name]), $blockers);
        $this->assertContains(__('predpc.seniority.missing_from', ['post' => $fromPost->name]), $blockers);
        $this->actingAs($this->da)->get(route('pre-dpc.show', $proposal))->assertOk()
            ->assertSee('id="seniority-lists"', false)
            ->assertSee('data-seniority-row="to-'.$this->toPost->id.'"', false)
            ->assertSee('data-seniority-row="from-'.$fromPost->id.'"', false);
        $this->post(route('pre-dpc.submit', $proposal), ['declaration' => '1']);
        $this->assertSame(PreDpcStatus::Draft, $proposal->fresh()->status);

        // Only a PDF, and only of a post this Pre-DPC names.
        $this->post(route('pre-dpc.seniority-lists.store', $proposal), ['kind' => 'to', 'department_post_id' => $this->toPost->id,
            'seniority_list' => UploadedFile::fake()->create('list.xlsx', 30, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')])->assertSessionHasErrors('seniority_list');
        $this->post(route('pre-dpc.seniority-lists.store', $proposal), ['kind' => 'to', 'department_post_id' => $fromPost->id,
            'seniority_list' => UploadedFile::fake()->create('wrong.pdf', 30, 'application/pdf')])->assertStatus(422);

        $this->post(route('pre-dpc.seniority-lists.store', $proposal), ['kind' => 'to', 'department_post_id' => $this->toPost->id,
            'seniority_list' => UploadedFile::fake()->create('seniority-to.pdf', 30, 'application/pdf')])->assertSessionHasNoErrors();
        $this->post(route('pre-dpc.seniority-lists.store', $proposal), ['kind' => 'from', 'department_post_id' => $fromPost->id,
            'seniority_list' => UploadedFile::fake()->create('seniority-from.pdf', 30, 'application/pdf')])->assertSessionHasNoErrors();
        // Replaced, not added.
        $this->post(route('pre-dpc.seniority-lists.store', $proposal), ['kind' => 'from', 'department_post_id' => $fromPost->id,
            'seniority_list' => UploadedFile::fake()->create('seniority-from-v2.pdf', 30, 'application/pdf')])->assertSessionHasNoErrors();
        $this->assertSame(2, $proposal->seniorityLists()->count());

        $this->assertSame([], array_values(array_filter(app(PreDpcProposalService::class)->submitBlockers($proposal->fresh()), fn (string $b): bool => str_contains($b, 'seniority'))));
        $list = $proposal->seniorityLists()->where('kind', 'from')->sole();
        $this->assertSame('seniority-from-v2.pdf', $list->original_name);
        $this->get(route('pre-dpc.seniority-list', [$proposal, $list]))->assertOk();
        $this->get(route('pre-dpc.show', $proposal))->assertSee('seniority-from-v2.pdf')->assertDontSee('data-seniority-missing', false);

        // Somebody outside the Pre-DPC uploads nothing.
        $this->actingAs(User::factory()->create())->post(route('pre-dpc.seniority-lists.store', $proposal), ['kind' => 'to', 'department_post_id' => $this->toPost->id,
            'seniority_list' => UploadedFile::fake()->create('x.pdf', 30, 'application/pdf')])->assertForbidden();
    }

    /**
     * MoM of 27 November 2026, point 1: the lists are uploaded on the Pre-DPC form
     * itself, as it is filled in — the post promoted to under its own field, each
     * Promotion From Post in its own row.
     */
    public function test_the_seniority_lists_are_uploaded_on_the_form(): void
    {
        $this->autoSeniorityLists = false;
        Storage::fake((string) config('dpc.documents.disk', 'local'));
        $proposal = $this->draft();
        $fromPost = $proposal->promotionSources()->sole()->promotionFromPost;

        $this->actingAs($this->da)->get(route('pre-dpc.edit', $proposal))->assertOk()
            ->assertSee('name="seniority_to"', false)->assertSee('name="promotion_sources[0][seniority_list]"', false);

        $payload = $this->payload();
        $payload['seniority_to'] = UploadedFile::fake()->create('to-list.pdf', 30, 'application/pdf');
        $payload['promotion_sources'][0]['seniority_list'] = UploadedFile::fake()->create('from-list.pdf', 30, 'application/pdf');
        $this->put(route('pre-dpc.update', $proposal), $payload)->assertSessionHasNoErrors();

        $lists = $proposal->seniorityLists()->get();
        $this->assertSame('to-list.pdf', $lists->firstWhere('kind', 'to')?->original_name);
        $this->assertSame((int) $this->toPost->id, (int) $lists->firstWhere('kind', 'to')?->department_post_id);
        $this->assertSame('from-list.pdf', $lists->firstWhere('kind', 'from')?->original_name);
        $this->assertSame((int) $fromPost->id, (int) $lists->firstWhere('kind', 'from')?->department_post_id);
        $this->assertSame([], array_values(array_filter(app(PreDpcProposalService::class)->submitBlockers($proposal->fresh()), fn (string $b): bool => str_contains($b, 'seniority'))));

        // The form shows what is on file; a save without new files keeps it.
        $this->get(route('pre-dpc.edit', $proposal))->assertSee('to-list.pdf')->assertSee('from-list.pdf');
        $this->put(route('pre-dpc.update', $proposal), $this->payload())->assertSessionHasNoErrors();
        $this->assertSame(2, $proposal->seniorityLists()->count());

        // Only PDFs.
        $bad = $this->payload();
        $bad['promotion_sources'][0]['seniority_list'] = UploadedFile::fake()->create('list.xlsx', 30, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->put(route('pre-dpc.update', $proposal), $bad)->assertSessionHasErrors('promotion_sources.0.seniority_list');
    }

    public function test_the_rules_document_is_uploaded_and_the_declaration_is_on_the_page(): void
    {
        Storage::fake((string) config('dpc.documents.disk', 'local'));
        $proposal = $this->draft();

        $this->actingAs($this->da)->put(route('pre-dpc.update', $proposal), $this->payload([
            'rules_document' => UploadedFile::fake()->create('bharti-niyam.pdf', 30, 'application/pdf'),
            'rules_document_title' => 'Bharti Niyam',
        ]))->assertSessionHasNoErrors();

        $proposal->refresh();
        $this->assertSame('bharti-niyam.pdf', $proposal->rules_document_name);
        $this->assertNotNull($proposal->prepared_declaration_at, 'The preparer declares with each save.');

        // No save without the declaration, which the form shows (2026-10-30).
        $this->put(route('pre-dpc.update', $proposal), $this->payload(['declaration' => '']))->assertSessionHasErrors('declaration');
        $this->get(route('pre-dpc.edit', $proposal))->assertOk()->assertSee('id="pre-dpc-form-declaration"', false);
        $this->get(route('pre-dpc.rules-document', $proposal))->assertOk();
        $this->get(route('pre-dpc.edit', $proposal))->assertOk()->assertSee('bharti-niyam.pdf');

        // Sent from its own tab only (2026-12-15): the details page links there.
        $this->get(route('pre-dpc.show', $proposal))->assertOk()
            ->assertDontSee('id="pre-dpc-declaration"', false)
            ->assertSee('href="'.route('pre-dpc.send', $proposal).'#pre-dpc-declaration" class="btn btn-success btn-sm" id="pre-dpc-go-to-send"', false)
            ->assertSee('data-pre-dpc-tab="send"', false);
        $this->get(route('pre-dpc.send', $proposal))->assertOk()
            ->assertSee('id="pre-dpc-declaration"', false)
            ->assertSee(config('dpc.declarations.pre_dpc_submit.hi'))
            ->assertSee(config('dpc.declarations.pre_dpc_submit.en'));
        $this->get(route('esign.show', ['kind' => 'pre-dpc-submit', 'uuid' => $proposal->uuid, 'declaration' => '1']))->assertOk()
            ->assertSee('name="declaration" value="1" id="declaration" required checked', false);
    }

    public function test_the_summary_states_the_promotion_posts_class_and_pay_scale(): void
    {
        $proposal = $this->draft();

        $this->actingAs($this->da)->get(route('pre-dpc.show', $proposal))
            ->assertOk()
            ->assertSee(__('predpc.show.class_of_promotion_post'))
            ->assertSee(__('predpc.show.pay_scale_of_promotion_post'))
            ->assertSee('Level-12 (₹56,100)');
    }

    /**
     * The qualification field is a searchable checkbox multiselect, and is still a
     * `<select multiple name="…[]">` underneath (business instruction, 2026-09-06).
     *
     * Both halves matter. `data-multiselect` is what
     * public/js/multiselect-dropdown.js enhances, so without it the officer is back
     * to ctrl-clicking a scrolling list; `multiple` and the `[]` name are what make
     * the posted payload an array, so a field that lost them would silently record
     * one qualification where the feeder accepts several.
     *
     * `data-searchable` is asserted *absent* on purpose: that is the single-value
     * enhancement, and it collapses a multiple select to one option.
     */
    public function test_the_qualification_field_is_a_searchable_checkbox_multiselect(): void
    {
        $opened = $this->openPreDpc($this->ao, 2026, $this->toPost->id);
        $response = $this->actingAs($this->da)->get(route('pre-dpc.edit', $opened))->assertOk();

        $response->assertSee('data-multiselect', false);
        $response->assertSee('name="promotion_sources[__INDEX__][qualification_ids][]"', false);
        $response->assertSee('multiple', false);
        $response->assertDontSee('data-searchable-placeholder="', false);
    }

    /**
     * And once a post *is* chosen, the same line carries that post's own values —
     * server-rendered, so it is right with JavaScript disabled.
     */
    public function test_the_edit_form_shows_the_chosen_posts_derived_attributes(): void
    {
        $proposal = $this->draft();

        $this->actingAs($this->da)->get(route('pre-dpc.edit', $proposal))
            ->assertOk()
            ->assertSee(__('predpc.form.to_post_attributes', [
                'scale' => 'Level-12 (₹56,100)',
                'class' => ServiceClass::from('I')->label(),
            ]));
    }

    public function test_the_department_admin_creates_and_sends_a_draft(): void
    {
        $proposal = $this->draft();

        $this->assertSame(PreDpcStatus::Draft, $proposal->status);
        $this->assertSame($this->toPost->id, $proposal->promotion_to_post_id);
        $this->assertSame(2026, $proposal->dpc_year);

        // The feeder is a source row, because an order may name several.
        $this->assertSame(
            [$this->fromPost->id],
            $proposal->promotionSources->pluck('promotion_from_post_id')->all(),
        );

        $this->actingAs($this->da)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1'])
            ->assertRedirect(route('pre-dpc.show', $proposal));

        $this->assertSame(PreDpcStatus::Submitted, $proposal->fresh()->status);
        $this->assertTrue(WorkflowTransition::query()->where('event', 'submit')->where('subject_id', $proposal->id)->exists());
        $this->assertDatabaseHas('activity_timelines', ['event' => 'pre_dpc.submit', 'subject_id' => $proposal->id]);
    }

    /**
     * Item 5: the derived values are stored from the posts, and are stored even
     * though the request never mentioned them.
     *
     * **Each from the post it describes.** The order's Pay Scale and Class describe
     * the post being *filled*. Until 2026-08-26 the committee member-level rule read
     * `class_level` as the class of
     * the promotion post (item 16), so they cannot mean anything else. The
     * qualifying service is the feeder's, because that is the post an officer
     * actually serves on.
     */
    public function test_the_pay_scale_and_class_come_from_the_posts_and_no_promotion_duration_is_taken(): void
    {
        $proposal = $this->draft();

        $this->assertSame($this->toPost->pay_scale_id, $proposal->pay_scale_id, 'Pay Scale must come from the Promotion To Post.');
        $this->assertSame('I', $proposal->class_level?->value, 'Class must come from the Promotion To Post.');
        // Removed by the CGPSC (2026-12-06), though the feeder's older mapping has 5.
        $this->assertSame(5, $this->fromPost->fresh()->promotion_duration_years);
        $this->assertNull($proposal->promotionSources->firstOrFail()->promotion_duration_years);
    }

    /**
     * A crafted request cannot sanction terms the master does not hold.
     */
    public function test_derived_values_in_the_request_are_ignored(): void
    {
        $other = PayScale::query()->create(['code' => 'L14', 'label' => 'Level-14', 'status' => MasterStatus::Active->value]);

        $proposal = $this->draft([
            'pay_scale_id' => $other->id,
            'class_level' => 'III',
            'promotion_duration_years' => 99, 'retirement_age' => 62,
        ]);

        $this->assertSame($this->toPost->pay_scale_id, $proposal->pay_scale_id);
        $this->assertSame('I', $proposal->class_level?->value);
        $this->assertNull($proposal->promotionSources->firstOrFail()->promotion_duration_years, 'A posted 99 is ignored too.');
    }

    public function test_the_aos_accept_signs_activates_and_projects_the_recruitment_rule(): void
    {
        $proposal = $this->draft();
        $this->actingAs($this->da)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1']);

        $this->agreePreDpc($proposal, $this->ao);
        $this->actingAs($this->ao)->post(route('pre-dpc.approve', $proposal))
            ->assertRedirect(route('pre-dpc.show', $proposal));

        $proposal->refresh();
        $this->assertSame(PreDpcStatus::Approved, $proposal->status);
        $this->assertTrue($proposal->isActive());
        $this->assertNotNull($proposal->signature_id);

        $rule = RecruitmentRule::query()->where('post_id', $this->toPost->id)->sole();

        // The rule carries its feeder. Asserting only that a rule *exists* is what
        // let TD-25 hide: a rule with no feeder looks complete and sanctions
        // nobody.
        $feeder = $rule->promotionSources()->sole();
        $this->assertSame($this->fromPost->id, $feeder->promotion_from_post_id);
        $this->assertSame(5, $feeder->min_experience_years);
    }

    /**
     * Minimum experience is always in years (business decision, 2026-12-08): the form
     * has no unit, and a unit sent anyway — "months" — is not read.
     */
    public function test_minimum_experience_is_always_in_years(): void
    {
        $proposal = $this->draft(['promotion_sources' => [[
            'promotion_from_post_id' => $this->fromPost->id,
            'promotion_percentage' => 100,
            'min_experience_years' => 18,
            'experience_unit' => 'months',
            'qualification_ids' => $this->qualificationIds(),
        ]]]);

        $source = $proposal->promotionSources()->sole();
        $this->assertSame(18, $source->min_experience_years);
        $this->assertSame('years', $source->experience_unit->value);
        $this->actingAs($this->da)->get(route('pre-dpc.edit', $proposal))->assertOk()
            ->assertDontSee('[experience_unit]', false);
    }

    public function test_the_administrator_has_no_recruitment_rule_screen(): void
    {
        // The rule is the approved Pre-DPC's, projected on approval; nobody keys it twice.
        $this->assertFalse(Route::has('admin.recruitment-rules.index'));
    }

    /**
     * **The regression this whole change exists to undo.**
     *
     * Schedule-IV fills most posts from several feeders — Deputy Secretary from
     * Under Secretary *and* Research Officer — and one Government Order names them
     * all. The reshape of 2026-08-24 collapsed a Pre-DPC to a single post pair,
     * which made this order impossible to record: the second feeder either
     * overwrote the first or was refused by the uniqueness rule.
     *
     * Asserted end to end, over HTTP through the real request and service, because
     * the loss was never in one layer — the form, the validation, the schema and the
     * projection each had to be able to carry a list.
     */
    public function test_one_order_may_name_several_promotion_from_posts(): void
    {
        $second = DepartmentPost::query()->create([
            'department_id' => $this->department->id,
            'name' => 'Research Officer',
            'class_level' => 'I',
            'pay_scale_id' => $this->feederScale->id,
            'promotion_duration_years' => 7, 'retirement_age' => 62,
            'status' => MasterStatus::Active->value,
        ]);

        $proposal = $this->draft([
            'promotion_sources' => [
                [
                    'promotion_from_post_id' => $this->fromPost->id,
                    'promotion_percentage' => 60,
                    'min_experience_years' => 5,
                    'cr_years' => 5, 'qualifying_total' => 25,
                    'qualification_ids' => $this->qualificationIds(),
                ],
                [
                    'promotion_from_post_id' => $second->id,
                    'promotion_percentage' => 40,
                    'min_experience_years' => 7,
                    'cr_years' => 5, 'qualifying_total' => 25,
                    'qualification_ids' => $this->qualificationIds(),
                ],
            ],
        ]);

        // Both survive the save, with their own terms — the qualifying service is
        // per feeder, so five years as an Under Secretary is not seven as a
        // Research Officer.
        $sources = $proposal->promotionSources->keyBy('promotion_from_post_id');
        $this->assertCount(2, $sources);
        $this->assertSame(5, $sources[$this->fromPost->id]->min_experience_years);
        $this->assertSame(7, $sources[$second->id]->min_experience_years);

        // No Promotion Duration is taken (CGPSC, 2026-12-06).
        $this->assertNull($sources[$this->fromPost->id]->promotion_duration_years);
        $this->assertNull($sources[$second->id]->promotion_duration_years);

        $this->actingAs($this->da)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1']);
        $this->agreePreDpc($proposal, $this->ao);
        $this->actingAs($this->ao)->post(route('pre-dpc.approve', $proposal));

        // The Recruitment Rule projected on approval names both, with the shares the
        // order sanctioned. A rule naming one feeder would silently disqualify every
        // Research Officer in the department.
        $rule = RecruitmentRule::query()->where('post_id', $this->toPost->id)->orderByDesc('version')->firstOrFail();

        $this->assertSame(2, $rule->promotionSources()->count());
        $this->assertEqualsCanonicalizing(
            [$this->fromPost->id, $second->id],
            $rule->promotionSources()->pluck('promotion_from_post_id')->all(),
        );
    }

    public function test_the_ao_sends_a_submitted_proposal_back_with_remarks(): void
    {
        $proposal = $this->draft();
        $this->actingAs($this->da)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1']);

        $this->actingAs($this->ao)->post(route('pre-dpc.return', $proposal), ['return_remarks' => 'Correct the GO number.'])
            ->assertRedirect(route('pre-dpc.show', $proposal));

        $proposal->refresh();
        $this->assertSame(PreDpcStatus::Returned, $proposal->status);
        $this->assertSame('Correct the GO number.', $proposal->return_remarks);

        // Returned is editable again, and the number does not change.
        $number = $proposal->pre_dpc_number;
        $this->actingAs($this->da)->get(route('pre-dpc.edit', $proposal))->assertOk();
        $this->assertSame($number, $proposal->fresh()->pre_dpc_number);
    }

    public function test_returning_without_remarks_is_refused(): void
    {
        $proposal = $this->draft();
        $this->actingAs($this->da)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1']);

        $this->actingAs($this->ao)->post(route('pre-dpc.return', $proposal), [])
            ->assertSessionHasErrors('return_remarks');

        $this->assertSame(PreDpcStatus::Submitted, $proposal->fresh()->status);
    }

    public function test_the_department_admin_cancels_a_draft(): void
    {
        $proposal = $this->draft();

        $this->actingAs($this->da)->post(route('pre-dpc.cancel', $proposal))
            ->assertRedirect(route('pre-dpc.show', $proposal));

        $this->assertSame(PreDpcStatus::Cancelled, $proposal->fresh()->status);
    }

    public function test_amend_opens_a_new_version_of_the_same_exercise_with_its_own_number(): void
    {
        $approved = $this->draft();
        $this->actingAs($this->da)->post(route('pre-dpc.submit', $approved), ['declaration' => '1']);
        $this->agreePreDpc($approved, $this->ao);
        $this->actingAs($this->ao)->post(route('pre-dpc.approve', $approved));

        $this->requestPreDpcCorrection($approved->refresh(), $this->ao);
        $this->actingAs($this->da)->post(route('pre-dpc.amend', $approved->refresh()))->assertRedirect();

        $draft = PreDpcProposal::query()->latest('id')->firstOrFail();

        $this->assertSame(PreDpcStatus::Draft, $draft->status);
        $this->assertSame($approved->id, $draft->parent_version_id);
        $this->assertSame(2, $draft->version);

        // Same exercise…
        $this->assertSame($approved->exerciseKey(), $draft->exerciseKey());

        // …but its own Government Order, hence its own number, and not yet active.
        $this->assertNotSame($approved->pre_dpc_number, $draft->pre_dpc_number);
        $this->assertFalse($draft->isActive());
        $this->assertTrue($approved->refresh()->isActive(), 'The approved order stays in force until the amendment is approved.');

        // Its seniority lists go with it, file for file (MoM of 27 November 2026, point 1).
        $this->assertEqualsCanonicalizing(
            $approved->seniorityLists()->get()->map(fn ($l) => [$l->kind, $l->department_post_id, $l->sha256])->all(),
            $draft->seniorityLists()->get()->map(fn ($l) => [$l->kind, $l->department_post_id, $l->sha256])->all(),
        );
        $this->assertSame([], array_values(array_filter(app(PreDpcProposalService::class)->submitBlockers($draft->fresh()), fn (string $b): bool => str_contains($b, 'seniority'))));
    }

    /**
     * 2026-12-08: the Department Admin builds and sends the Pre-DPC; the AO only
     * accepts it or sends it back; the AH no longer acts on a Pre-DPC at all.
     */
    public function test_only_the_department_admin_authors_and_only_the_ao_accepts_or_sends_back(): void
    {
        $proposal = $this->draft();

        foreach ([$this->ao, $this->ah] as $officer) {
            $this->actingAs($officer)->get(route('pre-dpc.edit', $proposal))->assertForbidden();
            $this->actingAs($officer)->put(route('pre-dpc.update', $proposal), $this->payload())->assertForbidden();
        }
        $this->actingAs($this->ao)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1']);
        $this->assertSame(PreDpcStatus::Draft, $proposal->fresh()->status, 'The AO does not send.');

        $this->actingAs($this->da)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1']);
        $this->assertSame(PreDpcStatus::Submitted, $proposal->fresh()->status);

        $this->actingAs($this->da)->post(route('pre-dpc.approve', $proposal))->assertSessionHasErrors('workflow');
        $this->actingAs($this->da)->post(route('pre-dpc.return', $proposal), ['return_remarks' => 'No.'])->assertSessionHasErrors('workflow');

        // The AH has no Pre-DPC access at all (2026-12-16): not even to be refused
        // by the workflow.
        $this->actingAs($this->ah)->post(route('pre-dpc.approve', $proposal))->assertForbidden();
        $this->actingAs($this->ah)->post(route('pre-dpc.return', $proposal), ['return_remarks' => 'No.'])->assertForbidden();
        $this->assertSame(PreDpcStatus::Submitted, $proposal->fresh()->status);

        // Accept and Send Back on the AO's own tab (2026-12-16).
        $this->actingAs($this->ao)->get(route('pre-dpc.show', $proposal))->assertOk()
            ->assertSee(route('pre-dpc.accept', $proposal), false);
        $this->actingAs($this->ao)->get(route('pre-dpc.accept', $proposal))->assertOk()
            ->assertSee(__('predpc.accept.accept_esign'))->assertSee(__('predpc.workflow.send_back'));
    }

    /**
     * A Pre-DPC the AO prepared and sent before 2026-12-08 is not accepted by the
     * AO who made it: it goes back to the Department Admin, who builds it now.
     */
    public function test_a_pre_dpc_the_ao_prepared_before_can_only_be_sent_back(): void
    {
        $proposal = $this->draft();
        $this->actingAs($this->da)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1']);
        $proposal->forceFill(['prepared_by' => $this->ao->id])->save();

        $this->agreePreDpc($proposal, $this->ao);
        $this->actingAs($this->ao)->post(route('pre-dpc.approve', $proposal))->assertSessionHasErrors('workflow');
        $this->assertSame(PreDpcStatus::Submitted, $proposal->fresh()->status);
        $this->actingAs($this->ao)->get(route('pre-dpc.accept', $proposal))->assertOk()
            ->assertDontSee('id="pre-dpc-approve', false)->assertDontSee('data-agree=', false)
            ->assertSee(__('predpc.workflow.send_back'));

        $this->actingAs($this->ao)->post(route('pre-dpc.return', $proposal), ['return_remarks' => 'The Department Admin prepares it now.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(PreDpcStatus::Returned, $proposal->fresh()->status);
        $this->actingAs($this->da)->get(route('pre-dpc.edit', $proposal))->assertOk();
    }

    /**
     * How many CRs this DPC takes, and their qualifying total, are asked beside the
     * minimum experience (2026-12-08), once per feeder, and both are required.
     */
    public function test_the_cr_count_and_qualifying_total_are_asked_for_each_feeder_and_are_required(): void
    {
        $proposal = $this->draft();
        $this->assertSame([5, 25], [$proposal->promotionSources()->sole()->cr_years, $proposal->promotionSources()->sole()->qualifying_total]);

        $this->actingAs($this->da)->get(route('pre-dpc.edit', $proposal))->assertOk()
            ->assertSee(__('predpc.form.cr_years'))->assertSee('name="promotion_sources[0][cr_years]"', false)
            ->assertSee(__('predpc.form.qualifying_total'))->assertSee('name="promotion_sources[0][qualifying_total]"', false);
        $this->actingAs($this->da)->get(route('pre-dpc.show', $proposal))->assertOk()
            ->assertSee(__('predpc.form.cr_years'))->assertSee(__('predpc.form.qualifying_total'));

        foreach (['cr_years' => ['', '0', '11', 'x'], 'qualifying_total' => ['', '0', '1001', 'x']] as $field => $bad) {
            foreach ($bad as $value) {
                $payload = $this->payload();
                $payload['promotion_sources'][0][$field] = $value;
                $this->put(route('pre-dpc.update', $proposal), $payload)->assertSessionHasErrors('promotion_sources.0.'.$field);
            }
        }

        $payload = $this->payload();
        $payload['promotion_sources'][0]['cr_years'] = '3';
        $payload['promotion_sources'][0]['qualifying_total'] = '18';
        $this->put(route('pre-dpc.update', $proposal), $payload)->assertSessionHasNoErrors();
        $this->assertSame([3, 18], [$proposal->promotionSources()->sole()->cr_years, $proposal->promotionSources()->sole()->qualifying_total]);
    }

    public function test_another_departments_officer_cannot_see_the_proposal(): void
    {
        $proposal = $this->draft();

        $other = Department::query()->create(['code' => 'PW', 'name' => 'Public Works', 'status' => 'active']);
        $intruder = User::factory()->assignedTo($other, Role::AuthorizedOfficer)->create();

        $this->actingAs($intruder)->get(route('pre-dpc.show', $proposal))->assertForbidden();
    }

    public function test_submitting_without_a_government_order_is_refused_with_a_message_about_the_form(): void
    {
        $proposal = $this->draft(['government_order_number' => null, 'effective_from' => null]);

        $this->actingAs($this->da)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1'])
            ->assertSessionHasErrors('workflow');

        $this->assertSame(PreDpcStatus::Draft, $proposal->fresh()->status);
    }

    /**
     * The order number is required when the form is saved (2026-11-05), not first
     * at submission: a Pre-DPC without it could be saved and was refused only later.
     */
    public function test_the_order_number_is_required_when_the_form_is_saved(): void
    {
        $proposal = $this->draft();

        foreach (['', '   '] as $blank) {
            $this->actingAs($this->da)->put(route('pre-dpc.update', $proposal), $this->payload(['government_order_number' => $blank]))
                ->assertSessionHasErrors('government_order_number');
        }

        $this->assertNotSame('', (string) $proposal->fresh()->government_order_number, 'Nothing was saved.');
    }

    // ------------------------------------------- 2026-12-16: the AO's two Agrees

    /**
     * Accept with eSign opens only after an Agree on each of the two sections; the
     * backend refuses it until then, whatever the screen shows.
     */
    public function test_accept_needs_an_agree_on_both_sections_first(): void
    {
        $proposal = $this->draft();
        $this->actingAs($this->da)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1'])->assertSessionHasNoErrors();
        $esign = route('esign.show', ['kind' => 'pre-dpc-approve', 'uuid' => $proposal->uuid]);

        $page = $this->actingAs($this->ao)->get(route('pre-dpc.accept', $proposal))->assertOk()
            ->assertSee('data-pre-dpc-tab="accept"', false)
            ->assertSee('data-agree="details"', false)->assertSee('data-agree="vacancy"', false)
            ->assertSee('id="pre-dpc-approve-disabled"', false)->assertDontSee($esign, false)
            // No Agree on the AO / AH allotment, and no Disagree.
            ->assertDontSee('data-agree="allotment"', false)->assertDontSee('Disagree');

        // Refused by the backend before both: the eSign screen and the action itself.
        $this->get($esign)->assertRedirect(route('pre-dpc.show', $proposal))->assertSessionHasErrors('workflow');
        $this->post(route('pre-dpc.approve', $proposal))->assertSessionHasErrors('workflow');

        $this->post(route('pre-dpc.agree', $proposal), ['section' => 'details'])->assertRedirect(route('pre-dpc.accept', $proposal));
        $this->get(route('pre-dpc.accept', $proposal))->assertSee('data-agreed="yes"', false)->assertDontSee($esign, false);
        $this->post(route('pre-dpc.approve', $proposal))->assertSessionHasErrors('workflow');
        $this->assertSame(PreDpcStatus::Submitted, $proposal->fresh()->status);

        // An unknown section is refused; the allotment is not a section.
        $this->post(route('pre-dpc.agree', $proposal), ['section' => 'allotment'])->assertSessionHasErrors('section');

        $this->post(route('pre-dpc.agree', $proposal), ['section' => 'vacancy'])->assertRedirect();
        $this->get(route('pre-dpc.accept', $proposal))->assertSee($esign, false);

        // Stored server-side: AO, proposal, version, send and section, with the time.
        $rows = PreDpcSectionAgreement::query()->orderBy('id')->get();
        $this->assertSame(['details', 'vacancy'], $rows->pluck('section')->all());
        $this->assertSame([$this->ao->id], $rows->pluck('user_id')->unique()->values()->all());
        $this->assertSame([(int) $proposal->version], $rows->pluck('version')->unique()->values()->all());
        $this->assertNotNull($rows->first()->agreed_at);

        // Agreed today, signed later: the same send still counts.
        $this->travel(2)->days();
        $this->post(route('pre-dpc.approve', $proposal))->assertSessionHasNoErrors();
        $this->assertSame(PreDpcStatus::Approved, $proposal->fresh()->status);
    }

    /** Only the allotted AO agrees; nobody else, and not after acceptance. */
    public function test_only_the_allotted_ao_agrees(): void
    {
        $proposal = $this->draft();
        $this->actingAs($this->da)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1']);

        $this->actingAs($this->da)->post(route('pre-dpc.agree', $proposal), ['section' => 'details'])->assertForbidden();
        $this->actingAs($this->ah)->post(route('pre-dpc.agree', $proposal), ['section' => 'details'])->assertForbidden();
        $this->actingAs($this->ah)->get(route('pre-dpc.accept', $proposal))->assertForbidden();
        $this->actingAs($this->da)->get(route('pre-dpc.accept', $proposal))->assertForbidden();
        $this->assertSame(0, PreDpcSectionAgreement::query()->count());

        $this->agreePreDpc($proposal, $this->ao);
        $this->actingAs($this->ao)->post(route('pre-dpc.approve', $proposal))->assertSessionHasNoErrors();
        // Accepted: locked; no more Agree, and nothing for the Department Admin to change.
        $this->actingAs($this->ao)->post(route('pre-dpc.agree', $proposal), ['section' => 'details'])->assertForbidden();
        $this->assertSame(PreDpcStatus::Approved, $proposal->fresh()->status);
        $this->assertFalse($this->da->can('update', $proposal->fresh()));
        $this->actingAs($this->da)->put(route('pre-dpc.update', $proposal), $this->payload())->assertForbidden();
    }

    /**
     * Sent back and sent again, the AO agrees afresh: the earlier Agrees stay on
     * record but no longer open Accept. Send Back itself needs no Agree.
     */
    public function test_a_resend_resets_both_agrees_and_send_back_needs_none(): void
    {
        $proposal = $this->draft();
        $this->actingAs($this->da)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1']);
        $this->agreePreDpc($proposal, $this->ao);

        // Send Back with a reason, no Agree needed (and none was asked for here).
        $this->actingAs($this->ao)->post(route('pre-dpc.return', $proposal), ['return_remarks' => 'Correct the order date.'])->assertSessionHasNoErrors();
        $this->actingAs($this->da)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1'])->assertSessionHasNoErrors();

        $this->actingAs($this->ao)->get(route('pre-dpc.accept', $proposal))->assertOk()
            ->assertSee('data-agree="details"', false)->assertSee('data-agree="vacancy"', false)
            ->assertSee('id="pre-dpc-approve-disabled"', false);
        $this->post(route('pre-dpc.approve', $proposal))->assertSessionHasErrors('workflow');
        $this->assertSame(2, PreDpcSectionAgreement::query()->count(), 'The earlier Agrees are kept.');

        $this->agreePreDpc($proposal, $this->ao);
        $this->actingAs($this->ao)->post(route('pre-dpc.approve', $proposal))->assertSessionHasNoErrors();
        $this->assertSame(PreDpcStatus::Approved, $proposal->fresh()->status);
    }

    // ------------------------------------------- 2026-12-16: the AO's NEW badge

    /**
     * A Pre-DPC received is NEW for its AO — on the bell and on the dashboard — until
     * that AO opens it; opening the notification list or the bell clears nothing,
     * one AO's opening clears nobody else's, and a resend is NEW again.
     */
    public function test_a_received_pre_dpc_is_new_until_its_ao_opens_it(): void
    {
        $proposal = $this->draft();
        $this->actingAs($this->da)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1'])->assertSessionHasNoErrors();

        $this->actingAs($this->ao)->get(route('dashboard'))->assertOk()
            ->assertSee('id="bell-new-badge"', false)
            ->assertSee('data-new-item="pre_dpc_received"', false)
            ->assertSee(route('pre-dpc.show', $proposal), false)
            ->assertSee('data-new-badge', false);

        // The notification list is not the Pre-DPC: still NEW.
        $this->get(route('notifications.index'))->assertOk();
        $this->post(route('notifications.read-all'));
        $this->get(route('dashboard'))->assertSee('id="bell-new-badge"', false);

        // Another officer's NEW on the same Pre-DPC is theirs alone.
        $other = User::factory()->create(['must_change_password' => false]);
        app(NewItemTracker::class)->flag($other->id, $proposal, 'pre_dpc_received', 'other', 'X', route('pre-dpc.show', $proposal));

        $this->actingAs($this->ao)->get(route('pre-dpc.show', $proposal))->assertOk();
        $this->get(route('dashboard'))->assertOk()
            ->assertDontSee('id="bell-new-badge"', false)->assertDontSee('data-new-badge', false);
        $this->assertTrue(app(NewItemTracker::class)->isNew($other, $proposal));

        // Sent back and sent again: NEW again for the AO.
        $this->actingAs($this->ao)->post(route('pre-dpc.return', $proposal), ['return_remarks' => 'Correct the order date.'])->assertSessionHasNoErrors();
        $this->actingAs($this->da)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1'])->assertSessionHasNoErrors();
        $this->actingAs($this->ao)->get(route('dashboard'))->assertSee('id="bell-new-badge"', false);
        $this->get(route('pre-dpc.accept', $proposal))->assertOk();
        $this->get(route('dashboard'))->assertDontSee('id="bell-new-badge"', false);
    }
}
