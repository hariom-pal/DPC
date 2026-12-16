<?php

declare(strict_types=1);

namespace Tests\Feature\PreDpc;

use App\Domain\Allotment\Services\ProposalAllotmentService;
use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\Master\Models\Designation;
use App\Domain\PreDpc\Enums\PreDpcStatus;
use App\Domain\PreDpc\Models\PreDpcProposal;
use App\Domain\PreDpc\Services\PreDpcProposalService;
use App\Domain\Signature\Models\SignatureAttempt;
use App\Enums\MasterStatus;
use App\Enums\Role;
use App\Integrations\Contracts\SignatureProvider;
use Database\Seeders\DesignationSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PrescribesQualifications;
use Tests\Support\FakeSignatureProvider;
use Tests\TestCase;

/**
 * An eSign whose name does not match (2026-10-28): nothing moves on, the attempt
 * is recorded, the Pre-DPC and the Department Admin's list carry a notice, and the
 * Department Admin corrects the officer's details (or chooses another) so the
 * officer can sign again — for the AO's submission and the AH's approval alike.
 * The eSign provider is a fake.
 */
class EsignIssueTest extends TestCase
{
    use PrescribesQualifications;
    use RefreshDatabase;

    private Department $department;

    private User $admin;

    private User $ao;

    private User $ah;

    private FakeSignatureProvider $esign;

    protected function setUp(): void
    {
        parent::setUp();
        // Not about the Vacancy Management record that goes with a submission (CombinedPreDpcVacancyTest).
        config(['dpc.pre_dpc_submission.with_vacancy' => false]);
        $this->seed([RolesAndPermissionsSeeder::class, DesignationSeeder::class]);

        $this->department = Department::query()->create(['code' => 'SE', 'name' => 'School Education', 'status' => 'active']);
        $this->admin = User::factory()->assignedTo($this->department, Role::DepartmentAdmin)->create();
        $this->ao = User::factory()->unverifiedIdentity()->assignedTo($this->department, Role::AuthorizedOfficer)->create(['name' => 'Ramesh Verma']);
        $this->ah = User::factory()->unverifiedIdentity()->assignedTo($this->department, Role::AdministrativeHead)->create(['name' => 'Sunita Sharma']);

        $this->esign = new FakeSignatureProvider;
        $this->app->instance(SignatureProvider::class, $this->esign);
    }

    private function draft(): PreDpcProposal
    {
        $target = DepartmentPost::query()->create(['department_id' => $this->department->id, 'name' => 'Deputy Director', 'class_level' => 'I', 'status' => MasterStatus::Active->value]);
        $feeder = DepartmentPost::query()->create(['department_id' => $this->department->id, 'name' => 'Assistant Director', 'class_level' => 'I', 'status' => MasterStatus::Active->value]);

        $proposal = app(PreDpcProposalService::class)->createDraft($this->department, $this->admin, [
            'dpc_year' => 2026, 'promotion_to_post_id' => $target->id, 'direct_recruitment_pct' => 0, 'promotion_recruitment_pct' => 100,
            'promotion_sources' => [['promotion_from_post_id' => $feeder->id, 'promotion_percentage' => 100, 'min_experience_years' => 5, 'cr_years' => 5, 'qualifying_total' => 25, 'qualification_ids' => $this->qualificationIds()]],
            'government_order_number' => 'GO/2026/SE/1', 'effective_from' => '2026-01-01',
        ]);
        app(ProposalAllotmentService::class)->allot($proposal, $this->ao, $this->ah, $this->admin);

        return $proposal->refresh();
    }

    /** The Department Admin sends the Pre-DPC to the AO (2026-12-08). */
    private function sent(): PreDpcProposal
    {
        $proposal = $this->draft();
        $this->actingAs($this->admin)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(PreDpcStatus::Submitted, $proposal->fresh()->status);

        return $proposal->fresh();
    }

    /**
     * Since 2026-12-08 the AO signs the Pre-DPC's acceptance; a name that does not
     * match stops it, with the same notice, and the Department Admin corrects it.
     */
    public function test_an_ao_mismatch_stops_the_acceptance_shows_a_notice_and_the_department_admin_corrects_it(): void
    {
        $proposal = $this->sent();
        $this->esign->mode = FakeSignatureProvider::OTHER_NAME;
        $this->esign->assertedName = 'Ramesh Kumar Verma';

        $this->agreePreDpc($proposal, $this->ao);
        $this->actingAs($this->ao)->post(route('pre-dpc.approve', $proposal), ['declaration' => '1'])->assertSessionHasErrors('workflow');
        $this->assertSame(PreDpcStatus::Submitted, $proposal->fresh()->status, 'Not accepted.');

        $attempt = SignatureAttempt::query()->where('action', 'approve')->sole();
        $this->assertSame(['approve', 'name_mismatch', 'Ramesh Kumar Verma', 'Ramesh Verma'], [$attempt->action, $attempt->outcome, $attempt->asserted_name, $attempt->portal_name]);

        // The notice, on the Pre-DPC and in the Department Admin's list.
        $this->get(route('pre-dpc.show', $proposal))->assertSee('id="esign-issue"', false)->assertSee('Ramesh Kumar Verma');
        $this->actingAs($this->admin)->get(route('department.allotments.index', ['view' => 'pre-dpc']))->assertSee('data-esign-issue', false);
        $this->get(route('department.allotments.pre-dpc.edit', $proposal))->assertSee('id="esign-issue"', false)->assertSee('id="details-ao"', false)
            ->assertDontSee('name="date_of_birth"', false);

        // The Department Admin corrects the AO's name, with a reason.
        $this->put(route('department.officers.details', $this->ao), ['name' => 'Ramesh Kumar Verma', 'reason' => ''])->assertSessionHasErrors('reason');
        // The date of birth is shown, never edited (2026-11-04): one posted is ignored.
        $dob = $this->ao->fresh()->date_of_birth?->toDateString();
        $this->put(route('department.officers.details', $this->ao), ['name' => 'Ramesh Kumar Verma', 'gender' => 'M', 'date_of_birth' => '1970-01-01', 'designation_id' => (string) Designation::query()->firstOrCreate(['name' => 'Deputy Secretary'], ['status' => 'active'])->id, 'reason' => 'As on the eSign certificate'])->assertSessionHasNoErrors();
        $this->assertSame('Ramesh Kumar Verma', $this->ao->fresh()->name);
        $this->assertSame($dob, $this->ao->fresh()->date_of_birth?->toDateString());
        $this->assertDatabaseMissing('identity_corrections', ['user_id' => $this->ao->id, 'field' => 'date_of_birth']);
        $this->assertDatabaseHas('identity_corrections', ['user_id' => $this->ao->id, 'stage' => 'esign_correction', 'field' => 'name', 'corrected_by' => $this->admin->id]);

        // The AO signs again: it is accepted, and the notice is gone.
        $this->agreePreDpc($proposal, $this->ao->fresh());
        $this->actingAs($this->ao->fresh())->post(route('pre-dpc.approve', $proposal))->assertSessionHasNoErrors();
        $this->assertSame(PreDpcStatus::Approved, $proposal->fresh()->status);
        $this->get(route('pre-dpc.show', $proposal))->assertDontSee('id="esign-issue"', false);
        $this->assertSame(['name_mismatch', 'verified'], SignatureAttempt::query()->where('action', 'approve')->orderBy('id')->pluck('outcome')->all());
    }

    public function test_an_ao_mismatch_may_instead_be_met_by_allotting_another_ao(): void
    {
        $proposal = $this->sent();

        $this->esign->mode = FakeSignatureProvider::OTHER_NAME;
        $this->esign->assertedName = 'R. Verma';
        $this->agreePreDpc($proposal, $this->ao);
        $this->actingAs($this->ao)->post(route('pre-dpc.approve', $proposal))->assertSessionHasErrors('workflow');
        $this->assertSame(PreDpcStatus::Submitted, $proposal->fresh()->status);
        $this->actingAs($this->admin)->get(route('department.allotments.index', ['view' => 'pre-dpc']))->assertSee('data-esign-issue', false);

        // Another AO is chosen instead; the new AO accepts.
        $other = User::factory()->assignedTo($this->department, Role::AuthorizedOfficer)->create();
        $this->esign->mode = FakeSignatureProvider::OK;
        app(ProposalAllotmentService::class)->allot($proposal->fresh(), $other, $this->ah, $this->admin, 'eSign name did not match');
        $this->agreePreDpc($proposal, $other->fresh());
        $this->actingAs($other->fresh())->post(route('pre-dpc.approve', $proposal))->assertSessionHasNoErrors();
        $this->assertSame(PreDpcStatus::Approved, $proposal->fresh()->status);
    }

    public function test_only_the_current_officers_of_a_running_proposal_can_be_corrected_and_only_by_their_department(): void
    {
        $proposal = $this->draft();
        $stranger = User::factory()->create();
        $this->actingAs($this->admin)->put(route('department.officers.details', $stranger), ['name' => 'X', 'reason' => 'x'])->assertForbidden();

        $elsewhere = Department::query()->create(['code' => 'OTH', 'name' => 'Other', 'status' => 'registered']);
        $foreignAdmin = User::factory()->assignedTo($elsewhere, Role::DepartmentAdmin)->create();
        $this->actingAs($foreignAdmin)->put(route('department.officers.details', $this->ao), ['name' => 'X', 'reason' => 'x'])->assertForbidden();

        // A DigiLocker-verified identity stays locked.
        $this->ao->forceFill(['identity_verified_at' => now()])->save();
        $this->actingAs($this->admin)->put(route('department.officers.details', $this->ao), ['name' => 'X', 'reason' => 'x'])->assertSessionHasErrors('officer_details');
        $this->assertSame('Ramesh Verma', $this->ao->fresh()->name);
        $this->assertSame(PreDpcStatus::Draft, $proposal->fresh()->status);
    }
}
