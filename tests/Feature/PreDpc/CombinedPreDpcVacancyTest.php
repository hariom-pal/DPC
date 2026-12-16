<?php

declare(strict_types=1);

namespace Tests\Feature\PreDpc;

use App\Domain\Allotment\Models\ProposalAllotment;
use App\Domain\Allotment\Services\ProposalAllotmentService;
use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\Dpc\Enums\VacancyPositionStatus;
use App\Domain\Dpc\Models\VacancyPosition;
use App\Domain\Dpc\Services\VacancyMasterService;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\Master\Models\PayScale;
use App\Domain\PreDpc\Enums\PreDpcStatus;
use App\Domain\PreDpc\Models\PreDpcProposal;
use App\Domain\Shared\Models\ActivityTimeline;
use App\Domain\Shared\Workflow\WorkflowException;
use App\Domain\Signature\Models\Signature;
use App\Enums\MasterStatus;
use App\Enums\Role;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\OpensPreDpcs;
use Tests\Concerns\PrescribesQualifications;
use Tests\TestCase;

/**
 * The Pre-DPC and its Vacancy Management record go to the AH together (business
 * rules of 2026-11-19): prepared side by side, submitted under one eSign whose
 * document carries the vacancy figures, approved or returned by one decision, and
 * refused when the figures changed after the AO signed.
 */
class CombinedPreDpcVacancyTest extends TestCase
{
    use OpensPreDpcs;
    use PrescribesQualifications;
    use RefreshDatabase;

    private Department $department;

    private User $ao;

    private User $ah;

    /** The Department Admin, who builds and sends the Pre-DPC (2026-12-08). */
    private User $da;

    private DepartmentPost $fromPost;

    private DepartmentPost $toPost;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Storage::fake('local');
        config(['dpc.pre_dpc_submission.with_vacancy' => true]);

        $this->department = Department::query()->create(['code' => 'HE', 'name' => 'Higher Education Department', 'status' => 'active']);
        $this->ao = User::factory()->assignedTo($this->department, Role::AuthorizedOfficer)->create();
        $this->ah = User::factory()->assignedTo($this->department, Role::AdministrativeHead)->create();
        $this->da = $this->departmentAdminOf((int) $this->department->id);

        $scale = PayScale::query()->create(['code' => 'L12', 'label' => 'Level-12', 'minimum_pay' => 78800, 'status' => MasterStatus::Active->value]);
        $feeder = PayScale::query()->create(['code' => 'L10', 'label' => 'Level-10', 'minimum_pay' => 56100, 'status' => MasterStatus::Active->value]);
        $this->fromPost = DepartmentPost::query()->create([
            'department_id' => $this->department->id, 'name' => 'Under Secretary', 'class_level' => 'I',
            'pay_scale_id' => $feeder->id, 'promotion_duration_years' => 5, 'retirement_age' => 62, 'status' => MasterStatus::Active->value,
        ]);
        $this->toPost = DepartmentPost::query()->create([
            'department_id' => $this->department->id, 'name' => 'Deputy Secretary', 'class_level' => 'I',
            'pay_scale_id' => $scale->id, 'retirement_age' => 62, 'status' => MasterStatus::Active->value,
        ]);
    }

    private function draft(): PreDpcProposal
    {
        $this->storePreDpc($this->ao, [
            'declaration' => '1', 'dpc_year' => 2026, 'promotion_to_post_id' => $this->toPost->id,
            'direct_recruitment_pct' => 0, 'promotion_recruitment_pct' => 100,
            'promotion_sources' => [[
                'promotion_from_post_id' => $this->fromPost->id, 'promotion_percentage' => 100,
                'min_experience_years' => 5, 'cr_years' => 5, 'qualifying_total' => 25, 'qualification_ids' => $this->qualificationIds(),
            ]],
            'government_order_number' => 'GO/2026/HE/1', 'effective_from' => '2026-01-01',
        ], $this->ah);

        return PreDpcProposal::query()->latest('id')->firstOrFail();
    }

    private function vacancies(): VacancyMasterService
    {
        return app(VacancyMasterService::class);
    }

    /** The record of the Pre-DPC's post and year, sanctioned 8, working 6 (2 vacancies). */
    /**
     * The sanctioned posts split by the Pre-DPC's quotas (2026-12-15): Direct
     * Recruitment floored, Promotion the rest, shown read-only on the strength step.
     */
    public function test_the_sanctioned_posts_are_split_by_the_pre_dpcs_recruitment_quotas(): void
    {
        $proposal = $this->draft();
        $position = $this->prepareVacancy();
        $service = $this->vacancies();

        $proposal->forceFill(['direct_recruitment_pct' => 50, 'promotion_recruitment_pct' => 50])->save();
        $this->assertSame(['direct' => 4, 'promotion' => 5], array_intersect_key((array) $service->sanctionedSplit($position->fresh(), 9), ['direct' => 0, 'promotion' => 0]));
        $this->assertSame(['direct' => 4, 'promotion' => 4], array_intersect_key((array) $service->sanctionedSplit($position->fresh(), 8), ['direct' => 0, 'promotion' => 0]));

        $proposal->forceFill(['direct_recruitment_pct' => 33.33, 'promotion_recruitment_pct' => 66.67])->save();
        $split = (array) $service->sanctionedSplit($position->fresh(), 10);
        $this->assertSame([3, 7], [$split['direct'], $split['promotion']]);

        $proposal->forceFill(['direct_recruitment_pct' => 30, 'promotion_recruitment_pct' => 70])->save();
        $split = (array) $service->sanctionedSplit($position->fresh(), 10);
        $this->assertSame([3, 7], [$split['direct'], $split['promotion']], '10 x 30% is exactly 3, not 2.');
        $this->assertNull($service->sanctionedSplit($position->fresh(), null), 'No total, no split.');

        // On the strength step: 8 sanctioned, 30% of it is 2.4 -> 2 by direct recruitment, 6 by promotion.
        $page = (string) $this->actingAs($this->da)->get(route('vacancy-records.show', [$this->department, 2026, $this->toPost, 'section' => 'sanctioned']))
            ->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#id="sanctioned-direct">\s*<td>[^<]*'.preg_quote(e(__('vacancymaster.sanctioned.by_direct', ['pct' => '30'])), '#').'</td>\s*<td class="text-end">2</td>#', $page);
        $this->assertMatchesRegularExpression('#id="sanctioned-promotion">\s*<td>[^<]*'.preg_quote(e(__('vacancymaster.sanctioned.by_promotion', ['pct' => '70'])), '#').'</td>\s*<td class="text-end">6</td>#', $page);

        // And on the form where the Sanctioned Posts are entered, read-only and kept
        // in step as they are typed (2026-12-16).
        $this->assertMatchesRegularExpression('#id="sanctioned_direct" value="2" readonly#', $page);
        $this->assertMatchesRegularExpression('#id="sanctioned_promotion" value="6" readonly#', $page);
        $this->assertStringNotContainsString('name="sanctioned_direct"', $page, 'Shown, never posted.');
        $this->assertStringContainsString('js/sanctioned-split.js', $page);
    }

    /**
     * The entry form's split (2026-12-16): its percentage is the Pre-DPC's own, and a
     * record with no Pre-DPC says so instead of splitting on a guessed percentage.
     */
    public function test_the_entry_form_split_reads_the_pre_dpcs_percentage_or_says_there_is_none(): void
    {
        $proposal = $this->draft();
        $position = $this->prepareVacancy();
        $proposal->forceFill(['direct_recruitment_pct' => 33.33, 'promotion_recruitment_pct' => 66.67])->save();
        $this->actingAs($this->da);

        $html = view('admin.vacancy-master.partials.sanctioned-split-fields', ['position' => $position->fresh(), 'sanctioned' => null])->render();
        $this->assertStringContainsString('data-direct-pct="33.33"', $html);
        $this->assertStringContainsString(e(__('vacancymaster.sanctioned.by_direct', ['pct' => '33.33'])), $html);
        $this->assertStringContainsString(e(__('vacancymaster.sanctioned.by_promotion', ['pct' => '66.67'])), $html);
        $this->assertStringContainsString('id="sanctioned_direct" value="" readonly', $html, 'No total yet: nothing calculated.');
        $this->assertStringNotContainsString('sanctioned-split-unavailable', $html);

        // No Pre-DPC for the post and year: a plain statement, no figures.
        $orphan = new VacancyPosition(['department_id' => $this->department->id, 'post_name' => 'No Such Post', 'vacancy_year' => 2031]);
        foreach (['en', 'hi'] as $locale) {
            app()->setLocale($locale);
            $html = view('admin.vacancy-master.partials.sanctioned-split-fields', ['position' => $orphan, 'sanctioned' => null])->render();
            $this->assertStringContainsString('id="sanctioned-split-unavailable"', $html);
            $this->assertStringContainsString(e(__('vacancymaster.sanctioned.split_unavailable')), $html);
            $this->assertStringNotContainsString('id="sanctioned_direct"', $html);
        }
        $this->assertNotSame(trans('vacancymaster.sanctioned.split_unavailable', [], 'en'), trans('vacancymaster.sanctioned.split_unavailable', [], 'hi'));
    }

    private function prepareVacancy(bool $complete = true): VacancyPosition
    {
        // The Department Admin keeps the record (2026-12-08).
        $position = $this->vacancies()->openDraft($this->department, $this->toPost, 2026, $this->da);
        $this->vacancies()->saveSanctionedStrength($position, ['sanctioned_total' => 8, 'order_number' => 'SANC/2026', 'order_date' => '2026-01-02'], $this->pdf(), $this->da);

        if ($complete) {
            $this->vacancies()->saveWorkingStrength($position->fresh(), ['working_total' => 6, 'working_direct' => 0, 'working_promotion' => 6, 'order_number' => 'EST/2026', 'order_date' => '2026-01-02'], $this->pdf(), $this->da);
        }

        return $position->fresh();
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->create('order.pdf', 20, 'application/pdf');
    }

    private function submit(PreDpcProposal $proposal): TestResponse
    {
        return $this->actingAs($this->da)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1']);
    }

    private function signedDocument(PreDpcProposal $proposal, string $action): string
    {
        $suffix = $action === 'submit' ? '-submission.txt' : "-v{$proposal->version}.txt";
        $signature = Signature::query()->where('signable_id', $proposal->id)->where('signable_type', $proposal->getMorphClass())
            ->latest('id')->get()->first(fn (Signature $s): bool => str_ends_with((string) $s->signed_path, $suffix));
        $this->assertNotNull($signature, 'Signed: '.$action);

        return (string) Storage::disk($signature->signed_disk)->get($signature->signed_path);
    }

    /**
     * After the last step the way on follows the allotment (2026-12-09): the AO / AH
     * Allotment while there is none, the send once there is. Only the Department
     * Admin, who keeps the record, is shown it.
     */
    public function test_the_summary_leads_to_the_allotment_first_and_then_to_the_send(): void
    {
        $proposal = $this->draft();
        $this->prepareVacancy();
        $summary = route('vacancy-records.show', [$this->department, 2026, $this->toPost, 'section' => 'summary']);

        ProposalAllotment::query()->update(['ended_at' => now()]);
        $this->actingAs($this->da)->get($summary)->assertOk()
            ->assertSee('id="vacancy-next-pre-dpc" data-next="allotment" href="'.route('department.allotments.pre-dpc.edit', $proposal).'"', false)
            ->assertSee(__('vacancymaster.steps.next_allotment'))->assertDontSee(__('vacancymaster.steps.next_send'));

        app(ProposalAllotmentService::class)->allot($proposal->fresh(), $this->ao, $this->ah, $this->da);
        $this->actingAs($this->da)->get($summary)->assertOk()
            ->assertSee('id="vacancy-next-pre-dpc" data-next="send" href="'.route('pre-dpc.send', $proposal).'#pre-dpc-declaration"', false)
            ->assertSee(__('vacancymaster.steps.next_send'))->assertDontSee(__('vacancymaster.steps.next_allotment'));

        // Not sent yet (2026-12-15): the allotment opens nothing to the AO.
        $this->actingAs($this->ao)->get($summary)->assertForbidden();
    }

    /** The Pre-DPC's tabs stay on the Vacancy Management screen too (2026-12-09), with it active. */
    public function test_the_vacancy_record_shows_the_pre_dpc_tabs(): void
    {
        $proposal = $this->draft();
        $this->prepareVacancy();
        $summary = route('vacancy-records.show', [$this->department, 2026, $this->toPost, 'section' => 'summary']);

        $html = (string) $this->actingAs($this->da)->get($summary)->assertOk()
            ->assertSee('id="pre-dpc-tabs"', false)
            ->assertSee('data-pre-dpc-tab="details"', false)
            ->assertSee('href="'.route('department.allotments.pre-dpc.edit', $proposal).'" data-pre-dpc-tab="allotment"', false)
            ->getContent();
        $this->assertMatchesRegularExpression('/class="nav-link\s+active\s*"\s+data-pre-dpc-tab="vacancy"/', $html);

        // Not to the AO before it is sent (2026-12-15); once sent, the AO reads the
        // same tabs, without the Department Admin's allotment.
        $this->actingAs($this->ao)->get($summary)->assertForbidden();
        $proposal->forceFill(['status' => 'submitted', 'submitted_at' => now()])->save();
        $this->actingAs($this->ao)->get($summary)->assertOk()
            ->assertSee('data-pre-dpc-tab="details"', false)->assertSee('data-pre-dpc-tab="vacancy"', false)
            ->assertDontSee('data-pre-dpc-tab="allotment"', false);
    }

    /**
     * The Department Admin's way through a Pre-DPC (2026-12-14): its details saved,
     * on to its Vacancy Management (opened for them) and its summary; the record
     * ready, on to the AO / AH allotment while there is none; allotted, on to the
     * send. The AO is never sent into the record.
     */
    public function test_the_department_admin_goes_from_the_details_to_vacancy_management_then_the_allotment(): void
    {
        $vacancyUrl = route('vacancy-records.show', [$this->department, 2026, $this->toPost, 'section' => 'summary']);

        $this->draft();
        $proposal = PreDpcProposal::query()->latest('id')->firstOrFail();
        $save = fn () => $this->actingAs($this->da)->put(route('pre-dpc.update', $proposal), [
            'declaration' => '1', 'dpc_year' => 2026, 'promotion_to_post_id' => $this->toPost->id, 'cr_channel_count' => '3',
            'direct_recruitment_pct' => 0, 'promotion_recruitment_pct' => 100,
            'promotion_sources' => [[
                'promotion_from_post_id' => $this->fromPost->id, 'promotion_percentage' => 100,
                'min_experience_years' => 5, 'cr_years' => 5, 'qualifying_total' => 25, 'qualification_ids' => $this->qualificationIds(),
            ]],
            'government_order_number' => 'GO/2026/HE/1', 'effective_from' => '2026-01-01',
        ]);

        // Saved with the record not ready: to the record, opened, with the way on said.
        $save()->assertRedirect($vacancyUrl)->assertSessionHas('status', __('predpc.flow.saved_vacancy_next'));
        $this->assertSame(1, VacancyPosition::query()->count());
        $this->actingAs($this->da)->get($vacancyUrl)->assertOk()->assertSee('id="vacancy-step-nav"', false);

        // The record ready, no AO / AH: to the allotment.
        $position = VacancyPosition::query()->sole();
        $this->vacancies()->saveSanctionedStrength($position, ['sanctioned_total' => 8, 'order_number' => 'SANC/2026', 'order_date' => '2026-01-02'], $this->pdf(), $this->da);
        $this->vacancies()->saveWorkingStrength($position->fresh(), ['working_total' => 6, 'working_direct' => 0, 'working_promotion' => 6, 'order_number' => 'EST/2026', 'order_date' => '2026-01-02'], $this->pdf(), $this->da);
        ProposalAllotment::query()->update(['ended_at' => now()]);
        $save()->assertRedirect(route('department.allotments.pre-dpc.edit', $proposal))->assertSessionHas('status', __('allotments.saved_assign_next'));

        // Allotted on the screen, with no eSign of its own (2026-12-14): straight on to
        // the send, the Department Admin's one eSign.
        Storage::fake((string) config('dpc.documents.disk', 'local'));
        $this->actingAs($this->da)->put(route('department.allotments.pre-dpc.update', $proposal), [
            'ao_user_id' => $this->ao->id, 'ah_user_id' => $this->ah->id, 'reason' => 'transfer',
            'order' => UploadedFile::fake()->create('order.pdf', 20, 'application/pdf'), 'declaration' => '1',
        ])->assertSessionHasNoErrors()
            ->assertRedirect(route('pre-dpc.send', $proposal).'#pre-dpc-declaration')
            ->assertSessionHas('next_step', __('predpc.flow.allotted_send_next'));
        $this->assertSame($this->ao->id, $proposal->fresh()->currentAllotment->ao_user_id);
        $this->assertSame(0, Signature::query()->where('signable_type', (new ProposalAllotment)->getMorphClass())->count());
        $save()->assertRedirect(route('pre-dpc.show', $proposal));
        $this->assertSame(1, VacancyPosition::query()->count());
    }

    /**
     * The Vacancy Management tab says Pending, as the AO / AH tab does, until the
     * record is ready to go with the Pre-DPC (2026-12-14).
     */
    public function test_the_vacancy_tab_shows_pending_until_the_record_is_complete(): void
    {
        $proposal = $this->draft();
        $show = route('pre-dpc.show', $proposal);

        // Not opened yet.
        $this->actingAs($this->da)->get($show)->assertOk()->assertSee('data-vacancy-state="pending"', false);

        // Opened, without the working strength.
        $position = $this->prepareVacancy(complete: false);
        $this->actingAs($this->da)->get($show)->assertOk()->assertSee('data-vacancy-state="pending"', false);

        $this->vacancies()->saveWorkingStrength($position, ['working_total' => 6, 'working_direct' => 0, 'working_promotion' => 6, 'order_number' => 'EST/2026', 'order_date' => '2026-01-02'], $this->pdf(), $this->da);
        $this->actingAs($this->da)->get($show)->assertOk()
            ->assertSee('data-vacancy-state="complete"', false)->assertDontSee('data-vacancy-state="pending"', false);
    }

    public function test_the_pre_dpc_is_not_submitted_without_a_complete_vacancy_record(): void
    {
        $proposal = $this->draft();

        $this->submit($proposal)->assertSessionHasErrors();
        $this->assertSame(PreDpcStatus::Draft, $proposal->fresh()->status);
        // Saving the Pre-DPC opened its record, still empty (2026-12-14).
        $blockers = $this->vacancies()->submissionBlockers($proposal);
        $this->assertNotSame([], $blockers);
        $this->actingAs($this->da)->get(route('pre-dpc.show', $proposal))->assertSee($blockers[0]);
        $this->actingAs($this->ao)->get(route('pre-dpc.show', $proposal))->assertForbidden(); // not sent (2026-12-15)

        // Incomplete (no working strength): still refused.
        $this->prepareVacancy(complete: false);
        $this->submit($proposal)->assertSessionHasErrors();
        $this->assertSame(PreDpcStatus::Draft, $proposal->fresh()->status);
    }

    public function test_one_submission_carries_both_under_one_signed_document_with_a_snapshot(): void
    {
        $proposal = $this->draft();
        $position = $this->prepareVacancy();

        // Both drafts may be edited independently before the submission.
        $this->vacancies()->saveWorkingStrength($position, ['working_total' => 5, 'working_direct' => 0, 'working_promotion' => 5, 'order_number' => 'EST/2026', 'order_date' => '2026-01-02', 'correction_reason' => 'Recounted.'], $this->pdf(), $this->ao);

        $this->submit($proposal)->assertSessionHasNoErrors();

        $proposal->refresh();
        $position->refresh();
        $this->assertSame(PreDpcStatus::Submitted, $proposal->status);
        $this->assertSame(VacancyPositionStatus::PendingApproval, $position->status);
        $this->assertSame($proposal->id, $position->submitted_with_pre_dpc_id);
        $this->assertSame(3, $position->submission_snapshot['available']);
        $this->assertSame(8, $position->submission_snapshot['sanctioned']);
        $this->assertSame(5, $position->submission_snapshot['working']);
        $this->assertSame(64, strlen((string) $position->submission_sha256));

        // The one document the AO signed carries the vacancy figures and their hash.
        $document = $this->signedDocument($proposal, 'submit');
        foreach (['Sanctioned Posts: 8', 'Working Strength: 5', 'Category A (clear vacancy): 3', 'Available Vacancies: 3', 'Promotion Quota: 3', (string) $position->submission_sha256] as $line) {
            $this->assertStringContainsString($line, $document);
        }

        // On its timeline, linked to the Pre-DPC.
        $this->assertSame($proposal->id, ActivityTimeline::query()->where('event', 'vacancy_position.submitted_with_pre_dpc')->sole()->properties['pre_dpc_proposal_id']);

        // While with the AH: no edit, no separate finalize or decision.
        $this->expectWorkflowError(fn () => $this->vacancies()->saveWorkingStrength($position, ['working_total' => 4, 'working_direct' => 0, 'working_promotion' => 4, 'order_number' => 'EST/2026', 'order_date' => '2026-01-02'], $this->pdf(), $this->ao));
        $this->expectWorkflowError(fn () => $this->vacancies()->finalize($position, $this->ao));
        $this->expectWorkflowError(fn () => $this->vacancies()->approveRevision($position, $this->ah), __('vacancymaster.combined.decided_on_pre_dpc'));
        $this->expectWorkflowError(fn () => $this->vacancies()->returnRevision($position, 'no', $this->ah), __('vacancymaster.combined.decided_on_pre_dpc'));

        // A second submission is refused.
        $this->submit($proposal);
        $this->assertSame(1, VacancyPosition::query()->count());
        $this->assertSame(1, ActivityTimeline::query()->where('event', 'vacancy_position.submitted_with_pre_dpc')->count());
    }

    public function test_one_approve_finalizes_both_and_a_second_does_nothing(): void
    {
        $proposal = $this->draft();
        $position = $this->prepareVacancy();
        $this->submit($proposal)->assertSessionHasNoErrors();

        // The AO sees one task for both (2026-12-08: the AO accepts, not the AH).
        $this->actingAs($this->ao)->get(route('dashboard'))->assertOk()
            ->assertSee('data-pending-pre-dpc="'.$proposal->uuid.'"', false)
            ->assertSee(__('predpc.pending.ao_accept'))
            ->assertSee('data-pending-vacancy="pending_approval"', false);
        $this->actingAs($this->ao)->get(route('pre-dpc.show', $proposal))->assertSee('id="pre-dpc-go-to-accept"', false);
        $this->actingAs($this->ah)->get(route('dashboard'))->assertOk()
            ->assertDontSee('data-pending-pre-dpc="'.$proposal->uuid.'"', false);

        $this->agreePreDpc($proposal, $this->ao);
        $this->actingAs($this->ao)->post(route('pre-dpc.approve', $proposal))->assertSessionHasNoErrors();

        $this->assertSame(PreDpcStatus::Approved, $proposal->fresh()->status);
        $position->refresh();
        $this->assertSame(VacancyPositionStatus::Finalized, $position->status);
        $this->assertSame(2, (int) $position->breakdown['total_vacancy']);
        $this->assertSame($this->ao->id, $position->finalized_by);
        $this->assertStringContainsString('Available Vacancies: 2', $this->signedDocument($proposal, 'approve'));
        $this->assertSame(1, ActivityTimeline::query()->where('event', 'vacancy_position.approved_with_pre_dpc')->count());

        // Again: refused, nothing finalized twice.
        $this->agreePreDpc($proposal, $this->ao);
        $this->actingAs($this->ao)->post(route('pre-dpc.approve', $proposal));
        $this->assertSame(1, ActivityTimeline::query()->where('event', 'vacancy_position.approved_with_pre_dpc')->count());
        $this->assertSame(1, VacancyPosition::query()->where('status', VacancyPositionStatus::Finalized->value)->count());
    }

    public function test_figures_changed_after_the_aos_signature_are_not_approved(): void
    {
        $proposal = $this->draft();
        $position = $this->prepareVacancy();
        $this->submit($proposal)->assertSessionHasNoErrors();

        // The sanctioned strength altered behind the record's back.
        DB::table('vacancy_position_sanctioned_strengths')->where('id', $position->fresh()->sanctionedStrength->id)->update(['sanctioned_total' => 9]);

        $this->agreePreDpc($proposal, $this->ao);
        $this->actingAs($this->ao)->post(route('pre-dpc.approve', $proposal))->assertSessionHasErrors();
        $this->assertSame(PreDpcStatus::Submitted, $proposal->fresh()->status);
        $this->assertSame(VacancyPositionStatus::PendingApproval, $position->fresh()->status);
    }

    public function test_one_return_sends_both_back_and_the_ao_resubmits(): void
    {
        $proposal = $this->draft();
        $position = $this->prepareVacancy();
        $this->submit($proposal)->assertSessionHasNoErrors();

        $this->actingAs($this->ao)->post(route('pre-dpc.return', $proposal), ['return_remarks' => 'Working strength is wrong.'])->assertSessionHasNoErrors();

        $this->assertSame(PreDpcStatus::Returned, $proposal->fresh()->status);
        $position->refresh();
        $this->assertSame(VacancyPositionStatus::Draft, $position->status);
        $this->assertSame('Working strength is wrong.', $position->return_remarks);
        $this->assertSame('Working strength is wrong.', ActivityTimeline::query()->where('event', 'vacancy_position.returned_with_pre_dpc')->sole()->properties['remarks']);

        // The Department Admin sees one task, with the remarks; the record says it was returned with the Pre-DPC.
        $this->actingAs($this->da)->get(route('dashboard'))->assertSee(__('predpc.pending.da_returned', ['remarks' => 'Working strength is wrong.']));

        // Corrected and submitted again: a fresh snapshot, then approved.
        $first = $position->submission_sha256;
        $this->vacancies()->saveWorkingStrength($position, ['working_total' => 7, 'working_direct' => 0, 'working_promotion' => 7, 'order_number' => 'EST/2026', 'order_date' => '2026-01-02', 'correction_reason' => 'As returned.'], $this->pdf(), $this->da);
        $this->submit($proposal)->assertSessionHasNoErrors();
        $position->refresh();
        $this->assertSame(VacancyPositionStatus::PendingApproval, $position->status);
        $this->assertNotSame($first, $position->submission_sha256);
        $this->assertSame(1, $position->submission_snapshot['available']);
        $this->assertNull($position->return_remarks);

        $this->agreePreDpc($proposal, $this->ao);
        $this->actingAs($this->ao)->post(route('pre-dpc.approve', $proposal))->assertSessionHasNoErrors();
        $this->assertSame(VacancyPositionStatus::Finalized, $position->fresh()->status);
    }

    /** A Pre-DPC approved before this (or with the setting off) keeps the AO's finalize of its record. */
    public function test_a_record_of_an_already_approved_pre_dpc_keeps_the_aos_finalize(): void
    {
        config(['dpc.pre_dpc_submission.with_vacancy' => false]);
        $proposal = $this->draft();
        $this->submit($proposal)->assertSessionHasNoErrors();
        $this->agreePreDpc($proposal, $this->ao);
        $this->actingAs($this->ao)->post(route('pre-dpc.approve', $proposal))->assertSessionHasNoErrors();
        config(['dpc.pre_dpc_submission.with_vacancy' => true]);

        $position = $this->prepareVacancy();
        $this->assertSame(VacancyPositionStatus::Draft, $position->status, 'Nothing approved it automatically.');

        $this->vacancies()->finalize($position, $this->da);
        $this->assertSame(VacancyPositionStatus::Finalized, $position->fresh()->status);
    }

    public function test_a_record_whose_pre_dpc_is_pending_is_not_finalized_on_its_own(): void
    {
        $this->draft();
        $position = $this->prepareVacancy();

        $this->expectWorkflowError(fn () => $this->vacancies()->finalize($position, $this->ao));
        $this->assertSame(VacancyPositionStatus::Draft, $position->fresh()->status);
    }

    public function test_only_the_allotted_officers_of_the_department_submit_and_decide(): void
    {
        $proposal = $this->draft();
        $this->prepareVacancy();

        $other = Department::query()->create(['code' => 'PW', 'name' => 'Public Works', 'status' => 'active']);
        $outsiderAo = User::factory()->assignedTo($other, Role::AuthorizedOfficer)->create();
        $outsiderAh = User::factory()->assignedTo($other, Role::AdministrativeHead)->create();
        $unallottedAo = User::factory()->assignedTo($this->department, Role::AuthorizedOfficer)->create();

        $this->actingAs($outsiderAo)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1']);
        $this->actingAs($unallottedAo)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1']);
        // The allotted AO does not send either (2026-12-08): the Department Admin does.
        $this->actingAs($this->ao)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1']);
        $this->assertSame(PreDpcStatus::Draft, $proposal->fresh()->status);

        $this->submit($proposal)->assertSessionHasNoErrors();
        $this->actingAs($outsiderAh)->post(route('pre-dpc.approve', $proposal));
        $this->actingAs($outsiderAo)->post(route('pre-dpc.approve', $proposal));
        $this->actingAs($unallottedAo)->post(route('pre-dpc.approve', $proposal));
        $this->actingAs($this->ah)->post(route('pre-dpc.approve', $proposal));
        $this->actingAs($this->da)->post(route('pre-dpc.approve', $proposal));
        $this->assertSame(PreDpcStatus::Submitted, $proposal->fresh()->status);
        $this->assertSame(VacancyPositionStatus::PendingApproval, VacancyPosition::query()->sole()->status);

        // Nobody else sees the task.
        $this->actingAs($outsiderAh)->get(route('dashboard'))->assertDontSee('data-pending-pre-dpc="'.$proposal->uuid.'"', false);
    }

    private function expectWorkflowError(callable $action, ?string $message = null): void
    {
        try {
            $action();
        } catch (WorkflowException $e) {
            if ($message !== null) {
                $this->assertSame($message, $e->getMessage());
            }

            return;
        }

        $this->fail('Expected a WorkflowException.');
    }
}
