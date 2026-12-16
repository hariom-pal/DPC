<?php

declare(strict_types=1);

namespace Tests\Feature\PreDpc;

use App\Domain\Allotment\Models\ProposalAllotment;
use App\Domain\Allotment\Services\ProposalAllotmentService;
use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\PreDpc\Enums\PreDpcStatus;
use App\Domain\PreDpc\Models\PreDpcProposal;
use App\Domain\PreDpc\Services\PreDpcProposalService;
use App\Domain\Signature\Models\Signature;
use App\Domain\Signature\Models\SignatureAttempt;
use App\Enums\MasterStatus;
use App\Enums\Role;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\PrescribesQualifications;
use Tests\TestCase;

/**
 * The eSign step before every submission and approval (2026-10-28): the officer
 * sees what they sign, consents, and signs — here through the simulator, which
 * is not a real eSign — and the name on the eSign decides.
 */
class EsignStepTest extends TestCase
{
    use PrescribesQualifications;
    use RefreshDatabase;

    private User $ao;

    private User $ah;

    /** The Department Admin, who builds and sends the Pre-DPC (2026-12-08). */
    private User $da;

    private PreDpcProposal $proposal;

    protected function setUp(): void
    {
        parent::setUp();
        // Not about the Vacancy Management record that goes with a submission (CombinedPreDpcVacancyTest).
        config(['dpc.pre_dpc_submission.with_vacancy' => false]);
        $this->seed(RolesAndPermissionsSeeder::class);

        $department = Department::query()->create(['code' => 'SE', 'name' => 'School Education', 'status' => 'active']);
        // 2026-12-08: the Department Admin sends, the AO accepts or sends back.
        $admin = $this->da = User::factory()->assignedTo($department, Role::DepartmentAdmin)->create(['name' => 'Ramesh Verma']);
        $this->ao = User::factory()->assignedTo($department, Role::AuthorizedOfficer)->create(['name' => 'Sunita Sharma']);
        $this->ah = User::factory()->assignedTo($department, Role::AdministrativeHead)->create(['name' => 'Mohan Das']);
        $target = DepartmentPost::query()->create(['department_id' => $department->id, 'name' => 'Deputy Director', 'class_level' => 'I', 'status' => MasterStatus::Active->value]);
        $feeder = DepartmentPost::query()->create(['department_id' => $department->id, 'name' => 'Assistant Director', 'class_level' => 'I', 'status' => MasterStatus::Active->value]);

        $this->proposal = app(PreDpcProposalService::class)->createDraft($department, $admin, [
            'dpc_year' => 2026, 'promotion_to_post_id' => $target->id, 'direct_recruitment_pct' => 0, 'promotion_recruitment_pct' => 100,
            'promotion_sources' => [['promotion_from_post_id' => $feeder->id, 'promotion_percentage' => 100, 'min_experience_years' => 5, 'cr_years' => 5, 'qualifying_total' => 25, 'qualification_ids' => $this->qualificationIds()]],
            'government_order_number' => 'GO/2026/SE/1', 'effective_from' => '2026-01-01',
        ]);
        app(ProposalAllotmentService::class)->allot($this->proposal, $this->ao, $this->ah, $admin);
    }

    private function esign(User $as, string $kind, string $name): void
    {
        $this->travel(2)->minutes(); // past the eSign rate limit between attempts
        if ($kind === 'pre-dpc-approve') {
            $this->agreePreDpc($this->proposal, $as); // both Agrees first (2026-12-16)
        }
        $this->actingAs($as)->post(route('esign.start', ['kind' => $kind, 'uuid' => $this->proposal->uuid]), ['consent' => '1', 'declaration' => '1'])
            ->assertRedirect();
        $reference = (string) session('esign.pending')['reference'];
        $this->get(route('esign.simulator', ['reference' => $reference]))->assertOk()->assertSee('value="'.$as->name.'"', false);
        $this->post(route('esign.simulator.submit'), ['reference' => $reference, 'decision' => 'sign', 'name' => $name])
            ->assertRedirect(route('pre-dpc.show', $this->proposal));
    }

    public function test_the_department_admin_signs_through_the_esign_step_before_the_pre_dpc_goes_to_the_ao(): void
    {
        $this->actingAs($this->da)->get(route('pre-dpc.send', $this->proposal))->assertOk()
            ->assertSee(route('esign.show', ['kind' => 'pre-dpc-submit', 'uuid' => $this->proposal->uuid]), false)
            ->assertSee(__('predpc.workflow.send'));
        $this->get(route('esign.show', ['kind' => 'pre-dpc-submit', 'uuid' => $this->proposal->uuid]))->assertOk()
            ->assertSee('Ramesh Verma')->assertSee($this->proposal->pre_dpc_number);

        // Consent first.
        $this->post(route('esign.start', ['kind' => 'pre-dpc-submit', 'uuid' => $this->proposal->uuid]), [])->assertSessionHasErrors('consent');

        // And the declaration, shown in Hindi and English (MoM of 2026-10-29).
        $this->get(route('esign.show', ['kind' => 'pre-dpc-submit', 'uuid' => $this->proposal->uuid]))
            ->assertSee(config('dpc.declarations.pre_dpc_submit.hi'))->assertSee(config('dpc.declarations.pre_dpc_submit.en'));
        $this->post(route('esign.start', ['kind' => 'pre-dpc-submit', 'uuid' => $this->proposal->uuid]), ['consent' => '1'])
            ->assertSessionHasErrors('declaration');

        $this->esign($this->da, 'pre-dpc-submit', 'Shri Ramesh Verma');
        $this->assertSame(PreDpcStatus::Submitted, $this->proposal->fresh()->status);
        $this->assertSame('verified', SignatureAttempt::query()->sole()->outcome);
        $this->assertSame('Pre-DPC and Vacancy Management submitted to AO successfully.', __('esign.done.pre_dpc_submit'));
        $this->assertSame(__('esign.done.pre_dpc_submit'), session('status'));

        // Sent, the tab is gone and its page refused: nothing is sent twice.
        $this->actingAs($this->da)->get(route('pre-dpc.show', $this->proposal))->assertOk()
            ->assertDontSee('data-pre-dpc-tab="send"', false)->assertDontSee('id="pre-dpc-go-to-send"', false);
        $this->get(route('pre-dpc.send', $this->proposal))->assertForbidden();

        // Its AO sees it highlighted at the top of the dashboard, with its activity;
        // no "New" badge, as nothing records yet whether the AO has opened it.
        $this->actingAs($this->ao)->get(route('dashboard'))->assertOk()
            ->assertSee('id="pre-dpc-received"', false)
            ->assertSee('data-received-pre-dpc="'.$this->proposal->uuid.'"', false)
            ->assertSee(__('predpc.received.activity'));
        $this->actingAs($this->da)->get(route('dashboard'))->assertOk()->assertDontSee('id="pre-dpc-received"', false);
    }

    /**
     * An incomplete Pre-DPC is refused before the eSign, not after it (2026-11-04):
     * the page lists what is missing with Submit disabled, and the eSign step sends
     * the Department Admin back without anything signed.
     */
    public function test_an_incomplete_pre_dpc_is_refused_before_the_esign_starts(): void
    {
        $this->proposal->forceFill(['government_order_number' => null])->save();
        $missing = 'The Adyatan Vibhagiy Bharti Niyam and its Publish Date are required before submitting.';

        $this->actingAs($this->da)->get(route('pre-dpc.send', $this->proposal))->assertOk()
            ->assertSee('id="pre-dpc-blockers"', false)
            ->assertSee($missing)
            ->assertSee('data-esign disabled', false);

        $this->get(route('esign.show', ['kind' => 'pre-dpc-submit', 'uuid' => $this->proposal->uuid]))
            ->assertRedirect(route('pre-dpc.show', $this->proposal))
            ->assertSessionHasErrors(['workflow' => $missing]);
        $this->post(route('esign.start', ['kind' => 'pre-dpc-submit', 'uuid' => $this->proposal->uuid]), ['consent' => '1', 'declaration' => '1'])
            ->assertRedirect(route('pre-dpc.show', $this->proposal))
            ->assertSessionHasErrors(['workflow' => $missing]);

        $this->assertNull(session('esign.pending'));
        $this->assertSame(0, SignatureAttempt::query()->count());
        $this->assertSame(PreDpcStatus::Draft, $this->proposal->fresh()->status);
    }

    /**
     * Sent only to an allotted AO (2026-12-08), and refused before the eSign starts,
     * not after the Department Admin has signed (2026-12-09): Send is disabled, the
     * page says to allot first and links to the allotment, and neither the eSign
     * screen nor its start creates anything.
     */
    public function test_a_pre_dpc_with_no_allotted_ao_is_refused_before_the_esign_starts(): void
    {
        ProposalAllotment::query()->update(['ended_at' => now()]);
        $this->assertNull($this->proposal->fresh()->currentAllotment);
        $message = __('predpc.blockers.no_allotment');

        $this->actingAs($this->da)->get(route('pre-dpc.send', $this->proposal))->assertOk()
            ->assertSee('id="pre-dpc-blockers"', false)
            ->assertSee($message)
            ->assertSee('href="'.route('department.allotments.pre-dpc.edit', $this->proposal).'" class="btn btn-warning btn-sm mt-2" id="pre-dpc-go-to-allotment"', false)
            ->assertSee('data-esign disabled', false);

        $this->get(route('esign.show', ['kind' => 'pre-dpc-submit', 'uuid' => $this->proposal->uuid]))
            ->assertRedirect(route('pre-dpc.show', $this->proposal))
            ->assertSessionHasErrors(['workflow' => $message]);
        $this->post(route('esign.start', ['kind' => 'pre-dpc-submit', 'uuid' => $this->proposal->uuid]), ['consent' => '1', 'declaration' => '1'])
            ->assertRedirect(route('pre-dpc.show', $this->proposal))
            ->assertSessionHasErrors(['workflow' => $message]);

        // No eSign request and no signature attempt.
        $this->assertNull(session('esign.pending'));
        $this->assertSame(0, SignatureAttempt::query()->count());
        $this->assertSame(0, Signature::query()->count());
        $this->assertSame(PreDpcStatus::Draft, $this->proposal->fresh()->status);

        // The allotment itself is not held up by it: its own check asks for the
        // Pre-DPC's details only.
        app(PreDpcProposalService::class)->assertComplete($this->proposal->fresh());

        // Allotted, the same Pre-DPC is sent with the Department Admin's eSign.
        app(ProposalAllotmentService::class)->allot($this->proposal->fresh(), $this->ao, $this->ah, $this->da);
        $this->actingAs($this->da)->get(route('pre-dpc.send', $this->proposal))->assertOk()
            ->assertDontSee($message)->assertDontSee('id="pre-dpc-go-to-allotment"', false)->assertDontSee('data-esign disabled', false);
        $this->esign($this->da, 'pre-dpc-submit', 'Shri Ramesh Verma');
        $this->assertSame(PreDpcStatus::Submitted, $this->proposal->fresh()->status);
        $this->assertSame('verified', SignatureAttempt::query()->sole()->outcome);
    }

    /** Only the Department Admin sends; the AO, the AH and anyone else are refused the eSign. */
    public function test_only_the_department_admin_starts_the_send_esign(): void
    {
        $outsider = User::factory()->create(['must_change_password' => false]);
        foreach ([$this->ao, $this->ah, $outsider] as $user) {
            $this->actingAs($user)->get(route('esign.show', ['kind' => 'pre-dpc-submit', 'uuid' => $this->proposal->uuid]))->assertForbidden();
            $this->post(route('esign.start', ['kind' => 'pre-dpc-submit', 'uuid' => $this->proposal->uuid]), ['consent' => '1', 'declaration' => '1'])->assertForbidden();
        }
        // The AO and AH do not read it before it is sent (2026-12-15).
        foreach ([$this->ao, $this->ah] as $user) {
            $this->actingAs($user)->get(route('pre-dpc.show', $this->proposal))->assertForbidden();
            $this->get(route('pre-dpc.send', $this->proposal))->assertForbidden();
        }
        $this->assertSame(0, SignatureAttempt::query()->count());
        $this->assertSame(PreDpcStatus::Draft, $this->proposal->fresh()->status);
    }

    public function test_a_different_name_on_the_esign_stops_the_submission(): void
    {
        $this->esign($this->da, 'pre-dpc-submit', 'R. K. Verma');

        $this->assertSame(PreDpcStatus::Draft, $this->proposal->fresh()->status);
        $this->assertSame('R. K. Verma', SignatureAttempt::query()->sole()->asserted_name);
        $this->get(route('pre-dpc.show', $this->proposal))->assertSee('id="esign-issue"', false);
    }

    public function test_a_cancelled_or_replayed_esign_does_nothing(): void
    {
        $this->actingAs($this->da)->post(route('esign.start', ['kind' => 'pre-dpc-submit', 'uuid' => $this->proposal->uuid]), ['consent' => '1', 'declaration' => '1']);
        $reference = (string) session('esign.pending')['reference'];
        $this->post(route('esign.simulator.submit'), ['reference' => $reference, 'decision' => 'cancel'])->assertSessionHasErrors('workflow');
        $this->assertSame(PreDpcStatus::Draft, $this->proposal->fresh()->status);

        // The same eSign again: refused.
        $this->post(route('esign.simulator.submit'), ['reference' => $reference, 'decision' => 'sign', 'name' => 'Ramesh Verma'])->assertStatus(419);
        $this->assertSame(PreDpcStatus::Draft, $this->proposal->fresh()->status);
    }

    public function test_only_the_allotted_officer_reaches_the_esign_step(): void
    {
        $this->actingAs($this->ao)->get(route('esign.show', ['kind' => 'pre-dpc-submit', 'uuid' => $this->proposal->uuid]))->assertForbidden();
        $this->actingAs($this->da)->get(route('esign.show', ['kind' => 'pre-dpc-approve', 'uuid' => $this->proposal->uuid]))->assertForbidden();
        // The AH no longer acts on a Pre-DPC (2026-12-08).
        foreach (['pre-dpc-submit', 'pre-dpc-approve', 'pre-dpc-return'] as $kind) {
            $this->actingAs($this->ah)->get(route('esign.show', ['kind' => $kind, 'uuid' => $this->proposal->uuid]))->assertForbidden();
        }
        $this->get(route('esign.show', ['kind' => 'something-else', 'uuid' => $this->proposal->uuid]))->assertNotFound();
    }

    public function test_the_ao_accepts_through_the_same_esign_step_every_time(): void
    {
        $this->esign($this->da, 'pre-dpc-submit', 'Ramesh Verma');

        $this->actingAs($this->ao)->get(route('pre-dpc.show', $this->proposal))->assertSee(__('predpc.workflow.accept'));
        $this->esign($this->ao, 'pre-dpc-approve', 'S. Sharma');
        $this->assertSame(PreDpcStatus::Submitted, $this->proposal->fresh()->status, 'A mismatch does not approve.');

        $this->esign($this->ao, 'pre-dpc-approve', 'Sunita Sharma');
        $this->assertSame(PreDpcStatus::Approved, $this->proposal->fresh()->status);
        $this->assertSame(['verified', 'name_mismatch', 'verified'], SignatureAttempt::query()->orderBy('id')->pluck('outcome')->all());
    }

    /**
     * The AO signs a send-back too (2026-11-04; the AO's since 2026-12-08): the remarks go to the
     * eSign step and are signed with the return; a mismatched name leaves it submitted.
     */
    public function test_the_ao_sends_back_through_the_esign_step(): void
    {
        $this->esign($this->da, 'pre-dpc-submit', 'Ramesh Verma');
        $url = route('esign.show', ['kind' => 'pre-dpc-return', 'uuid' => $this->proposal->uuid]);

        // On the AO's Accept Pre-DPC tab (2026-12-16).
        $this->actingAs($this->ao)->get(route('pre-dpc.accept', $this->proposal))->assertOk()
            ->assertSee('id="pre-dpc-return"', false)->assertSee($url, false);
        $this->get($url.'?return_remarks=Correct+the+GO')->assertOk()
            ->assertSee(__('esign.page.title_pre-dpc-return'))->assertSee('Correct the GO');
        $this->actingAs($this->da)->get($url)->assertForbidden();

        // Remarks are required, as before.
        $this->travel(2)->minutes();
        $this->actingAs($this->ao)->post(route('esign.start', ['kind' => 'pre-dpc-return', 'uuid' => $this->proposal->uuid]), ['consent' => '1'])
            ->assertSessionHasErrors('return_remarks');

        $sign = function (string $name): void {
            $this->travel(2)->minutes();
            $this->actingAs($this->ao)->post(route('esign.start', ['kind' => 'pre-dpc-return', 'uuid' => $this->proposal->uuid]), ['consent' => '1', 'return_remarks' => 'Correct the GO number.'])
                ->assertRedirect();
            $reference = (string) session('esign.pending')['reference'];
            $this->post(route('esign.simulator.submit'), ['reference' => $reference, 'decision' => 'sign', 'name' => $name])
                ->assertRedirect(route('pre-dpc.show', $this->proposal));
        };

        $sign('S. Sharma');
        $this->assertSame(PreDpcStatus::Submitted, $this->proposal->fresh()->status);

        $sign('Sunita Sharma');
        $fresh = $this->proposal->fresh();
        $this->assertSame(PreDpcStatus::Returned, $fresh->status);
        $this->assertSame('Correct the GO number.', $fresh->return_remarks);
        $transition = DB::table('workflow_transitions')->where('event', 'return')->sole();
        $this->assertNotNull($transition->signature_id, 'The send-back carries the AO\'s signature.');
        $this->assertSame(['verified', 'name_mismatch', 'verified'], SignatureAttempt::query()->orderBy('id')->pluck('outcome')->all());
    }
}
