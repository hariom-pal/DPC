<?php

declare(strict_types=1);

namespace Tests\Feature\Assignments;

use App\Domain\Allotment\Services\ProposalAllotmentService;
use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\PreDpc\Models\PreDpcProposal;
use App\Domain\PreDpc\Services\PreDpcProposalService;
use App\Enums\MasterStatus;
use App\Enums\Role;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * One officer in several departments' DPCs, in different roles (business
 * decision, 2026-12-08): an officer belongs to no department, and is the AO or AH
 * of whatever DPCs a Department Admin allots them — AO in one department and AH in
 * another at once, with no posting in either. Each department's work is reached
 * through its allotment, in the role it gives, and goes with it.
 */
class MultiDepartmentAccessTest extends TestCase
{
    use RefreshDatabase;

    private Department $alpha;

    private Department $beta;

    private User $officer;

    private PreDpcProposal $alphaProposal;

    private PreDpcProposal $betaProposal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->alpha = Department::query()->create(['code' => 'ALPHA', 'name' => 'Alpha Department', 'status' => 'registered']);
        $this->beta = Department::query()->create(['code' => 'BETA', 'name' => 'Beta Department', 'status' => 'registered']);

        // An officer of no department: AO of Alpha's Pre-DPC and AH of Beta's.
        $this->officer = User::factory()->create(['must_change_password' => false]);

        $this->alphaProposal = $this->proposal($this->alpha, $this->officer, User::factory()->create());
        $this->betaProposal = $this->proposal($this->beta, User::factory()->create(), $this->officer);
    }

    private function proposal(Department $department, User $ao, User $ah): PreDpcProposal
    {
        $post = DepartmentPost::query()->create(['department_id' => $department->id, 'name' => 'Post of '.$department->code, 'class_level' => 'I', 'status' => MasterStatus::Active->value]);
        $admin = User::factory()->assignedTo($department, Role::DepartmentAdmin)->create();
        $proposal = app(PreDpcProposalService::class)->createDraft($department, $admin, ['dpc_year' => 2026, 'promotion_to_post_id' => $post->id]);
        app(ProposalAllotmentService::class)->allot($proposal, $ao->fresh(), $ah->fresh(), null);
        // Until it is sent the allotment opens nothing (2026-12-15); these were sent,
        // and are back with their Department Admin.
        $this->assertSame([], app(ProposalAllotmentService::class)->departmentIdsOf($ao->fresh()));
        $proposal->forceFill(['status' => 'returned', 'submitted_at' => now()])->save();

        return $proposal;
    }

    public function test_one_account_is_ao_in_one_department_and_ah_in_another_with_no_posting(): void
    {
        $officer = $this->officer->fresh();

        $this->assertEqualsCanonicalizing([Role::AdministrativeHead->value, Role::AuthorizedOfficer->value], $officer->grantedRoleNames());
        $this->assertSame(0, $officer->assignments()->count(), 'Posted nowhere.');
        $this->assertNull($officer->department_id);
        $this->assertEqualsCanonicalizing([$this->alpha->id, $this->beta->id], app(ProposalAllotmentService::class)->departmentIdsOf($officer));
        $this->assertSame([$this->alpha->id], app(ProposalAllotmentService::class)->departmentIdsOf($officer, [Role::AuthorizedOfficer]));
    }

    public function test_each_dpc_is_reached_in_the_role_it_was_allotted_in(): void
    {
        // Authority is per DPC (2026-10-27): the officer reaches both DPCs they are
        // allotted to, in the role each allotment gives, and nothing else.
        $this->actingAs($this->officer)->get(route('pre-dpc.show', $this->alphaProposal))->assertOk();
        // Beta's is a Pre-DPC where the officer is the AH: none of theirs (2026-12-16).
        $this->get(route('pre-dpc.show', $this->betaProposal))->assertForbidden();
        // Neither is edited by an officer: the Department Admin builds the Pre-DPC (2026-12-08).
        $this->get(route('pre-dpc.edit', $this->alphaProposal))->assertForbidden();
        $this->get(route('pre-dpc.edit', $this->betaProposal))->assertForbidden();

        // Sent by each department's Department Admin, it is decided only where the officer is the AO.
        foreach ([$this->alphaProposal, $this->betaProposal] as $proposal) {
            $admin = User::factory()->assignedTo($proposal->department_id, Role::DepartmentAdmin)->create();
            $proposal->forceFill(['status' => 'submitted', 'prepared_by' => $admin->id])->save();
        }
        $this->actingAs($this->officer)->get(route('pre-dpc.accept', $this->alphaProposal))->assertOk()->assertSee('id="pre-dpc-return"', false);
        $this->get(route('pre-dpc.show', $this->betaProposal))->assertForbidden(); // AH in Beta: no Pre-DPC access
    }

    /**
     * A department's own screens (its vacancy records, its post mapping) open for
     * the departments the officer is allotted in, in the role they act as.
     */
    public function test_a_departments_screens_open_where_the_officer_is_allotted_in_the_acting_role(): void
    {
        $this->actingAs($this->officer)->post(route('acting-as'), ['role' => Role::AuthorizedOfficer->value]);
        $this->get(route('vacancy-management.index'))->assertOk()->assertSee($this->alpha->name)->assertDontSee($this->beta->name);
        $this->get(route('vacancy-management.index', ['department_id' => $this->beta->id]))->assertOk()->assertSee($this->alpha->name)->assertDontSee($this->beta->name);
        $this->get(route('post-mapping.index', ['department_id' => $this->beta->id]))->assertForbidden();
        $this->get(route('post-mapping.index'))->assertOk();

        $this->post(route('acting-as'), ['role' => Role::AdministrativeHead->value]);
        // Acting as AH: no Vacancy Management screens (2026-12-16).
        $this->get(route('vacancy-management.index'))->assertForbidden();
        $this->get(route('post-mapping.index', ['department_id' => $this->alpha->id]))->assertForbidden();

        // An officer allotted nowhere opens no department's screens.
        $this->actingAs(User::factory()->create(['must_change_password' => false]))->get(route('vacancy-management.index'))->assertForbidden();
    }

    /**
     * AO on one proposal, AH on another (2026-12-15): the dashboard offers Login as AO
     * and Login as AH, and switching keeps the session, through the same switch.
     */
    public function test_the_dashboard_switches_between_ao_and_ah_without_logging_out(): void
    {
        $this->actingAs($this->officer)->post(route('acting-as'), ['role' => Role::AuthorizedOfficer->value]);
        $page = $this->get(route('dashboard'))->assertOk()->assertSee('id="dashboard-role-switch"', false)
            ->assertSee(__('ui.login_as', ['role' => 'AO']))->assertSee(__('ui.login_as', ['role' => 'AH']))->getContent();
        $this->assertMatchesRegularExpression('/data-login-as="authorized_officer"\s+disabled/', $page);

        $this->post(route('acting-as'), ['role' => Role::AdministrativeHead->value])->assertRedirect();
        $this->assertAuthenticatedAs($this->officer);
        $page = $this->get(route('dashboard'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-login-as="administrative_head"\s+disabled/', $page);
        // Acting as AH: no Pre-DPC and no Vacancy Management screens (2026-12-16).
        $this->get(route('vacancy-management.index'))->assertForbidden();
        $this->get(route('pre-dpc.index'))->assertForbidden();

        // An officer with one role has nothing to switch.
        $this->actingAs(User::factory()->create(['must_change_password' => false]))->get(route('dashboard'))->assertOk()->assertDontSee('id="dashboard-role-switch"', false);
    }

    public function test_allotting_another_officer_takes_the_role_and_the_access_away(): void
    {
        app(ProposalAllotmentService::class)->allot(
            $this->betaProposal,
            app(ProposalAllotmentService::class)->current($this->betaProposal)->ao,
            User::factory()->create(),
            null,
            'Another AH appointed',
        );

        $this->assertSame([Role::AuthorizedOfficer->value], $this->officer->fresh()->grantedRoleNames());
        $this->actingAs($this->officer->fresh())->get(route('pre-dpc.show', $this->betaProposal))->assertForbidden();
        $this->get(route('pre-dpc.show', $this->alphaProposal))->assertOk();
        $this->assertSame([$this->alpha->id], app(ProposalAllotmentService::class)->departmentIdsOf($this->officer->fresh()));
    }
}
