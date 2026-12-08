<?php

declare(strict_types=1);

namespace App\Domain\UserManagement\Services;

use App\Domain\Authentication\Models\User;
use App\Domain\UserManagement\Models\UserDepartmentAssignment;
use App\Enums\Role;

/**
 * Whether an account acts as a department's Department Admin (business decision,
 * 2026-10-26). Since 2026-12-08 an officer belongs to no department, so a Department
 * Admin no longer manages a set of officers posted to it: the officer picker
 * (DepartmentOfficerController) decides whose account a Department Admin may change.
 */
class DepartmentUserAuthority
{
    public function isDepartmentAdmin(?User $actor): bool
    {
        // The role alone is not enough (2026-10-27): administering one DPC also
        // projects it, and must open nothing department-wide. Only a current
        // Department Admin posting in the account's department does.
        return $actor !== null
            && $actor->is_active
            && $actor->hasRole(Role::DepartmentAdmin->value)
            && $actor->department_id !== null
            && UserDepartmentAssignment::query()->current()
                ->where('user_id', $actor->id)
                ->where('department_id', $actor->department_id)
                ->where('role', Role::DepartmentAdmin->value)
                ->exists();
    }
}
