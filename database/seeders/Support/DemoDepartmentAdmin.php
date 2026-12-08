<?php

declare(strict_types=1);

namespace Database\Seeders\Support;

use App\Domain\Authentication\Events\CredentialsIssued;
use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\UserManagement\Models\UserDepartmentAssignment;
use App\Domain\UserManagement\Services\UserProvisioningService;
use App\Enums\Role;
use Illuminate\Support\Facades\Event;

/**
 * The department's Department Admin for seeded data: the one it has, or one
 * provisioned as any account is. Since 2026-12-08 the Department Admin builds and
 * sends a Pre-DPC and the Authorized Officer accepts it, so seeded Pre-DPCs need one.
 */
final class DemoDepartmentAdmin
{
    public static function for(Department $department): User
    {
        $existing = User::query()
            ->whereHas('assignments', fn ($query) => $query
                ->whereNotNull('active_flag')
                ->where('department_id', $department->id)
                ->where('role', Role::DepartmentAdmin->value))
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $email = 'da.'.strtolower((string) $department->code).'@demo.cg.gov.in';

        // The credentials notice would mail a password nobody is given.
        Event::fakeFor(fn () => app(UserProvisioningService::class)->provision([
            'name' => 'Department Admin, '.$department->name,
            'email' => $email,
            'mobile' => '98'.str_pad((string) $department->id, 8, '0', STR_PAD_LEFT),
            'designation_id' => null,
            'role' => Role::DepartmentAdmin->value,
            'department_id' => $department->id,
        ]), [CredentialsIssued::class]);

        // Active, as the seeders make their AO and AH; no password is set here.
        $admin = User::query()->where('email', $email)->firstOrFail();
        $admin->forceFill(['is_active' => true])->save();

        // Posted from before the seeded history (Pre-DPCs dated January 2026), so the
        // posting is current on the dates the seeders act on.
        UserDepartmentAssignment::query()->where('user_id', $admin->id)->update(['effective_from' => '2020-01-01']);

        return $admin;
    }
}
