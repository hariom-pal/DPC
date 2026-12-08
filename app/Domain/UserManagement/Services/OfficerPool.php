<?php

declare(strict_types=1);

namespace App\Domain\UserManagement\Services;

use App\Domain\Allotment\Models\ProposalAllotment;
use App\Domain\Authentication\Models\User;
use App\Enums\Role;
use Illuminate\Database\Eloquent\Builder;

/**
 * The officers a department may allot as AO or AH.
 *
 * Since 2026-12-08 an officer belongs to no department: any officer may be the DA,
 * AO or AH of any department, and of many departments' DPCs at once, in different
 * roles. So the pool is every active officer on the portal — not the Commission's
 * accounts, not a department's own Department Admin account, which is the
 * department's rather than a person's, and not a Promotion Candidate's login.
 * There is nothing to release and nobody to pick up: the AO and AH roles follow
 * the allotments (DepartmentAssignmentService::projectRoles), and an allotment
 * posts nobody.
 *
 * Until 2026-12-08 the pool was the department's own officers and those another
 * department had released; the `released_*` columns of those officers are kept as
 * they are.
 */
class OfficerPool
{
    /**
     * @return Builder<User>
     */
    public function selectable(): Builder
    {
        return User::query()
            ->where('is_active', true)
            ->whereDoesntHave('roles', fn (Builder $q) => $q->whereIn('name', [
                ...$this->commissionRoles(),
                Role::DepartmentAdmin->value,
                // A Promotion Candidate's login is theirs to see their own DPC, never an
                // AO's or AH's (security review, 2026-12-08).
                Role::PromotionCandidate->value,
                Role::Individual->value,
            ]));
    }

    public function isSelectable(User $user): bool
    {
        return $this->selectable()->whereKey($user->id)->exists();
    }

    /**
     * The departments the officer is in now: those of the proposals they are the
     * current AO or AH of, still in progress. The Department Admin of one of them
     * looks after the officer's account (business decision, 2026-12-08).
     *
     * @return list<int>
     */
    public function currentDepartmentIds(User $officer): array
    {
        $inProgress = fn (string $table) => fn ($q) => $q->selectRaw('1')->from($table)
            ->whereColumn("{$table}.id", 'proposal_allotments.'.($table === 'pre_dpc_proposals' ? 'pre_dpc_proposal_id' : 'dpc_proposal_id'))
            ->whereColumn("{$table}.department_id", 'proposal_allotments.department_id')
            ->whereNotIn("{$table}.status", ['approved', 'cancelled']);

        return ProposalAllotment::query()->current()
            ->where(fn ($q) => $q->where('ao_user_id', $officer->id)->orWhere('ah_user_id', $officer->id))
            ->where(fn ($q) => $q->whereExists($inProgress('pre_dpc_proposals'))->orWhereExists($inProgress('dpc_proposals')))
            ->distinct()
            ->pluck('department_id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Whether the officer is the current AO or AH of a proposal of this
     * department that is not yet approved or cancelled.
     */
    public function hasOpenWork(User $officer, int $departmentId): bool
    {
        return in_array($departmentId, $this->currentDepartmentIds($officer), true);
    }

    /**
     * @return list<string>
     */
    private function commissionRoles(): array
    {
        return array_map(static fn (Role $role): string => $role->value, Role::commission());
    }
}
