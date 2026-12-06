<?php

declare(strict_types=1);

namespace Tests\Feature\Assignments;

use App\Domain\Allotment\Models\ProposalAllotment;
use App\Domain\Allotment\Services\ProposalAllotmentService;
use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\Master\Models\Designation;
use App\Domain\PreDpc\Services\PreDpcProposalService;
use App\Domain\UserManagement\Models\UserDepartmentAssignment;
use App\Domain\UserManagement\Services\DepartmentAssignmentService;
use App\Domain\UserManagement\Services\OfficerPool;
use App\Enums\MasterStatus;
use App\Enums\Role;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\SignsAsDepartmentAdmin;
use Tests\TestCase;

/**
 * An additional charge opens a department's DPC work to an officer, never the
 * officer's account to that department (safety audit of 2026-12-06). Sign-in is by
 * mobile OTP, so the login mobile — like the post and the personal details — is
 * changed only by the Department Admin of the officer's home (primary) posting.
 */
class AdditionalChargeSecurityTest extends TestCase
{
    use RefreshDatabase;
    use SignsAsDepartmentAdmin;

    private Department $alpha;

    private Department $beta;

    private User $officer;

    private User $alphaAdmin;

    private User $betaAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->alpha = Department::query()->create(['code' => 'ALPHA', 'name' => 'Alpha Department', 'status' => 'registered']);
        $this->beta = Department::query()->create(['code' => 'BETA', 'name' => 'Beta Department', 'status' => 'registered']);

        // AO of Alpha (home), AH of Beta by additional charge.
        $this->officer = User::factory()->assignedTo($this->alpha, Role::AuthorizedOfficer)->create(['mobile' => '9000000001', 'must_change_password' => false]);
        app(DepartmentAssignmentService::class)->addAdditionalCharge($this->officer, $this->beta, Role::AdministrativeHead, Carbon::today(), null, null);

        $this->alphaAdmin = User::factory()->assignedTo($this->alpha, Role::DepartmentAdmin)->create(['must_change_password' => false]);
        $this->betaAdmin = User::factory()->assignedTo($this->beta, Role::DepartmentAdmin)->create(['must_change_password' => false]);
    }

    private function designation(): Designation
    {
        return Designation::query()->create(['name' => 'Joint Director', 'status' => MasterStatus::Active->value]);
    }

    public function test_the_receiving_department_cannot_change_the_login_mobile(): void
    {
        $this->actingAs($this->betaAdmin);

        $this->postJson(route('department.officers.mobile.otp', $this->officer), ['mobile' => '9000000099'])->assertForbidden();
        $this->putJson(route('department.officers.mobile', $this->officer), ['mobile' => '9000000099', 'mobile_code' => '123456'])->assertForbidden();

        $this->assertSame('9000000001', $this->officer->fresh()->mobile);
    }

    public function test_the_receiving_department_cannot_change_the_post(): void
    {
        $before = $this->officer->designation_id;

        $this->actingAs($this->betaAdmin)
            ->putJson(route('department.officers.designation', $this->officer), ['designation_id' => (string) $this->designation()->id])
            ->assertForbidden();

        $this->assertSame($before, $this->officer->fresh()->designation_id);
    }

    public function test_the_receiving_department_cannot_change_the_personal_details_even_with_its_dpc_allotted(): void
    {
        // The officer is the AH of a Beta Pre-DPC in progress: the case the details
        // screen opens for a department's own officers.
        $betaAo = User::factory()->assignedTo($this->beta, Role::AuthorizedOfficer)->create();
        $post = DepartmentPost::query()->create(['department_id' => $this->beta->id, 'name' => 'Post of BETA', 'class_level' => 'I', 'status' => MasterStatus::Active->value]);
        $proposal = app(PreDpcProposalService::class)->createDraft($this->beta, $betaAo, ['dpc_year' => 2026, 'promotion_to_post_id' => $post->id]);
        app(ProposalAllotmentService::class)->allot($proposal, $betaAo->fresh(), $this->officer->fresh(), null);

        $name = $this->officer->name;
        $this->actingAs($this->betaAdmin)
            ->put(route('department.officers.details', $this->officer), ['name' => 'Someone Else', 'reason' => 'As on the eSign certificate'])
            ->assertForbidden();

        $this->assertSame($name, $this->officer->fresh()->name);
    }

    public function test_the_home_department_still_changes_its_officers_mobile_and_post(): void
    {
        $this->actingAs($this->alphaAdmin);

        $this->postJson(route('department.officers.mobile.otp', $this->officer), ['mobile' => '9000000002'])->assertOk();
        $this->putJson(route('department.officers.mobile', $this->officer), ['mobile' => '9000000002', 'mobile_code' => '123456'])->assertOk();
        $this->assertSame('9000000002', $this->officer->fresh()->mobile);

        $designation = $this->designation();
        $this->putJson(route('department.officers.designation', $this->officer), ['designation_id' => (string) $designation->id])->assertOk();
        $this->assertSame($designation->id, $this->officer->fresh()->designation_id);
    }

    public function test_a_released_officer_can_still_be_picked_up_and_corrected_by_any_department(): void
    {
        // The existing pickup (MoM of 2026-10-29): a released officer, posted
        // nowhere, is chosen — and corrected — by the department that picks them up.
        $released = User::factory()->create(['mobile' => '9000000010', 'released_at' => now(), 'must_change_password' => false]);
        $released->assignRole(Role::AuthorizedOfficer->value);

        $this->actingAs($this->betaAdmin)
            ->postJson(route('department.officers.mobile.otp', $released), ['mobile' => '9000000011'])
            ->assertOk();
    }

    /** The officer as AH of a Beta Pre-DPC in progress. */
    private function allotBetaWork(): ProposalAllotment
    {
        $betaAo = User::factory()->assignedTo($this->beta, Role::AuthorizedOfficer)->create();
        $post = DepartmentPost::query()->create(['department_id' => $this->beta->id, 'name' => 'Post of BETA', 'class_level' => 'I', 'status' => MasterStatus::Active->value]);
        $proposal = app(PreDpcProposalService::class)->createDraft($this->beta, $betaAo, ['dpc_year' => 2026, 'promotion_to_post_id' => $post->id]);
        app(ProposalAllotmentService::class)->allot($proposal, $betaAo->fresh(), $this->officer->fresh(), null);

        return ProposalAllotment::query()->current()->where('ah_user_id', $this->officer->id)->sole();
    }

    private function betaCharge(): UserDepartmentAssignment
    {
        return UserDepartmentAssignment::query()->where('user_id', $this->officer->id)->where('department_id', $this->beta->id)->sole();
    }

    public function test_there_is_no_end_shortcut_around_the_release_safeguards(): void
    {
        // The End button ended a charge with no eSign and no open-work check,
        // leaving a DPC in progress on hold (safety audit of 2026-12-06).
        $allotment = $this->allotBetaWork();
        $charge = $this->betaCharge();

        $this->actingAs($this->betaAdmin)->post('/department/additional-charges/'.$charge->id.'/end', ['reason' => 'Regular AH joined']);

        $this->assertTrue($charge->fresh()->isActive(), 'The charge is still held.');
        $this->assertNull($allotment->fresh()->held_at, 'The DPC in progress is not put on hold.');
        $this->assertFalse(Route::has('department.additional-charges.end'));
        $this->get(route('department.assignment-requests.index'))->assertOk()
            ->assertDontSee('/additional-charges/'.$charge->id.'/end', false);
    }

    public function test_release_still_refuses_a_charge_holder_with_open_work(): void
    {
        $allotment = $this->allotBetaWork();

        $this->actingAs($this->betaAdmin)->signedRelease($this->officer)->assertSessionHasErrors('release');

        $this->assertTrue($this->betaCharge()->fresh()->isActive());
        $this->assertNull($allotment->fresh()->held_at);
    }

    public function test_release_ends_only_the_charge_and_keeps_the_home_posting(): void
    {
        $this->actingAs($this->betaAdmin)->signedRelease($this->officer)->assertSessionHasNoErrors();

        $this->assertFalse($this->betaCharge()->fresh()->isActive(), 'The charge is ended, eSigned.');
        $officer = $this->officer->fresh();
        $this->assertTrue($officer->activeAssignments()->where('department_id', $this->alpha->id)->exists(), 'The home posting is untouched.');
        $this->assertNull($officer->released_at, 'Still posted in Alpha, so not released.');
    }

    public function test_a_charge_left_without_a_home_posting_does_not_hand_the_account_to_that_department(): void
    {
        // Released from Alpha while still holding the Beta charge: not "released"
        // (a posting is left), and the charge is now the only posting. It still
        // opens the DPC work only, never the account (independent review, 2026-12-06).
        app(OfficerPool::class)->release($this->officer, $this->alpha, $this->alphaAdmin, 'transfer', signed: false);
        $officer = $this->officer->fresh();
        $this->assertNull($officer->released_at);
        $this->assertFalse($officer->activeAssignments()->where('department_id', $this->alpha->id)->exists());

        $this->actingAs($this->betaAdmin);
        $this->postJson(route('department.officers.mobile.otp', $officer), ['mobile' => '9000000099'])->assertForbidden();
        $this->putJson(route('department.officers.mobile', $officer), ['mobile' => '9000000099', 'mobile_code' => '123456'])->assertForbidden();
        $this->putJson(route('department.officers.designation', $officer), ['designation_id' => (string) $this->designation()->id])->assertForbidden();
        $this->assertSame('9000000001', $officer->fresh()->mobile);
    }
}
