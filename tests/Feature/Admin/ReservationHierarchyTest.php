<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\Master\Models\DepartmentPostChange;
use App\Domain\Master\Models\PayScale;
use App\Domain\Master\Models\ReservationCategory;
use App\Domain\Master\Models\ReservationRoster;
use App\Enums\MasterStatus;
use App\Enums\Role;
use App\Enums\ServiceClass;
use Database\Seeders\DepartmentMasterSeeder;
use Database\Seeders\DepartmentPostSeeder;
use Database\Seeders\LookupMasterSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AllotsProposals;
use Tests\TestCase;

class ReservationHierarchyTest extends TestCase
{
    use AllotsProposals;
    use RefreshDatabase;

    private function admin(): User
    {
        $this->seed([RolesAndPermissionsSeeder::class, DepartmentMasterSeeder::class, LookupMasterSeeder::class, DepartmentPostSeeder::class]);
        $admin = User::factory()->create();
        $admin->assignRole(Role::Admin->value);

        return $admin;
    }

    /**
     * The department's Authorized Officer maps a post by request, applied once the
     * Department Admin approves (2026-11-03).
     */
    public function test_the_authorized_officer_can_create_a_post(): void
    {
        $this->admin();
        $department = Department::query()->where('code', 'SE')->firstOrFail();
        // Allotted in the department (2026-12-08: an officer is posted to none).
        $ao = User::factory()->create();
        $this->allotInDepartment($ao, $department);

        $this->actingAs($ao->fresh())
            ->post(route('post-mapping.store'), [
                'department_id' => $department->id,
                'name' => 'Additional Director',
                'class_level' => ServiceClass::from('I')->value,
                // Required since the MoM of 2026-10-29.
                'pay_scale_id' => (string) PayScale::query()->firstOrCreate(['label' => 'Level-12 (78800-209200)'], ['code' => 'L12', 'minimum_pay' => 78800, 'status' => MasterStatus::Active->value])->id,
                'status' => MasterStatus::Active->value,

                // A mapping is effective-dated since 2026-08-25 — it is what a
                // Government Order authorises from a date.
                'effective_from' => now()->toDateString(),
                'retirement_age' => 62,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('post-mapping.index'));
        $this->assertDatabaseMissing('department_posts', ['name' => 'Additional Director']);

        $da = User::factory()->assignedTo($department, Role::DepartmentAdmin)->create();
        $this->actingAs($da)->post(route('department.posts.changes.approve', DepartmentPostChange::query()->sole()))
            ->assertRedirect(route('department.posts.show', DepartmentPost::query()->latest('id')->firstOrFail()));

        $this->assertDatabaseHas('department_posts', ['name' => 'Additional Director', 'department_id' => $department->id]);
    }

    public function test_admin_can_create_a_roster_and_add_points_within_size(): void
    {
        $admin = $this->admin();
        // The seeded posts are School Education's (2026-10-17).
        $department = Department::query()->where('code', 'SE')->firstOrFail();
        $post = DepartmentPost::query()->where('department_id', $department->id)->firstOrFail();
        $category = ReservationCategory::query()->where('code', 'UR')->firstOrFail();

        $this->actingAs($admin)->post(route('admin.reservation-rosters.store'), [
            'department_id' => $department->id,
            'post_id' => $post->id,
            'name' => 'US-to-DS 100-point',
            'size' => 10,
            'status' => MasterStatus::Active->value,
        ]);

        $roster = ReservationRoster::query()->where('name', 'US-to-DS 100-point')->firstOrFail();

        $this->actingAs($admin)
            ->post(route('admin.reservation-rosters.points.store', $roster), [
                'point_no' => 1,
                'reservation_category_id' => $category->id,
            ])
            ->assertRedirect(route('admin.reservation-rosters.edit', $roster));

        $this->assertDatabaseHas('reservation_roster_points', ['reservation_roster_id' => $roster->id, 'point_no' => 1]);
    }

    public function test_roster_point_beyond_size_is_rejected(): void
    {
        $admin = $this->admin();
        // The seeded posts are School Education's (2026-10-17).
        $department = Department::query()->where('code', 'SE')->firstOrFail();
        $post = DepartmentPost::query()->where('department_id', $department->id)->firstOrFail();
        $category = ReservationCategory::query()->where('code', 'UR')->firstOrFail();

        $roster = ReservationRoster::query()->create([
            'department_id' => $department->id, 'post_id' => $post->id,
            'name' => 'Small', 'size' => 5, 'status' => 'active',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.reservation-rosters.points.store', $roster), [
                'point_no' => 6,
                'reservation_category_id' => $category->id,
            ])
            ->assertSessionHasErrors('point_no');
    }

    public function test_admin_can_create_a_reservation_policy(): void
    {
        $admin = $this->admin();
        $category = ReservationCategory::query()->where('code', 'ST')->firstOrFail();

        $this->actingAs($admin)
            ->post(route('admin.reservation-policies.store'), [
                'reservation_category_id' => $category->id,
                'percentage' => '32',
                'effective_from' => '2020-01-01',
                'status' => MasterStatus::Active->value,
            ])
            ->assertRedirect(route('admin.reservation-policies.index'));

        $this->assertDatabaseHas('reservation_policies', ['reservation_category_id' => $category->id]);
    }
}
