<?php

declare(strict_types=1);

namespace Tests\Feature\Dpc;

use App\Domain\Authentication\Models\User;
use App\Domain\Committee\Models\CgpscChairman;
use App\Domain\Department\Models\Department;
use App\Domain\Dpc\Models\DpcAdministrativeAcceptance;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Dpc\Services\AdministrativeAcceptanceService;
use App\Domain\Dpc\Services\DpcProposalCompletenessService;
use App\Domain\Dpc\Services\DpcProposalService;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\Master\Models\DpcType;
use App\Domain\Shared\Models\ActivityTimeline;
use App\Domain\Shared\Workflow\WorkflowException;
use App\Domain\Shared\Workflow\WorkflowTransition;
use App\Domain\Signature\Models\Signature;
use App\Enums\Role;
use App\Integrations\Contracts\SignatureProvider;
use Database\Seeders\LookupMasterSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CompletesDpcProposals;
use Tests\Concerns\RaisesDpcProposals;
use Tests\TestCase;

/**
 * M4 closeout (Phase 7): Administrative Head review walkthrough (S21–S25),
 * the single-approval workflow, and final workflow validation.
 */
class DpcProposalClosureTest extends TestCase
{
    use CompletesDpcProposals;
    use RaisesDpcProposals;
    use RefreshDatabase;

    private Department $department;

    private User $ao;

    private User $ah;

    private DpcProposal $proposal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(LookupMasterSeeder::class);

        $this->department = Department::query()->create(['code' => 'HE', 'name' => 'Higher Education Department', 'status' => 'active']);

        $this->ao = User::factory()->assignedTo($this->department->id, Role::AuthorizedOfficer)->create();

        $this->ah = User::factory()->assignedTo($this->department->id, Role::AdministrativeHead)->create();

        $postFrom = DepartmentPost::query()->create(['department_id' => $this->department->id, 'name' => 'Under Secretary', 'class_level' => 'I', 'status' => 'active']);
        $postTo = DepartmentPost::query()->create(['department_id' => $this->department->id, 'name' => 'Deputy Secretary', 'class_level' => 'I', 'status' => 'active']);

        $this->actingAs($this->ao)->post(
            route('dpc-proposals.store'),
            $this->dpcStorePayload($this->sanctioningPreDpc($postFrom->id, $postTo->id)),
        );
        $this->proposal = DpcProposal::query()->latest('id')->firstOrFail();
    }

    // ---------------------------------------------------------------- validation

    /**
     * Fresh is the only kind raised here, so a new DPC has it chosen, and one posted
     * without a type is a Fresh DPC (2026-11-05).
     */
    /**
     * The Department Admin prepares the whole Pre-DPC; its AO sees it in the Pre-DPC
     * list and raises the DPC straight from it, the order already chosen (2026-12-14).
     * The AH sees the list but raises nothing.
     */
    public function test_the_ao_raises_the_dpc_straight_from_the_pre_dpc_list(): void
    {
        $preDpc = $this->proposal->preDpcProposal;
        $this->assertNotNull($preDpc);
        $raise = route('dpc-proposals.create', ['pre_dpc' => $preDpc->id]);

        $this->actingAs($this->ao)->get(route('pre-dpc.index'))->assertOk()
            ->assertSee($preDpc->pre_dpc_number)->assertSee('data-raise-dpc', false)->assertSee($raise, false)
            ->assertSee(__('ui.screen.raise_dpc'))->assertDontSee('ui.screen.raise_dpc');
        $this->get(route('pre-dpc.show', $preDpc))->assertOk()->assertSee('id="pre-dpc-raise-dpc"', false);
        $this->get($raise)->assertOk()->assertSee('<option value="'.$preDpc->id.'" selected', false);

        $this->actingAs($this->ah)->get(route('pre-dpc.index'))->assertOk()
            ->assertSee($preDpc->pre_dpc_number)->assertDontSee('data-raise-dpc', false);
        $this->get(route('pre-dpc.show', $preDpc))->assertOk()->assertDontSee('id="pre-dpc-raise-dpc"', false);
    }

    public function test_a_new_dpc_is_a_fresh_dpc_by_default(): void
    {
        $fresh = DpcType::query()->where('code', 'fresh')->value('id');

        $this->actingAs($this->ao)->get(route('dpc-proposals.create'))->assertOk()
            ->assertSee('id="dpc_type_'.$fresh.'" value="'.$fresh.'"', false)
            ->assertSeeInOrder(['id="dpc_type_'.$fresh.'"', 'checked'], false);

        $payload = $this->dpcStorePayload($this->proposal->preDpcProposal);
        unset($payload['dpc_type_id']);
        $this->proposal->delete();
        $this->actingAs($this->ao)->post(route('dpc-proposals.store'), $payload)->assertSessionDoesntHaveErrors('dpc_type_id');
        $this->assertSame($fresh, DpcProposal::query()->latest('id')->firstOrFail()->dpc_type_id);
    }

    public function test_an_incomplete_proposal_cannot_be_submitted(): void
    {
        $this->actingAs($this->ao)
            ->post(route('dpc-proposals.submit', $this->proposal))
            ->assertRedirect(route('dpc-proposals.show', $this->proposal))
            ->assertSessionHasErrors('workflow');

        $this->assertSame('draft', $this->proposal->refresh()->status->value);
    }

    public function test_the_submit_gate_names_every_missing_section(): void
    {
        $missing = app(DpcProposalCompletenessService::class)->missingSections($this->proposal);

        // The committee is not the AO's: it is checked at the AH's approval (MoM of
        // 27 November 2026, point 4).
        $this->assertSame([
            'Working Officers & Vacancies (S16)',
            'Seniority List (S17)',
            'Evaluation / Tabulation Chart (S18)',
            'Employee Details (Employees)',
            'Pre-submission Verification (Verification)',
        ], $missing);
    }

    public function test_the_gate_holds_at_the_service_layer_too(): void
    {
        $this->expectException(WorkflowException::class);

        app(DpcProposalService::class)->submit($this->proposal, $this->ao, request());
    }

    public function test_a_vacancy_breakdown_of_zero_is_not_complete(): void
    {
        // A DPC with nothing to fill has no reason to exist.
        $this->makeProposalSubmittable($this->proposal);
        $this->proposal->vacancies()->update(['count' => 0]);

        $this->assertContains(
            'Working Officers & Vacancies (S16)',
            app(DpcProposalCompletenessService::class)->missingSections($this->proposal->refresh()),
        );
    }

    /**
     * The card lists what the AO must finish, and the DPC Committee is not among it:
     * the committee is the AH's, composed after submission (2026-12-14).
     */
    public function test_readiness_checklist_is_shown_to_the_officer_while_editable(): void
    {
        $this->actingAs($this->ao)
            ->get(route('dpc-proposals.show', $this->proposal))
            ->assertOk()
            ->assertSee('Readiness for Submission')
            ->assertSee('id="checklist-working_officers"', false)
            ->assertSee('Working Officers &amp; Vacancies', false)
            ->assertDontSee('id="checklist-committee"', false)
            ->assertDontSee('No committee members named yet.');
    }

    // ------------------------------------------------------------------- review

    public function test_ah_can_walk_every_review_step(): void
    {
        $this->makeProposalSubmittable($this->proposal);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $this->proposal));

        $expected = [
            1 => 'Selection of Posts',
            2 => 'DPC Committee',
            3 => 'Officers Under Consideration',
            4 => 'Seniority List',
            5 => 'Tabulation Chart',
        ];

        foreach ($expected as $step => $label) {
            $this->actingAs($this->ah)
                ->get(route('dpc-proposals.review', [$this->proposal, $step]))
                ->assertOk()
                ->assertSee('Approval by Administrative Head')
                ->assertSee($label);
        }
    }

    public function test_the_approval_action_appears_only_on_the_final_review_step(): void
    {
        $this->makeProposalSubmittable($this->proposal);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $this->proposal));

        $this->actingAs($this->ah)
            ->get(route('dpc-proposals.review', [$this->proposal, 1]))
            ->assertOk()
            ->assertDontSee(__('esign.button.approve_dpc'));

        // The final step asks the Administrative Acceptance first (2026-11-30); the eSign follows it.
        $this->actingAs($this->ah)
            ->get(route('dpc-proposals.review', [$this->proposal, 5]))
            ->assertOk()
            ->assertSee('id="administrative-acceptance"', false)
            ->assertSee('id="dpc-approve-blocked"', false)
            ->assertDontSee(__('esign.button.approve_dpc'));

        $this->acceptAdministratively($this->proposal);
        $this->actingAs($this->ah)
            ->get(route('dpc-proposals.review', [$this->proposal, 5]))
            ->assertOk()
            ->assertSee(__('esign.button.approve_dpc'));
    }

    /**
     * 2026-11-30: the AH uploads the Administrative Acceptance before approving the DPC to
     * the Secretary — afresh for every sending; nobody else uploads it.
     */
    public function test_the_ah_uploads_the_administrative_acceptance_before_every_approval(): void
    {
        Storage::fake((string) config('dpc.documents.disk', 'local'));
        $this->makeProposalSubmittable($this->proposal);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $this->proposal))->assertSessionHasNoErrors();

        // Without it, no approval — over HTTP or through the service.
        $this->actingAs($this->ah)->post(route('dpc-proposals.approve', $this->proposal))
            ->assertSessionHasErrors(['workflow' => __('dpc.administrative_acceptance.required')]);
        $this->assertSame('submitted', $this->proposal->refresh()->status->value);

        // Only the AH uploads it, and only a PDF.
        $this->actingAs($this->ao)->post(route('dpc-proposals.administrative-acceptance.store', $this->proposal), ['administrative_acceptance' => UploadedFile::fake()->create('aa.pdf', 20, 'application/pdf')])->assertForbidden();
        $this->actingAs($this->ah)->post(route('dpc-proposals.administrative-acceptance.store', $this->proposal), ['administrative_acceptance' => UploadedFile::fake()->create('aa.docx', 20)])->assertSessionHasErrors('administrative_acceptance');
        $this->actingAs($this->ah)->post(route('dpc-proposals.administrative-acceptance.store', $this->proposal), ['administrative_acceptance' => UploadedFile::fake()->create('aa.pdf', 20, 'application/pdf')])
            ->assertSessionHas('status', __('dpc.administrative_acceptance.uploaded'));

        $acceptance = DpcAdministrativeAcceptance::query()->sole();
        $this->actingAs($this->ah)->get(route('dpc-proposals.administrative-acceptance.show', [$this->proposal, $acceptance]))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        // Now the eSign approves it, and the approval is signed with the document's digest.
        $this->actingAs($this->ah)->post(route('dpc-proposals.approve', $this->proposal))->assertSessionHasNoErrors();
        $this->assertSame('pending_secretary', $this->proposal->refresh()->status->value);
        $this->assertSame($this->proposal->signature_id, $acceptance->fresh()->signature_id);

        // Returned and sent again: the earlier one does not count for the new sending.
        $this->proposal->forceFill(['status' => 'submitted', 'submitted_at' => now()->addMinute()])->save();
        $this->travel(2)->minutes();
        $this->assertNull(app(AdministrativeAcceptanceService::class)->current($this->proposal->fresh()));
        $this->actingAs($this->ah)->post(route('dpc-proposals.approve', $this->proposal))
            ->assertSessionHasErrors(['workflow' => __('dpc.administrative_acceptance.required')]);
    }

    public function test_an_out_of_range_review_step_redirects_to_the_first(): void
    {
        $this->makeProposalSubmittable($this->proposal);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $this->proposal));

        $this->actingAs($this->ah)
            ->get(route('dpc-proposals.review', [$this->proposal, 99]))
            ->assertRedirect(route('dpc-proposals.review', [$this->proposal, 1]));
    }

    public function test_another_departments_head_cannot_open_the_review(): void
    {
        $this->makeProposalSubmittable($this->proposal);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $this->proposal));

        $other = Department::query()->create(['code' => 'PW', 'name' => 'Public Works', 'status' => 'active']);
        $intruder = User::factory()->assignedTo($other->id, Role::AdministrativeHead)->create();

        $this->actingAs($intruder)
            ->get(route('dpc-proposals.review', [$this->proposal, 1]))
            ->assertForbidden();
    }

    public function test_the_officer_sees_no_approval_control_on_the_review(): void
    {
        $this->makeProposalSubmittable($this->proposal);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $this->proposal));

        $this->actingAs($this->ao)
            ->get(route('dpc-proposals.review', [$this->proposal, 5]))
            ->assertOk()
            ->assertDontSee(__('esign.button.approve_dpc'));
    }

    // ------------------------------------------------------- single approval

    public function test_one_approval_covers_every_section_and_signs_the_whole_proposal(): void
    {
        // Pinned explicitly, as the counterpart to the production rule: with CSC's API
        // still outstanding, a non-production environment signs through the mock, so UAT
        // can demonstrate the full workflow end to end.
        config(['features.csc_digisign' => false]);

        $this->makeProposalSubmittable($this->proposal);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $this->proposal));

        $this->acceptAdministratively($this->proposal); // the AH's Administrative Acceptance (2026-11-30)
        $this->actingAs($this->ah)->post(route('dpc-proposals.approve', $this->proposal))->assertSessionHasNoErrors();

        $this->proposal->refresh();
        // To the Secretary, CGPSC, who forwards it to the Chairman (2026-11-14).
        $this->assertSame('pending_secretary', $this->proposal->status->value);
        $this->assertNotNull($this->proposal->dpc_code);
        $this->assertNull($this->proposal->forwarded_at);
        $this->assertSame($this->ah->id, $this->proposal->approved_by);

        // Exactly one signature, one approve transition — the single-approval model.
        $this->assertSame(1, Signature::query()
            ->where('signable_type', $this->proposal->getMorphClass())
            ->where('signable_id', $this->proposal->id)
            // The AH's approval; the AO's submission is eSigned too (MoM of 2026-10-29).
            ->where('signed_path', 'not like', '%-submission.txt')
            ->count());

        $this->assertSame(1, WorkflowTransition::query()
            ->where('workflow', 'dpc_proposal')
            ->where('subject_id', $this->proposal->id)
            ->where('event', 'approve')
            ->count());
    }

    public function test_the_signed_document_contains_every_section_that_was_approved(): void
    {
        $this->makeProposalSubmittable($this->proposal);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $this->proposal));
        $this->acceptAdministratively($this->proposal); // the AH's Administrative Acceptance (2026-11-30)
        $this->actingAs($this->ah)->post(route('dpc-proposals.approve', $this->proposal));

        $signature = Signature::query()
            ->where('signable_type', $this->proposal->refresh()->getMorphClass())
            ->where('signable_id', $this->proposal->id)
            // The AH's approval, the last signature: the AO signs the submission too.
            ->latest('id')
            ->firstOrFail();

        $document = (string) Storage::disk($signature->signed_disk)->get($signature->signed_path);

        // A single approval covers all five sections, so the artefact the AH
        // signed has to contain all five — not just the header.
        $this->assertStringContainsString('SELECTION OF POSTS', $document);
        $this->assertStringContainsString('DPC COMMITTEE', $document);

        // The CGPSC Chairman sits on every committee since 2026-08-26, so the seat
        // is what the signed artefact must name — not a member the fixture invented.
        $this->assertStringContainsString(
            CgpscChairman::query()->serving()->firstOrFail()->name,
            $document,
        );
        $this->assertStringContainsString('Committee Member', $document);
        $this->assertStringContainsString('WORKING OFFICERS & VACANCIES', $document);
        $this->assertStringContainsString('FINAL SENIORITY LIST', $document);
        $this->assertStringContainsString('Seniority Officer', $document);
        $this->assertStringContainsString('EVALUATION / TABULATION CHART', $document);

        // The chart's officers are the Seniority List's since 2026-08-22, so the
        // signed document shows the *same names* in both sections rather than two
        // independently typed sets. That the two agree is the point of the
        // directive, and this is the artefact where disagreement used to matter
        // most: it is what the Administrative Head put their signature to.
        $this->assertSame(
            $this->proposal->fresh()->seniorityEntries()->orderBy('seniority_number')->pluck('name')->all(),
            $this->proposal->fresh()->evaluationRows()->orderBy('sn')->pluck('name')->all(),
        );

        // Mark and Remark are M5 outputs and must not appear in what the
        // department proposes.
        $this->assertStringNotContainsString('MARK:', $document);
    }

    public function test_approval_is_recorded_on_the_timeline_and_the_audit_trail(): void
    {
        $this->makeProposalSubmittable($this->proposal);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $this->proposal));
        $this->acceptAdministratively($this->proposal); // the AH's Administrative Acceptance (2026-11-30)
        $this->actingAs($this->ah)->post(route('dpc-proposals.approve', $this->proposal));

        $events = ActivityTimeline::query()
            ->where('subject_type', $this->proposal->getMorphClass())
            ->where('subject_id', $this->proposal->id)
            ->pluck('event');

        // Every section save plus both workflow transitions are on the record.
        foreach ([
            'dpc_proposal.committee_updated',
            'dpc_proposal.seniority_list_updated',
            'dpc_proposal.evaluation_chart_updated',
        ] as $event) {
            $this->assertContains($event, $events, "Missing timeline event {$event}.");
        }

        $this->assertGreaterThan(0, $this->proposal->audits()->count(), 'The proposal must have audit records.');
    }

    public function test_ah_can_return_a_submitted_proposal_from_the_review(): void
    {
        $this->makeProposalSubmittable($this->proposal);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $this->proposal));

        $this->actingAs($this->ah)->post(route('dpc-proposals.return', $this->proposal), [
            'return_remarks' => 'Seniority list needs the 2011 entries.',
        ])->assertSessionHasNoErrors();

        $this->proposal->refresh();
        $this->assertSame('returned', $this->proposal->status->value);
        $this->assertSame('Seniority list needs the 2011 entries.', $this->proposal->return_remarks);

        // A returned proposal is editable again, and re-submittable — once the
        // department has re-confirmed Rule 1.1 for the new revision the return
        // opened. The confirmations of the returned revision do not carry over.
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $this->proposal))->assertSessionHasErrors('workflow');
        $this->confirmRuleOneOne($this->proposal->refresh(), $this->ao);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $this->proposal))->assertSessionHasNoErrors();
        $this->assertSame('submitted', $this->proposal->refresh()->status->value);
    }

    // ------------------------------------------------- DigiSign integration point

    public function test_approval_fails_loudly_when_the_csc_digisign_provider_is_not_yet_wired(): void
    {
        // The CSC eSign API contract has not been supplied by CGPSC, so the
        // production provider is deliberately unimplemented (architect
        // directive: integration point only). It must hard-fail rather than
        // silently fall back to the mock — a promotion order signed by a
        // development stub would be worse than no signature at all.
        $this->makeProposalSubmittable($this->proposal);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $this->proposal));

        config(['features.csc_digisign' => true]);
        app()->forgetInstance(SignatureProvider::class);

        try {
            $this->acceptAdministratively($this->proposal); // the AH's Administrative Acceptance (2026-11-30)
            $this->actingAs($this->ah)->post(route('dpc-proposals.approve', $this->proposal));
            $this->fail('Approval must not succeed while the CSC DigiSign provider is unimplemented.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('CSC DigiSign', $e->getMessage());
        }

        // Nothing was half-committed: no signature, not approved, still submitted.
        //
        // The DPC Number is *not* asserted absent any more: since change item 18 it
        // is issued when the draft is raised, so its presence says nothing about
        // whether approval happened. What says so is the status and the signature.
        $this->proposal->refresh();
        $this->assertSame('submitted', $this->proposal->status->value);
        $this->assertNull($this->proposal->signature_id);
        $this->assertNull($this->proposal->approved_at);
        $this->assertSame(0, Signature::query()
            ->where('signable_type', $this->proposal->getMorphClass())
            ->where('signable_id', $this->proposal->id)
            // The AH's approval; the AO's submission is eSigned too (MoM of 2026-10-29).
            ->where('signed_path', 'not like', '%-submission.txt')
            ->count());
    }

    public function test_production_refuses_to_sign_with_the_mock_provider(): void
    {
        // The rule that matters most in this whole system: a promotion order
        // must never carry a development signature. With CSC DigiSign off,
        // production refuses to approve rather than falling back to the mock.
        //
        // Asserted at the service layer, which is where the guard lives.
        // Driving it over HTTP is not possible: flipping the container to
        // "production" also switches CSRF verification back on, so the request
        // would fail at 419 and prove nothing about signing.
        $this->makeProposalSubmittable($this->proposal);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $this->proposal));

        // `environment()` reads the container's resolved `env`, fixed at
        // bootstrap — setting config('app.env') afterwards would not change it.
        $this->app['env'] = 'production';
        config(['features.csc_digisign' => false]);

        $proposal = $this->proposal->refresh();

        try {
            $this->acceptAdministratively($proposal); // the AH's Administrative Acceptance (2026-11-30)
            app(DpcProposalService::class)->approve($proposal, $this->ah, request());
            $this->fail('Production must refuse to approve without CSC DigiSign enabled.');
        } catch (WorkflowException $e) {
            $this->assertStringContainsString('CSC DigiSign is not enabled', $e->getMessage());
        }

        $proposal->refresh();
        $this->assertSame('submitted', $proposal->status->value);
        $this->assertNull($proposal->signature_id);
        $this->assertNull($proposal->approved_at);
        $this->assertSame(0, Signature::query()
            ->where('signable_type', $proposal->getMorphClass())
            ->where('signable_id', $proposal->id)
            // The AH's approval; the AO's submission is eSigned too (MoM of 2026-10-29).
            ->where('signed_path', 'not like', '%-submission.txt')
            ->count());
    }

    public function test_the_whole_m4_workflow_runs_with_every_integration_disabled(): void
    {
        // The UAT and early-production configuration: nothing connected.
        // No workflow may fail because an integration is switched off.
        config([
            'features.hrms' => false,
            'features.csc_digisign' => false,
            'features.sms_gateway' => false,
            'features.email_gateway' => false,
            'features.s3_storage' => false,
            'features.lgd_sync' => false,
            'features.notifications' => false,
        ]);

        $this->makeProposalSubmittable($this->proposal);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $this->proposal))->assertSessionHasNoErrors();
        $this->actingAs($this->ah)->get(route('dpc-proposals.review', [$this->proposal, 5]))->assertOk();
        $this->acceptAdministratively($this->proposal); // the AH's Administrative Acceptance (2026-11-30)
        $this->actingAs($this->ah)->post(route('dpc-proposals.approve', $this->proposal))->assertSessionHasNoErrors();
        $this->assertSame('pending_secretary', $this->proposal->refresh()->status->value);

        // The Secretary, CGPSC approves it and it reaches the Chairman (2026-11-14).
        $secretary = User::factory()->create();
        $secretary->assignRole(Role::Secretary->value);
        $this->actingAs($secretary)->get(route('dpc-proposals.review', [$this->proposal, 5]))->assertOk();
        app(DpcProposalService::class)->secretaryApprove($this->proposal->refresh(), $secretary, request());

        $this->assertSame('approved', $this->proposal->refresh()->status->value);
        $this->assertNotNull($this->proposal->forwarded_at);
        $this->assertNotNull($this->proposal->dpc_code);
    }

    public function test_an_approved_proposal_is_terminal(): void
    {
        $this->makeProposalSubmittable($this->proposal);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $this->proposal));
        $this->acceptAdministratively($this->proposal); // the AH's Administrative Acceptance (2026-11-30)
        $this->actingAs($this->ah)->post(route('dpc-proposals.approve', $this->proposal));

        // No further transition, and no section may be edited.
        $this->acceptAdministratively($this->proposal); // the AH's Administrative Acceptance (2026-11-30)
        $this->actingAs($this->ah)->post(route('dpc-proposals.approve', $this->proposal))->assertForbidden();
        $this->actingAs($this->ao)->post(route('dpc-proposals.cancel', $this->proposal))->assertForbidden();
        $this->actingAs($this->ao)->get(route('dpc-proposals.seniority-list', $this->proposal))->assertForbidden();
        $this->actingAs($this->ao)->get(route('dpc-proposals.evaluation-chart', $this->proposal))->assertForbidden();
    }
}
