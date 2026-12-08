<?php

declare(strict_types=1);

namespace Tests\Feature\Allotment;

use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Enums\Role;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Department Admin's menu, in the order the business set (2026-11-04): Post
 * Mapping first, then Create New Pre-DPC, User Management, and the three lists.
 */
class DepartmentAdminMenuTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_department_admin_menu_is_in_the_business_order(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $department = Department::query()->create(['code' => 'SE', 'name' => 'School Education', 'status' => 'registered']);
        $admin = User::factory()->assignedTo($department, Role::DepartmentAdmin)->create();

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()->assertSeeInOrder([
            'data-menu="post-mapping"',
            'data-menu="create-pre-dpc"',
            'data-menu="pre-dpc"',
            'data-menu="running"',
            'data-menu="closed"',
        ], false);

        // One DPC menu in the header (2026-11-13): the DPC items are its entries; Post
        // Mapping stays outside it, its own button ahead of the menu.
        $page = (string) $this->get(route('dashboard'))->getContent();
        $menu = substr($page, (int) strpos($page, 'id="dpc-menu"'));
        $menu = substr($menu, 0, (int) strpos($menu, '</ul>'));
        foreach (['create-pre-dpc', 'pre-dpc', 'running', 'closed'] as $item) {
            $this->assertMatchesRegularExpression('/class="dropdown-item[^"]*" href="[^"]+" data-menu="'.$item.'"/', $menu);
        }
        $this->assertStringNotContainsString('data-menu="post-mapping"', $menu);
        // User Management and the additional charge are gone (2026-12-08).
        $this->assertStringNotContainsString('data-menu="users"', $page);
        $this->assertStringNotContainsString('data-menu="additional-charge"', $page);
        $this->assertMatchesRegularExpression('/<a class="btn btn-sm btn-outline-light" href="[^"]+" data-menu="post-mapping"/', $page);
        $this->get(route('department.posts.index'))->assertOk()
            ->assertSee('class="btn btn-sm btn-light" href="'.e(route('department.posts.index')).'" data-menu="post-mapping"', false);
        $this->get(route('department.allotments.index', ['view' => 'closed']))->assertOk()
            ->assertSee('class="dropdown-item active" href="'.e(route('department.allotments.index', ['view' => 'closed'])).'" data-menu="closed"', false);

        // The dashboard's tiles in the same order.
        $tiles = (string) $this->get(route('dashboard'))->getContent();
        $tiles = substr($tiles, (int) strpos($tiles, __('ui.dashboard.your_workspace')));
        $at = array_map(fn (string $url): int|false => strpos($tiles, 'href="'.e($url).'"'), [
            route('department.posts.index'),
            route('department.allotments.pre-dpc.create'),
            route('department.allotments.index', ['view' => 'pre-dpc']),
            route('department.allotments.index'),
            route('department.allotments.index', ['view' => 'closed']),
        ]);
        $this->assertNotContains(false, $at, 'Every tile is shown.');
        $sorted = $at;
        sort($sorted);
        $this->assertSame($sorted, $at, 'The tiles follow the menu order.');
    }
}
