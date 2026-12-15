<?php

declare(strict_types=1);

namespace Tests\Feature\Dpc;

use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\Dpc\Enums\DpcProposalStatus;
use App\Domain\Dpc\Enums\DpcStage;
use App\Domain\Dpc\Models\DpcCommitteeMember;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Dpc\Services\DpcCommitteeService;
use App\Domain\Dpc\Services\DpcNextStep;
use App\Domain\Dpc\Services\DpcProposalCompletenessService;
use App\Domain\Dpc\Services\DpcStageService;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\Master\Models\DpcType;
use App\Domain\Shared\Workflow\WorkflowTransition;
use App\Domain\Signature\Models\Signature;
use App\Enums\Role;
use Database\Seeders\LookupMasterSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Concerns\CompletesDpcProposals;
use Tests\Concerns\RaisesDpcProposals;
use Tests\TestCase;

class DpcProposalWorkflowTest extends TestCase
{
    use CompletesDpcProposals;
    use RaisesDpcProposals;
    use RefreshDatabase;

    private Department $department;

    private User $ao;

    private User $ah;

    private DepartmentPost $postFrom;

    private DepartmentPost $postTo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(LookupMasterSeeder::class);

        $this->department = Department::query()->create(['code' => 'HE', 'name' => 'Higher Education Department', 'status' => 'active']);
        $this->ao = User::factory()->assignedTo($this->department->id, Role::AuthorizedOfficer)->create();
        $this->ah = User::factory()->assignedTo($this->department->id, Role::AdministrativeHead)->create();

        $this->postFrom = DepartmentPost::query()->create(['department_id' => $this->department->id, 'name' => 'Under Secretary', 'class_level' => 'I', 'status' => 'active']);
        $this->postTo = DepartmentPost::query()->create(['department_id' => $this->department->id, 'name' => 'Deputy Secretary', 'class_level' => 'I', 'status' => 'active']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function draft(array $overrides = []): DpcProposal
    {
        return $this->raiseDpc($this->ao, $this->postFrom, $this->postTo, $overrides);
    }

    public function test_ao_can_create_and_submit_a_draft(): void
    {
        $proposal = $this->draft();
        $this->assertSame(DpcProposalStatus::Draft, $proposal->status);

        $this->makeProposalSubmittable($proposal);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $proposal))
            ->assertRedirect(route('dpc-proposals.show', $proposal));

        $this->assertSame(DpcProposalStatus::Submitted, $proposal->fresh()->status);
        $this->assertDatabaseHas('activity_timelines', ['event' => 'dpc_proposal.submit', 'subject_id' => $proposal->id]);
    }

    /**
     * MoM of 27 November 2026, point 4: the AO submits without the committee; the AH
     * composes it at review, and approves only with it complete.
     */
    public function test_the_ah_approves_only_with_the_committee_the_ah_composed(): void
    {
        $proposal = $this->draft();
        $this->makeProposalSubmittable($proposal);
        DpcCommitteeMember::query()->where('dpc_proposal_id', $proposal->id)->delete();

        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $proposal))->assertSessionHasNoErrors();
        $this->assertSame(DpcProposalStatus::Submitted, $proposal->fresh()->status, 'The AO submits without a committee.');
        $this->assertContains(__('dpc.stage.items.committee'), app(DpcStageService::class)->pendingItems($proposal->fresh(), DpcStage::Ah));

        $this->acceptAdministratively($proposal);
        $this->actingAs($this->ah)->post(route('dpc-proposals.approve', $proposal))->assertSessionHasErrors();
        $this->assertSame(DpcProposalStatus::Submitted, $proposal->fresh()->status, 'No approval without the committee.');

        // Said before the eSign, not after it (CGPSC correction list, item 11, 2026-12-06).
        $gap = __('dpc.committee.required_before_approval', ['detail' => __('dpc.committee.none_named')]);
        $this->actingAs($this->ah)->get(route('dpc-proposals.review', [$proposal, 5]))->assertOk()
            ->assertSee('id="dpc-approve-committee-gap"', false)->assertSee($gap)
            ->assertSee('id="dpc-approve-compose-committee"', false)
            ->assertSee(route('dpc-proposals.committee', $proposal), false)
            ->assertDontSee('id="dpc-approve"', false);
        // The link is the allotted AH's alone: the AO may not compose it.
        $this->assertFalse($this->ao->can('manageCommittee', $proposal->fresh()));
        $this->actingAs($this->ah)->get(route('esign.show', ['kind' => 'dpc-approve', 'uuid' => $proposal->uuid]))
            ->assertRedirect(route('dpc-proposals.show', $proposal))
            ->assertSessionHasErrors(['workflow' => $gap]);

        app(DpcCommitteeService::class)->compose($proposal->fresh(), $this->committeeRows($proposal), $this->ah);
        $this->actingAs($this->ah)->post(route('dpc-proposals.approve', $proposal))->assertSessionHasNoErrors();
        $this->assertSame(DpcProposalStatus::PendingSecretary, $proposal->fresh()->status);
    }

    /**
     * The AO is never pointed at the committee (2026-12-14): it is the AH's, composed
     * after the AO submits. Neither the readiness card, its Complete button nor the
     * next step names it to the AO, the committee screen stays forbidden to the AO,
     * the AO submits with no committee at all, and the allotted AH composes it then.
     */
    /**
     * The page in four tabs (2026-12-15): what to do now with the readiness steps on one
     * row and the actions, then the sections, the calculation and order, the history.
     */
    public function test_the_proposal_page_is_in_tabs_with_a_one_row_readiness(): void
    {
        $proposal = $this->draft();
        $checklist = app(DpcProposalCompletenessService::class)->submissionChecklist($proposal);
        $next = collect($checklist)->first(fn (array $section): bool => ! $section['complete']);
        $this->assertNotNull($next);

        $page = (string) $this->actingAs($this->ao)->get(route('dpc-proposals.show', $proposal))->assertOk()
            ->assertSee('id="dpc-tabs"', false)
            ->assertSee('js/dpc-tabs.js', false)
            ->assertSee(__('dpc.show.readiness_next', ['section' => $next['label']]))
            ->assertSee('data-sections-done>'.collect($checklist)->where('complete', true)->count().'/'.count($checklist), false)
            ->getContent();

        // Each piece in its own tab, in this order.
        $order = ['id="dpc-tab-overview"', 'id="dpc-readiness-steps"', 'id="dpc-readiness-next"', 'id="dpc-submit"',
            'id="dpc-tab-sections"', 'id="proposal-effective-date"',
            'id="dpc-tab-calculation"', 'id="section-promotion-order"',
            'id="dpc-tab-history"', e(__('ui.workflow_history'))];
        $at = array_map(fn (string $needle): int|false => strpos($page, $needle), $order);
        $this->assertNotContains(false, $at, 'Every piece is on the page.');
        $sorted = $at;
        sort($sorted);
        $this->assertSame($sorted, $at, 'Each piece sits in its own tab, in order.');

        // Every outstanding step still leads the AO to its screen, now from its pill.
        foreach ($checklist as $section) {
            if (! $section['complete']) {
                $this->assertStringContainsString('href="'.route($section['route'], $proposal).'"', $page);
            }
        }

        // All complete: the row says so, and the Sections tab counts every one.
        $this->makeProposalSubmittable($proposal);
        $done = app(DpcProposalCompletenessService::class)->submissionChecklist($proposal->fresh());
        $this->actingAs($this->ao)->get(route('dpc-proposals.show', $proposal))->assertOk()
            ->assertSee(__('dpc.show.readiness_all_done'))
            ->assertSee('data-sections-done>'.count($done).'/'.count($done), false);
    }

    public function test_the_ao_is_never_asked_to_compose_the_committee(): void
    {
        $proposal = $this->draft();
        $committeeUrl = route('dpc-proposals.committee', $proposal);
        $committeeStep = __('dpc.next_step.complete_section', ['section' => 'DPC Committee']);

        // A fresh draft: other sections are outstanding, and none of them is the committee.
        $this->assertNotContains('committee', array_column(app(DpcProposalCompletenessService::class)->submissionChecklist($proposal), 'key'));
        $this->assertNotSame('checklist-committee', app(DpcNextStep::class)->for($proposal, $this->ao)['target'] ?? null);
        $this->actingAs($this->ao)->get(route('dpc-proposals.show', $proposal))->assertOk()
            ->assertSee('id="checklist-working_officers"', false)
            ->assertDontSee('id="checklist-committee"', false)
            ->assertDontSee($committeeUrl, false)
            ->assertDontSee($committeeStep)
            ->assertDontSee('id="manage-committee"', false);

        // Everything else complete, the committee empty: the AO is told to submit.
        $this->makeProposalSubmittable($proposal);
        DpcCommitteeMember::query()->where('dpc_proposal_id', $proposal->id)->delete();
        $this->assertNotNull(app(DpcProposalCompletenessService::class)->committeeGap($proposal->fresh()), 'The committee really is incomplete.');
        $this->assertSame([], app(DpcProposalCompletenessService::class)->missingSections($proposal->fresh()));
        $this->assertSame('dpc-submit', app(DpcNextStep::class)->for($proposal->fresh(), $this->ao)['target'] ?? null);
        $this->actingAs($this->ao)->get(route('dpc-proposals.show', $proposal))->assertOk()
            ->assertSee(__('dpc.next_step.submit'))
            ->assertDontSee('id="checklist-committee"', false)
            ->assertDontSee($committeeUrl, false)
            ->assertDontSee($committeeStep);

        // Authorization unchanged: the committee screen and its save stay forbidden to the AO.
        $this->actingAs($this->ao)->get($committeeUrl)->assertForbidden();
        $this->actingAs($this->ao)->put(route('dpc-proposals.committee.update', $proposal), ['members' => []])->assertForbidden();

        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $proposal))->assertSessionHasNoErrors();
        $this->assertSame(DpcProposalStatus::Submitted, $proposal->fresh()->status);

        // Submitted: the allotted AH opens the committee screen and composes it.
        $this->assertTrue($this->ah->can('manageCommittee', $proposal->fresh()));
        $this->actingAs($this->ah)->get(route('dpc-proposals.show', $proposal))->assertSee('id="manage-committee"', false);
        $this->actingAs($this->ah)->get($committeeUrl)->assertOk();
        $this->actingAs($this->ao)->get($committeeUrl)->assertForbidden();
        app(DpcCommitteeService::class)->compose($proposal->fresh(), $this->committeeRows($proposal), $this->ah);
        $this->assertNull(app(DpcProposalCompletenessService::class)->committeeGap($proposal->fresh()));
    }

    public function test_ah_approval_is_a_single_transition_with_one_signature_and_generates_dpc_id(): void
    {
        // owen-it/laravel-auditing treats PHPUnit's CLI process as "console"
        // and skips recording by default (config/audit.php `console` =>
        // false) — enable it for this assertion only, to prove the audit
        // trail really fires once per approval rather than assuming it.
        config(['audit.console' => true]);

        $proposal = $this->draft();
        $this->makeProposalSubmittable($proposal);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $proposal));

        $this->acceptAdministratively($proposal); // the AH's Administrative Acceptance (2026-11-30)
        $this->actingAs($this->ah)->post(route('dpc-proposals.approve', $proposal))
            ->assertRedirect(route('dpc-proposals.show', $proposal));

        $proposal->refresh();
        // The AH's approval goes to the Secretary, CGPSC; the Secretary forwards it (2026-11-14).
        $this->assertSame(DpcProposalStatus::PendingSecretary, $proposal->status);
        $this->assertNotNull($proposal->approved_at);
        $this->assertNull($proposal->forwarded_at);
        $this->assertNotNull($proposal->signature_id);
        // Change item 18: the number was issued when the draft was raised, so
        // approval finds it already there rather than minting it.
        $this->assertSame('DPC-2026-HE-0001', $proposal->dpc_code);

        // Decision 1 — exactly one of each, not five.
        $this->assertSame(1, Signature::query()->where('signable_type', $proposal->getMorphClass())->where('signable_id', $proposal->id)->where('signed_path', 'not like', '%-submission.txt')->count());
        // The AO eSigned the submission (MoM of 2026-10-29).
        $this->assertSame(1, Signature::query()->where('signable_type', $proposal->getMorphClass())->where('signable_id', $proposal->id)->where('signed_path', 'like', '%-submission.txt')->count());
        $this->assertSame(1, WorkflowTransition::query()->where('workflow', 'dpc_proposal')->where('event', 'approve')->where('subject_id', $proposal->id)->count());
        $this->assertSame(1, DB::table('activity_timelines')->where('event', 'dpc_proposal.approve')->where('subject_id', $proposal->id)->count());
        // Exactly one audit row records the approval itself (a separate,
        // equally-legitimate audit row exists for the earlier submit).
        $this->assertSame(1, DB::table('audits')
            ->where('auditable_type', $proposal->getMorphClass())
            ->where('auditable_id', $proposal->id)
            ->where('event', 'updated')
            ->where('new_values', 'like', '%"status":"pending_secretary"%')
            ->count());
    }

    public function test_dpc_id_serial_increments_per_department_per_year(): void
    {
        $first = $this->draft();
        $this->makeProposalSubmittable($first);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $first));
        $this->acceptAdministratively($first); // the AH's Administrative Acceptance (2026-11-30)
        $this->actingAs($this->ah)->post(route('dpc-proposals.approve', $first));

        // A second DPC for the same exercise — item 19's "additional vacancies"
        // case. Raised under the same order, and therefore a new number.
        $second = $this->draft();
        $this->makeProposalSubmittable($second);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $second));
        $this->acceptAdministratively($second); // the AH's Administrative Acceptance (2026-11-30)
        $this->actingAs($this->ah)->post(route('dpc-proposals.approve', $second));

        $this->assertSame('DPC-2026-HE-0001', $first->fresh()->dpc_code);
        $this->assertSame('DPC-2026-HE-0002', $second->fresh()->dpc_code);
    }

    public function test_ao_cannot_approve(): void
    {
        $proposal = $this->draft();
        $this->makeProposalSubmittable($proposal);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $proposal));

        $this->acceptAdministratively($proposal); // the AH's Administrative Acceptance (2026-11-30)
        $this->actingAs($this->ao)->post(route('dpc-proposals.approve', $proposal))
            ->assertForbidden();

        $this->assertSame(DpcProposalStatus::Submitted, $proposal->fresh()->status);
    }

    public function test_illegal_transition_is_rejected(): void
    {
        $proposal = $this->draft(); // still DRAFT

        $this->acceptAdministratively($proposal); // the AH's Administrative Acceptance (2026-11-30)
        $this->actingAs($this->ah)->post(route('dpc-proposals.approve', $proposal))
            ->assertForbidden();

        $this->assertSame(DpcProposalStatus::Draft, $proposal->fresh()->status);
    }

    public function test_ah_can_return_with_remarks(): void
    {
        $proposal = $this->draft();
        $this->makeProposalSubmittable($proposal);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $proposal));

        $this->actingAs($this->ah)->post(route('dpc-proposals.return', $proposal), ['return_remarks' => 'Wrong post selected.'])
            ->assertRedirect(route('dpc-proposals.show', $proposal));

        $proposal->refresh();
        $this->assertSame(DpcProposalStatus::Returned, $proposal->status);
        $this->assertSame('Wrong post selected.', $proposal->return_remarks);
    }

    public function test_review_and_circulation_types_are_rejected_here(): void
    {
        $reviewType = DpcType::query()->where('code', 'review')->firstOrFail();
        $preDpc = $this->sanctioningPreDpc($this->postFrom, $this->postTo);

        $this->actingAs($this->ao)->post(
            route('dpc-proposals.store'),
            $this->dpcStorePayload($preDpc, ['dpc_type_id' => $reviewType->id]),
        )->assertSessionHasErrors('dpc_type_id');

        $this->assertSame(0, DpcProposal::query()->count());
    }

    /**
     * Change item 11. The post pair is no longer chosen on this screen, so the
     * rules about *which* pair is legitimate moved to the Pre-DPC and are asserted
     * in `PreDpcExerciseTest`. What this screen enforces is which sanctioning
     * order may be raised under, and that the inheritance actually happens.
     */
    public function test_the_proposal_inherits_everything_the_pre_dpc_settled(): void
    {
        $preDpc = $this->sanctioningPreDpc($this->postFrom, $this->postTo);

        $this->actingAs($this->ao)->post(route('dpc-proposals.store'), $this->dpcStorePayload($preDpc))
            ->assertRedirect();

        $proposal = DpcProposal::query()->latest('id')->firstOrFail();

        $this->assertSame($preDpc->id, $proposal->pre_dpc_proposal_id);
        $this->assertSame($preDpc->dpc_year, $proposal->dpc_year);
        $this->assertSame($this->postFrom->id, $proposal->promotion_from_post_id);
        $this->assertSame($this->postTo->id, $proposal->promotion_to_post_id);
        $this->assertSame($preDpc->pay_scale_id, $proposal->pay_scale_id);
        $this->assertSame($preDpc->class_level?->value, $proposal->class_level?->value);
        $this->assertSame($preDpc->promotion_duration_years, $proposal->promotion_duration_years);
    }

    /**
     * Change item 12: the Proposal Date is always generated.
     */
    public function test_the_proposal_date_is_generated_and_cannot_be_supplied(): void
    {
        $preDpc = $this->sanctioningPreDpc($this->postFrom, $this->postTo);

        $this->actingAs($this->ao)->post(
            route('dpc-proposals.store'),
            $this->dpcStorePayload($preDpc, ['proposal_date' => '2001-01-01']),
        )->assertRedirect();

        $proposal = DpcProposal::query()->latest('id')->firstOrFail();

        $this->assertTrue(
            $proposal->proposal_date->isToday(),
            'The Proposal Date must be generated, not taken from the request.',
        );
    }

    /**
     * Change item 18: the number exists from creation, so a proposal that has
     * never been approved can still be cited.
     */
    public function test_the_dpc_number_is_issued_at_creation_and_revision_one_is_opened(): void
    {
        $proposal = $this->draft();

        $this->assertSame('DPC-2026-HE-0001', $proposal->dpc_code);
        $this->assertSame(1, $proposal->revision_number);
        $this->assertSame(1, $proposal->revisions()->count());
    }

    /**
     * Change item 18: a return bumps the revision and leaves the number alone.
     */
    public function test_a_return_bumps_the_revision_and_keeps_the_number(): void
    {
        $proposal = $this->draft();
        $number = $proposal->dpc_code;

        $this->makeProposalSubmittable($proposal, $this->ao);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $proposal));
        $this->actingAs($this->ah)->post(route('dpc-proposals.return', $proposal), ['return_remarks' => 'Correct the CR entries.']);

        $proposal->refresh();

        $this->assertSame($number, $proposal->dpc_code, 'A return must never change the DPC Number.');
        $this->assertSame(2, $proposal->revision_number);
        $this->assertSame(2, $proposal->revisions()->count());

        $first = $proposal->revisions()->where('revision_number', 1)->sole();
        $this->assertSame('Correct the CR entries.', $first->return_reason);
        $this->assertNotNull($first->returned_at);
        $this->assertSame($this->ah->id, $first->returned_by);
        $this->assertSame($this->ao->id, $first->submitted_by);
    }

    /**
     * A closed revision is history. The register requires previous revisions to be
     * read-only for audit, and a history the application can edit is not a history.
     */
    public function test_a_superseded_revision_cannot_be_edited(): void
    {
        $proposal = $this->draft();

        $this->makeProposalSubmittable($proposal, $this->ao);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $proposal));
        $this->actingAs($this->ah)->post(route('dpc-proposals.return', $proposal), ['return_remarks' => 'Fix it.']);

        $first = $proposal->refresh()->revisions()->where('revision_number', 1)->sole();

        $this->expectException(LogicException::class);
        $first->forceFill(['return_reason' => 'Something else entirely'])->save();
    }

    public function test_a_revision_cannot_be_deleted(): void
    {
        $proposal = $this->draft();

        $this->expectException(LogicException::class);
        $proposal->revisions()->sole()->delete();
    }

    public function test_a_pre_dpc_that_is_not_approved_cannot_be_raised_under(): void
    {
        $preDpc = $this->sanctioningPreDpc($this->postFrom, $this->postTo);
        $preDpc->forceFill(['status' => 'draft', 'active_flag' => null])->save();

        $this->actingAs($this->ao)->post(route('dpc-proposals.store'), $this->dpcStorePayload($preDpc))
            ->assertSessionHasErrors('pre_dpc_proposal_id');

        $this->assertSame(0, DpcProposal::query()->count());
    }

    public function test_a_superseded_pre_dpc_cannot_be_raised_under(): void
    {
        $preDpc = $this->sanctioningPreDpc($this->postFrom, $this->postTo);

        // Approved, but no longer the order in force for its exercise (item 9).
        $preDpc->forceFill(['active_flag' => null])->save();

        $this->actingAs($this->ao)->post(route('dpc-proposals.store'), $this->dpcStorePayload($preDpc))
            ->assertSessionHasErrors('pre_dpc_proposal_id');

        $this->assertSame(0, DpcProposal::query()->count());
    }

    public function test_another_departments_pre_dpc_cannot_be_raised_under(): void
    {
        $other = Department::query()->create(['code' => 'ME', 'name' => 'Medical Education Department', 'status' => 'active']);
        $from = DepartmentPost::query()->create(['department_id' => $other->id, 'name' => 'Lecturer', 'class_level' => 'II', 'status' => 'active']);
        $to = DepartmentPost::query()->create(['department_id' => $other->id, 'name' => 'Assistant Professor', 'class_level' => 'I', 'status' => 'active']);

        $foreign = $this->sanctioningPreDpc($from, $to);

        $this->actingAs($this->ao)->post(route('dpc-proposals.store'), $this->dpcStorePayload($foreign))
            ->assertSessionHasErrors('pre_dpc_proposal_id');

        $this->assertSame(0, DpcProposal::query()->count());
    }

    public function test_ao_cannot_view_another_departments_proposal(): void
    {
        $proposal = $this->draft();

        $otherDepartment = Department::query()->create(['code' => 'ME', 'name' => 'Medical Education Department', 'status' => 'active']);
        $otherAo = User::factory()->assignedTo($otherDepartment->id, Role::AuthorizedOfficer)->create();

        $this->actingAs($otherAo)->get(route('dpc-proposals.show', $proposal))->assertForbidden();
    }
}
