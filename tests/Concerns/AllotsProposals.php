<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Domain\Allotment\Models\ProposalAllotment;
use App\Domain\Allotment\Services\ProposalAllotmentService;
use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\PreDpc\Models\PreDpcProposal;
use App\Domain\UserManagement\Models\UserDepartmentAssignment;
use App\Enums\Role;

/**
 * Allot a fixture proposal to its AO and AH (2026-10-26), as the Department Admin
 * would. A proposal nobody is allotted is refused to every officer (A4), so a
 * fixture that raises one and then acts on it as an AO or AH allots it first.
 *
 * The officers default to the department's first active AO and AH; an AH is
 * created only when the department has none, because the allotment names both.
 */
trait AllotsProposals
{
    protected function allot(PreDpcProposal|DpcProposal $proposal, ?User $ao = null, ?User $ah = null): ProposalAllotment
    {
        $service = app(ProposalAllotmentService::class);
        $ao ??= $this->firstOfficer($proposal->department_id, Role::AuthorizedOfficer);
        $ah ??= $this->firstOfficer($proposal->department_id, Role::AdministrativeHead);
        $current = $service->current($proposal);

        if ($current !== null && $current->ao_user_id === $ao->id && $current->ah_user_id === $ah->id) {
            return $current;
        }

        return $service->allot($proposal, $ao, $ah, null, $current === null ? null : 'Fixture reassignment');
    }

    /**
     * Make the officer the current AO (or AH) of a bare Pre-DPC of the department,
     * sent to them. Since 2026-12-08 an officer is posted to no department, and an
     * allotment is what opens a department's screens to an AO or AH — since
     * 2026-12-15 only that of a Pre-DPC the Department Admin has sent.
     */
    protected function allotInDepartment(User $officer, int|Department $department, Role $role = Role::AuthorizedOfficer): ProposalAllotment
    {
        $departmentId = is_int($department) ? $department : $department->id;
        $preDpc = PreDpcProposal::query()->create([
            'department_id' => $departmentId, 'dpc_year' => 2026, 'status' => 'submitted', 'version' => 1,
            'direct_recruitment_pct' => 0, 'promotion_recruitment_pct' => 100,
        ]);
        $preDpc->forceFill(['submitted_at' => now()])->save();
        $other = User::factory()->create();

        return $role === Role::AdministrativeHead
            ? app(ProposalAllotmentService::class)->allot($preDpc, $other, $officer, null)
            : app(ProposalAllotmentService::class)->allot($preDpc, $officer, $other, null);
    }

    protected function departmentHasOfficer(int $departmentId, Role $role): bool
    {
        return UserDepartmentAssignment::query()->active()
            ->where('department_id', $departmentId)
            ->where('role', $role->value)
            ->exists();
    }

    private function firstOfficer(int $departmentId, Role $role): User
    {
        $id = UserDepartmentAssignment::query()->active()
            ->where('department_id', $departmentId)
            ->where('role', $role->value)
            ->whereHas('user', fn ($user) => $user->where('is_active', true))
            ->orderBy('id')
            ->value('user_id');

        return $id !== null
            ? User::query()->findOrFail($id)
            : User::factory()->assignedTo($departmentId, $role)->create();
    }
}
