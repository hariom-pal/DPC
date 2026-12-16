<?php

declare(strict_types=1);

namespace Tests\Feature\PreDpc;

use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\Dpc\Enums\DpcProposalStatus;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Dpc\Services\DpcProposalService;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\Master\Models\PayScale;
use App\Domain\Notification\Models\UserNewItem;
use App\Domain\PreDpc\Enums\PreDpcStatus;
use App\Domain\PreDpc\Models\PreDpcCorrectionRequest;
use App\Domain\PreDpc\Models\PreDpcProposal;
use App\Domain\Shared\Models\ActivityTimeline;
use App\Domain\Signature\Models\Signature;
use App\Enums\MasterStatus;
use App\Enums\Role;
use Database\Seeders\LookupMasterSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\Support\PptPromotionRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\OpensPreDpcs;
use Tests\Concerns\PrescribesQualifications;
use Tests\Concerns\RaisesDpcProposals;
use Tests\Concerns\SignsAsDepartmentAdmin;
use Tests\TestCase;

/**
 * The confirmed correction loop (2026-12-16): the AH returns the DPC to the AO; if
 * the Department Admin's data needs correcting, the AO sends the accepted Pre-DPC
 * back to the Department Admin; the Department Admin corrects it in a new version
 * and sends it; the AO agrees and accepts it again; the DPC moves onto it and is
 * calculated again. The AO controls the correction; the AH has no part in it.
 */
class PreDpcCorrectionLoopTest extends TestCase
{
    use OpensPreDpcs, RaisesDpcProposals {
        OpensPreDpcs::allot insteadof RaisesDpcProposals;
        OpensPreDpcs::departmentHasOfficer insteadof RaisesDpcProposals;
        OpensPreDpcs::firstOfficer insteadof RaisesDpcProposals;
        OpensPreDpcs::allotInDepartment insteadof RaisesDpcProposals;
    }
    use PrescribesQualifications;
    use RefreshDatabase;
    use SignsAsDepartmentAdmin;

    private Department $department;

    private User $da;

    private User $ao;

    private User $ah;

    private DepartmentPost $fromPost;

    private DepartmentPost $toPost;

    protected function setUp(): void
    {
        parent::setUp();
        // The Vacancy Management record that goes with a submission is CombinedPreDpcVacancyTest's.
        config(['dpc.pre_dpc_submission.with_vacancy' => false]);
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(LookupMasterSeeder::class);
        PptPromotionRules::record(['I-I' => 35, 'II-I' => 31, 'II-II' => 27, 'default' => 25], tribalBonus: 2, superSeatPoints: 9);

        $this->department = Department::query()->create(['code' => 'HE', 'name' => 'Higher Education Department', 'status' => 'registered']);
        $this->da = User::factory()->assignedTo($this->department, Role::DepartmentAdmin)->create();
        $this->ao = User::factory()->assignedTo($this->department, Role::AuthorizedOfficer)->create(['name' => 'Allotted AO']);
        $this->ah = User::factory()->assignedTo($this->department, Role::AdministrativeHead)->create(['name' => 'Allotted AH']);

        $scale = PayScale::query()->create(['code' => 'L12', 'label' => 'Level-12', 'minimum_pay' => 78800, 'status' => MasterStatus::Active->value]);
        $feederScale = PayScale::query()->create(['code' => 'L10', 'label' => 'Level-10', 'minimum_pay' => 56100, 'status' => MasterStatus::Active->value]);
        $this->fromPost = DepartmentPost::query()->create([
            'department_id' => $this->department->id, 'name' => 'Assistant Professor', 'class_level' => 'I',
            'pay_scale_id' => $feederScale->id, 'promotion_duration_years' => 5, 'retirement_age' => 62, 'status' => MasterStatus::Active->value,
        ]);
        $this->toPost = DepartmentPost::query()->create([
            'department_id' => $this->department->id, 'name' => 'Professor', 'class_level' => 'I',
            'pay_scale_id' => $scale->id, 'status' => MasterStatus::Active->value,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(int $qualifyingTotal = 25): array
    {
        return [
            'cr_channel_count' => '3',
            'declaration' => '1',
            'dpc_year' => 2026,
            'promotion_to_post_id' => $this->toPost->id,
            'direct_recruitment_pct' => 0,
            'promotion_recruitment_pct' => 100,
            'promotion_sources' => [[
                'promotion_from_post_id' => $this->fromPost->id, 'promotion_percentage' => 100,
                'min_experience_years' => 5, 'cr_years' => 5, 'qualifying_total' => $qualifyingTotal, 'qualification_ids' => $this->qualificationIds(),
            ]],
            'government_order_number' => 'GO/2026/HE/1',
            'effective_from' => '2026-01-01',
        ];
    }

    /** An accepted Pre-DPC and the DPC its AO raised from it. */
    private function acceptedWithDpc(): array
    {
        $this->storePreDpc($this->ao, $this->payload(), $this->ah)->assertSessionHasNoErrors();
        $preDpc = PreDpcProposal::query()->sole();
        $this->actingAs($this->da)->post(route('pre-dpc.submit', $preDpc), ['declaration' => '1'])->assertSessionHasNoErrors();
        $this->agreePreDpc($preDpc, $this->ao);
        $this->actingAs($this->ao)->post(route('pre-dpc.approve', $preDpc))->assertSessionHasNoErrors();

        $this->actingAs($this->ao)->post(route('dpc-proposals.store'), $this->dpcStorePayload($preDpc->fresh(), [
            'promotion_from_post_id' => $this->fromPost->id,
        ]))->assertSessionHasNoErrors();

        return [$preDpc->fresh(), DpcProposal::query()->sole()];
    }

    /**
     * Where the AH's Return leaves it: with the AO, Returned. Set directly — the
     * Return itself is StageWorkflowTest's, and a DPC complete enough to be sent to
     * the AH is the end-to-end tests'.
     */
    private function returnedByTheAh(DpcProposal $dpc): DpcProposal
    {
        $dpc->forceFill(['status' => DpcProposalStatus::Returned->value, 'returned_at' => now(), 'return_remarks' => 'Qualifying total is wrong.'])->save();

        return $dpc->fresh();
    }

    public function test_the_ao_sends_the_department_admins_data_back_and_the_dpc_runs_on_the_corrected_pre_dpc(): void
    {
        [$preDpc, $dpc] = $this->acceptedWithDpc();
        $dpc = $this->returnedByTheAh($dpc);
        $code = $dpc->dpc_code;
        $revision = $dpc->revision_number;
        $this->assertSame(25, (int) $dpc->qualifying_total);

        // The Department Admin cannot open a correction on their own.
        $this->actingAs($this->da)->post(route('pre-dpc.amend', $preDpc))->assertForbidden();
        $this->actingAs($this->da)->get(route('pre-dpc.show', $preDpc))->assertOk()->assertDontSee('id="pre-dpc-correction-request"', false);

        // The AO sends it back, with the reason.
        $this->actingAs($this->ao)->get(route('pre-dpc.show', $preDpc))->assertOk()->assertSee('id="pre-dpc-correction-request"', false);
        $this->actingAs($this->ao)->post(route('pre-dpc.correction.request', $preDpc), ['correction_reason' => ''])->assertSessionHasErrorsIn('correction', 'correction_reason');
        $this->requestPreDpcCorrection($preDpc, $this->ao, 'Qualifying total should be 27.');

        $request = PreDpcCorrectionRequest::query()->sole();
        $this->assertTrue($request->isOpen());
        $this->assertSame($this->ao->id, $request->requested_by);
        // NEW for the Department Admin, who sees the reason.
        $this->assertTrue(UserNewItem::query()->where('user_id', $this->da->id)->where('event', UserNewItem::PRE_DPC_CORRECTION)->unseen()->exists());
        $this->actingAs($this->da)->get(route('pre-dpc.show', $preDpc))->assertOk()
            ->assertSee('Qualifying total should be 27.')->assertSee('id="pre-dpc-correction-open"', false);

        // The DPC is held back from the AH meanwhile.
        $this->actingAs($this->ao)->get(route('dpc-proposals.show', $dpc))->assertOk()->assertSee('id="dpc-correction-blocker"', false)
            // eSign and Submit disabled, with the reason, and no way to the eSign.
            ->assertSee('id="dpc-submit-disabled"', false)->assertSee('id="dpc-submit-blocked-reason"', false)
            ->assertDontSee('id="dpc-submit"', false);
        $this->actingAs($this->ao)->get(route('dpc-proposals.verification', $dpc))->assertOk()
            ->assertSee('id="verification-dpc-submit-disabled"', false)->assertDontSee('id="verification-dpc-submit"', false);
        $this->actingAs($this->ao)->get(route('esign.show', ['kind' => 'dpc-submit', 'uuid' => $dpc->uuid]))
            ->assertRedirect()->assertSessionHasErrors('workflow');
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $dpc))->assertSessionHasErrors('workflow');
        $this->assertSame(DpcProposalStatus::Returned, $dpc->fresh()->status);

        // The Department Admin corrects it in a new version and sends it.
        $this->actingAs($this->da)->post(route('pre-dpc.amend', $preDpc))->assertRedirect();
        $amendment = PreDpcProposal::query()->where('parent_version_id', $preDpc->id)->sole();
        $this->assertSame($amendment->id, $request->fresh()->amendment_id);
        // Once per request; and the AO cannot withdraw it now.
        $this->actingAs($this->da)->post(route('pre-dpc.amend', $preDpc))->assertForbidden();
        $this->actingAs($this->ao)->post(route('pre-dpc.correction.withdraw', $preDpc))->assertSessionHasErrors('workflow');

        $this->actingAs($this->da)->put(route('pre-dpc.update', $amendment), $this->payload(27))->assertSessionHasNoErrors();
        $this->actingAs($this->da)->post(route('pre-dpc.submit', $amendment), ['declaration' => '1'])->assertSessionHasNoErrors();

        // The AO agrees to both sections and accepts it again.
        $this->actingAs($this->ao)->post(route('pre-dpc.approve', $amendment))->assertSessionHasErrors('workflow');
        $this->agreePreDpc($amendment, $this->ao);
        $this->actingAs($this->ao)->post(route('pre-dpc.approve', $amendment))->assertSessionHasNoErrors();

        $this->assertSame(PreDpcStatus::Approved, $amendment->fresh()->status);
        $this->assertTrue($amendment->fresh()->isActive());
        $this->assertFalse($preDpc->fresh()->isActive());
        $request->refresh();
        $this->assertFalse($request->isOpen());
        $this->assertSame(PreDpcCorrectionRequest::ACCEPTED, $request->outcome);

        // The same DPC — number, revision and status kept — now runs on the corrected order.
        $dpc->refresh();
        $this->assertSame($amendment->id, $dpc->pre_dpc_proposal_id);
        $this->assertSame(27, (int) $dpc->qualifying_total);
        $this->assertSame($code, $dpc->dpc_code);
        $this->assertSame($revision, $dpc->revision_number);
        $this->assertSame(DpcProposalStatus::Returned, $dpc->status);
        $this->assertSame(1, DpcProposal::query()->count(), 'No second DPC is raised for a correction.');
        $this->assertTrue(ActivityTimeline::query()->where('event', 'dpc_proposal.pre_dpc_corrected')->where('subject_id', $dpc->id)->exists());
        $this->assertNull(app(DpcProposalService::class)->correctionBlocker($dpc));
        $this->actingAs($this->ao)->get(route('dpc-proposals.show', $dpc))->assertOk()->assertDontSee('id="dpc-correction-blocker"', false)
            // Enabled again once the AO has accepted the corrected Pre-DPC.
            ->assertSee('id="dpc-submit"', false)->assertDontSee('id="dpc-submit-disabled"', false);
        $this->actingAs($this->ao)->get(route('dpc-proposals.verification', $dpc))->assertOk()
            ->assertSee('id="verification-dpc-submit"', false)->assertDontSee('id="verification-dpc-submit-disabled"', false);

        // The AH took no part, and still sees no Pre-DPC.
        $this->actingAs($this->ah)->get(route('pre-dpc.show', $amendment))->assertForbidden();
    }

    public function test_only_the_allotted_ao_sends_it_back_and_never_the_ah(): void
    {
        [$preDpc] = $this->acceptedWithDpc();

        $this->actingAs($this->ah)->post(route('pre-dpc.correction.request', $preDpc), ['correction_reason' => 'x'])->assertForbidden();
        $this->actingAs($this->da)->post(route('pre-dpc.correction.request', $preDpc), ['correction_reason' => 'x'])->assertSessionHasErrors('workflow');
        $this->assertSame(0, PreDpcCorrectionRequest::query()->count());
    }

    public function test_it_cannot_be_sent_back_while_the_dpc_is_with_the_ah(): void
    {
        [$preDpc, $dpc] = $this->acceptedWithDpc();
        $dpc->forceFill(['status' => DpcProposalStatus::Submitted->value])->save();

        $this->actingAs($this->ao)->get(route('pre-dpc.show', $preDpc))->assertOk()
            ->assertDontSee('id="pre-dpc-correction-request"', false)
            ->assertSee('id="pre-dpc-correction-refused"', false);
        $this->actingAs($this->ao)->post(route('pre-dpc.correction.request', $preDpc), ['correction_reason' => 'x'])->assertSessionHasErrors('workflow');
        $this->assertSame(0, PreDpcCorrectionRequest::query()->count());
    }

    public function test_the_ao_withdraws_a_request_not_yet_answered(): void
    {
        [$preDpc, $dpc] = $this->acceptedWithDpc();
        $this->requestPreDpcCorrection($preDpc, $this->ao);

        $this->actingAs($this->ao)->post(route('pre-dpc.correction.withdraw', $preDpc))->assertSessionHasNoErrors();

        $this->assertSame(PreDpcCorrectionRequest::WITHDRAWN, PreDpcCorrectionRequest::query()->sole()->outcome);
        $this->actingAs($this->da)->post(route('pre-dpc.amend', $preDpc))->assertForbidden();
        $this->assertNull(app(DpcProposalService::class)->correctionBlocker($dpc->fresh()));
    }

    public function test_a_corrected_order_that_drops_the_dpcs_feeder_is_refused_before_the_ao_signs(): void
    {
        [$preDpc, $dpc] = $this->acceptedWithDpc();
        $this->returnedByTheAh($dpc);
        $this->requestPreDpcCorrection($preDpc, $this->ao);
        $this->actingAs($this->da)->post(route('pre-dpc.amend', $preDpc))->assertRedirect();
        $amendment = PreDpcProposal::query()->where('parent_version_id', $preDpc->id)->sole();

        // Another feeder in place of the DPC's.
        $other = DepartmentPost::query()->create([
            'department_id' => $this->department->id, 'name' => 'Lecturer', 'class_level' => 'I',
            'pay_scale_id' => $this->fromPost->pay_scale_id, 'promotion_duration_years' => 5, 'retirement_age' => 62, 'status' => MasterStatus::Active->value,
        ]);
        $payload = $this->payload();
        $payload['promotion_sources'][0]['promotion_from_post_id'] = $other->id;
        $this->actingAs($this->da)->put(route('pre-dpc.update', $amendment), $payload)->assertSessionHasNoErrors();
        $this->actingAs($this->da)->post(route('pre-dpc.submit', $amendment), ['declaration' => '1'])->assertSessionHasNoErrors();
        $this->agreePreDpc($amendment, $this->ao);

        $this->actingAs($this->ao)->post(route('pre-dpc.approve', $amendment))->assertSessionHasErrors('workflow');

        $this->assertSame(PreDpcStatus::Submitted, $amendment->fresh()->status);
        $this->assertSame($preDpc->id, $dpc->fresh()->pre_dpc_proposal_id);
        $this->assertTrue(PreDpcCorrectionRequest::query()->sole()->isOpen());
    }

    /**
     * A DPC the AO took back after the AH approved it (Recall) and then had its
     * Pre-DPC corrected: the AH's approval, its eSign and every signed document stay
     * exactly as recorded, the approval does not carry over to the corrected data,
     * and the DPC goes to the AH again.
     */
    public function test_a_correction_keeps_past_approvals_and_signatures_and_needs_a_fresh_submission(): void
    {
        [$preDpc, $dpc] = $this->acceptedWithDpc();

        // As a Recall after the AH's approval leaves it.
        $approvedAt = now()->subDay()->startOfSecond();
        $ahSignature = Signature::query()->create([
            'user_id' => $this->ah->id, 'signable_type' => $dpc->getMorphClass(), 'signable_id' => $dpc->id,
            'provider' => 'fake', 'status' => 'signed', 'signer_name' => $this->ah->name, 'signed_at' => $approvedAt,
            'meta' => ['action' => 'approve'],
        ]);
        $dpc->forceFill([
            'status' => DpcProposalStatus::Returned->value, 'returned_at' => now(), 'return_remarks' => 'Recalled by the AO.',
            'approved_by' => $this->ah->id, 'approved_at' => $approvedAt, 'signature_id' => $ahSignature->id,
        ])->save();
        $dpc->refresh();
        $before = Signature::query()->where('signable_type', $dpc->getMorphClass())->where('signable_id', $dpc->id)
            ->orderBy('id')->get()->map(fn (Signature $sig): array => array_intersect_key($sig->getRawOriginal(), array_flip(['id', 'user_id', 'status', 'signed_at', 'signed_path', 'meta', 'updated_at'])))->all();
        $preDpcSignature = $preDpc->signature_id;
        $revisions = $dpc->revisions()->count();
        $revision = $dpc->revision_number;

        $this->requestPreDpcCorrection($preDpc, $this->ao);
        $this->actingAs($this->da)->post(route('pre-dpc.amend', $preDpc))->assertRedirect();
        $amendment = PreDpcProposal::query()->where('parent_version_id', $preDpc->id)->sole();
        $this->actingAs($this->da)->put(route('pre-dpc.update', $amendment), $this->payload(27))->assertSessionHasNoErrors();
        $this->actingAs($this->da)->post(route('pre-dpc.submit', $amendment), ['declaration' => '1'])->assertSessionHasNoErrors();
        $this->agreePreDpc($amendment, $this->ao);
        $this->actingAs($this->ao)->post(route('pre-dpc.approve', $amendment))->assertSessionHasNoErrors();

        $dpc->refresh();
        $this->assertSame($amendment->id, $dpc->pre_dpc_proposal_id);
        $this->assertSame(27, (int) $dpc->qualifying_total);

        // Nothing recorded is rewritten: the AH's approval and eSign, the DPC's
        // signatures, the old order's signature, the revision history.
        $this->assertSame($this->ah->id, $dpc->approved_by);
        $this->assertTrue($approvedAt->equalTo($dpc->approved_at));
        $this->assertSame($ahSignature->id, $dpc->signature_id);
        $this->assertSame($before, Signature::query()->where('signable_type', $dpc->getMorphClass())->where('signable_id', $dpc->id)
            ->orderBy('id')->get()->map(fn (Signature $sig): array => array_intersect_key($sig->getRawOriginal(), array_flip(['id', 'user_id', 'status', 'signed_at', 'signed_path', 'meta', 'updated_at'])))->all());
        $this->assertSame($preDpcSignature, $preDpc->fresh()->signature_id);
        $this->assertSame(PreDpcStatus::Approved, $preDpc->fresh()->status, 'The replaced order keeps its approval, inactive.');
        $this->assertSame($revision, $dpc->revision_number);
        $this->assertSame($revisions, $dpc->revisions()->count());
        $this->assertTrue(ActivityTimeline::query()->where('event', 'dpc_proposal.pre_dpc_corrected')->where('subject_id', $dpc->id)
            ->get()->contains(fn (ActivityTimeline $row): bool => (int) ($row->properties['previous_pre_dpc_id'] ?? 0) === $preDpc->id));

        // The old approval does not reach the corrected data: still with the AO,
        // and the AH cannot act until the AO submits it again.
        $this->assertSame(DpcProposalStatus::Returned, $dpc->status);
        $this->assertFalse($this->ah->fresh()->can('approve', $dpc));
        $this->assertFalse($this->ah->fresh()->can('return', $dpc));
        $this->actingAs($this->ah)->post(route('dpc-proposals.approve', $dpc))->assertForbidden();
        $this->actingAs($this->ao)->get(route('dpc-proposals.show', $dpc))->assertOk()->assertSee('id="dpc-submit"', false);
    }
}
