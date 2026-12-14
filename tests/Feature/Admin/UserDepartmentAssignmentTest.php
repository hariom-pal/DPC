<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\Master\Models\Designation;
use App\Domain\Notification\Services\NotificationRecipientResolver;
use App\Domain\UserManagement\Models\UserDepartmentAssignment;
use App\Domain\UserManagement\Services\DepartmentAssignmentService;
use App\Enums\DepartmentStatus;
use App\Enums\MasterStatus;
use App\Enums\Role;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Change item 2: an officer's department is a dated posting, not a property of
 * their account.
 *
 * The register's worked example is the spine of this file — Hariom Pal is an AO
 * in Higher Education today and an AO in Forest tomorrow, and it is the same
 * person with the same login. Every test below asserts one half of that: the
 * login survives, the history survives, and nothing about the old department
 * survives *as current*.
 */
class UserDepartmentAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private Department $higherEducation;

    private Department $forest;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         | Freeze the clock before any fixture exists.
         |
         | `assignedTo()` posts the officer with effect from *today*, and the
         | tests below transfer them on 2026-09-01. Left on the real calendar
         | that is a comparison between a hardcoded date and whatever day the
         | suite happens to run, so the file passed until the real date reached
         | 2026-09-01 and the fixture posting began on the very day of the
         | transfer — which the business rule rightly refuses, because a
         | transfer must take effect after the posting it closes. Pinning the
         | fixture date makes the interval explicit and the suite date-proof.
         */
        $this->travelTo(Carbon::parse('2026-08-01'));

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->higherEducation = Department::query()->create([
            'code' => 'HED', 'name' => 'Higher Education Department', 'status' => DepartmentStatus::Registered->value,
        ]);
        $this->forest = Department::query()->create([
            'code' => 'FOR', 'name' => 'Forest Department', 'status' => DepartmentStatus::Registered->value,
        ]);

        $this->admin = User::factory()->create();
        $this->admin->assignRole(Role::Admin->value);
    }

    private function service(): DepartmentAssignmentService
    {
        return app(DepartmentAssignmentService::class);
    }

    public function test_a_transfer_keeps_the_same_account_and_closes_the_previous_posting(): void
    {
        $officer = User::factory()->assignedTo($this->higherEducation)->create([
            'name' => 'Hariom Pal', 'email' => 'hariom.pal@cg.gov.in',
        ]);

        $this->travelTo(Carbon::parse('2026-09-01'));
        $this->service()->assign($officer, $this->forest, Role::AuthorizedOfficer);

        $officer->refresh()->unsetRelation('activeAssignment');

        // The same account, the same login.
        $this->assertSame(1, User::query()->where('email', 'hariom.pal@cg.gov.in')->count());
        $this->assertSame('hariom.pal@cg.gov.in', $officer->email);

        // Now in Forest.
        $this->assertSame($this->forest->id, $officer->department_id);
        $this->assertSame('Forest Department', $officer->department?->name);

        // The Higher Education posting is closed, dated out, and still there.
        $this->assertSame(2, $officer->assignments()->count());

        $closed = $officer->assignments()->where('department_id', $this->higherEducation->id)->sole();
        $this->assertFalse($closed->isActive());
        $this->assertSame('2026-08-31', $closed->effective_to?->toDateString());
    }

    /**
     * Since 2026-10-27 an officer may hold several active assignments — but only
     * one primary posting, and only one assignment in any one department (so never
     * AO and AH of the same department). Enforced by unique indexes, so it holds
     * even against code that bypasses the service.
     */
    public function test_the_database_refuses_a_second_primary_or_a_second_assignment_in_one_department(): void
    {
        $officer = User::factory()->assignedTo($this->higherEducation)->create();

        // A second active assignment in another department, as additional charge: allowed.
        UserDepartmentAssignment::query()->create([
            'user_id' => $officer->id, 'department_id' => $this->forest->id, 'role' => Role::AdministrativeHead->value,
            'kind' => UserDepartmentAssignment::KIND_ADDITIONAL_CHARGE, 'effective_from' => Carbon::today(), 'active_flag' => 1,
        ]);

        $third = Department::query()->create(['code' => 'THIRD', 'name' => 'Third Department', 'status' => 'registered']);

        foreach ([
            // A second primary posting, in a department the officer holds nothing in.
            ['department_id' => $third->id, 'kind' => UserDepartmentAssignment::KIND_PRIMARY, 'primary_flag' => 1],
            // A second assignment — in the other role — in the same department.
            ['department_id' => $this->higherEducation->id, 'kind' => UserDepartmentAssignment::KIND_ADDITIONAL_CHARGE, 'role' => Role::AdministrativeHead->value],
        ] as $row) {
            try {
                UserDepartmentAssignment::query()->create(array_replace([
                    'user_id' => $officer->id, 'role' => Role::AuthorizedOfficer->value,
                    'effective_from' => Carbon::today(), 'active_flag' => 1,
                ], $row));
                $this->fail('Refused: '.json_encode($row));
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_any_number_of_closed_postings_may_coexist(): void
    {
        $officer = User::factory()->assignedTo($this->higherEducation)->create();

        $this->travelTo(Carbon::parse('2026-09-01'));
        $this->service()->assign($officer, $this->forest, Role::AuthorizedOfficer);

        $this->travelTo(Carbon::parse('2026-10-01'));
        $this->service()->assign($officer, $this->higherEducation, Role::AdministrativeHead);

        $this->assertSame(3, $officer->assignments()->count());
        $this->assertSame(1, $officer->assignments()->whereNotNull('active_flag')->count());
    }

    public function test_the_role_follows_the_posting(): void
    {
        $officer = User::factory()->assignedTo($this->higherEducation, Role::AuthorizedOfficer)->create();
        $this->assertTrue($officer->hasRole(Role::AuthorizedOfficer->value));

        $this->travelTo(Carbon::parse('2026-09-01'));
        $this->service()->assign($officer, $this->higherEducation, Role::AdministrativeHead);

        $officer->refresh()->unsetRelation('roles');

        $this->assertTrue($officer->hasRole(Role::AdministrativeHead->value));

        // The point of the test: the officer is no longer an Authorized Officer.
        // Left behind, they could still file the department's proposals.
        $this->assertFalse($officer->hasRole(Role::AuthorizedOfficer->value));
    }

    public function test_release_closes_the_posting_and_removes_the_role_but_keeps_the_account(): void
    {
        $officer = User::factory()->assignedTo($this->higherEducation)->create();

        $this->travelTo(Carbon::parse('2026-09-01'));
        $this->service()->release($officer);

        $officer->refresh()->unsetRelation('activeAssignment');
        $officer->unsetRelation('roles');

        $this->assertNull($officer->department_id);
        $this->assertFalse($officer->hasRole(Role::AuthorizedOfficer->value));

        // Still an account, still active, still with its history.
        $this->assertTrue($officer->is_active);
        $this->assertSame(1, $officer->assignments()->count());
    }

    public function test_a_commission_role_is_not_stripped_by_releasing_a_posting(): void
    {
        $officer = User::factory()->assignedTo($this->higherEducation)->create();
        $officer->assignRole(Role::Member->value);

        $this->service()->release($officer);

        $officer->refresh()->unsetRelation('roles');

        // No posting granted the Commission role, so no release can take it away.
        $this->assertTrue($officer->hasRole(Role::Member->value));
        $this->assertFalse($officer->hasRole(Role::AuthorizedOfficer->value));
    }

    public function test_notifications_follow_the_officer_out_of_the_department_immediately(): void
    {
        $officer = User::factory()->assignedTo($this->higherEducation)->create();
        $resolver = app(NotificationRecipientResolver::class);

        $before = $resolver->resolve($this->higherEducation->id, [Role::AuthorizedOfficer->value]);
        $this->assertTrue($before->contains('id', $officer->id));

        $this->travelTo(Carbon::parse('2026-09-01'));
        $this->service()->assign($officer, $this->forest, Role::AuthorizedOfficer);

        $after = $resolver->resolve($this->higherEducation->id, [Role::AuthorizedOfficer->value]);
        $this->assertFalse(
            $after->contains('id', $officer->id),
            'A transferred officer was still being notified about their former department.',
        );

        $now = $resolver->resolve($this->forest->id, [Role::AuthorizedOfficer->value]);
        $this->assertTrue($now->contains('id', $officer->id));
    }

    public function test_the_department_lists_only_officers_currently_posted_to_it(): void
    {
        $officer = User::factory()->assignedTo($this->higherEducation)->create();

        $this->travelTo(Carbon::parse('2026-09-01'));
        $this->service()->assign($officer, $this->forest, Role::AuthorizedOfficer);

        $this->assertSame(0, $this->higherEducation->users()->count());
        $this->assertSame(1, $this->forest->users()->count());

        // The posting itself is still on record against the old department.
        $this->assertSame(1, $this->higherEducation->assignments()->count());
    }

    /**
     * The Role Assignments screen shows the postings recorded before, read only
     * (2026-12-08): an officer is posted to no department and transferred by nobody.
     */
    public function test_the_admin_screen_shows_the_history_and_posts_nobody(): void
    {
        $officer = User::factory()->assignedTo($this->higherEducation)->create(['name' => 'Hariom Pal']);

        $this->actingAs($this->admin)
            ->get(route('admin.users.assignments.index', $officer))
            ->assertOk()
            ->assertSee('Higher Education Department')
            ->assertDontSee('name="department_id"', false)
            ->assertDontSee('name="role"', false);

        $this->post('/admin/users/'.$officer->getRouteKey().'/assignments', [
            'department_id' => $this->forest->id,
            'role' => Role::AuthorizedOfficer->value,
        ])->assertStatus(405);
        $this->delete('/admin/users/'.$officer->getRouteKey().'/assignments')->assertStatus(405);

        $this->assertSame(1, $officer->assignments()->count());
        $this->assertSame($this->higherEducation->id, $officer->refresh()->department_id);
    }

    /**
     * The Administrator gives the Commission's roles only, with no department
     * (2026-12-08): an officer is added by a Department Admin, with no role, and a
     * Department Admin is invited on the department's official e-mail.
     */
    public function test_provisioning_refuses_a_department_role_and_a_department(): void
    {
        foreach ([Role::AuthorizedOfficer, Role::AdministrativeHead, Role::DepartmentAdmin] as $role) {
            $this->actingAs($this->admin)
                ->post(route('admin.users.store'), [
                    'date_of_birth' => '1979-09-09', 'gender' => 'M',
                    'name' => 'Shri A. Officer',
                    'email' => 'a.officer@cg.gov.in',
                    'mobile' => '9800000001',
                    'role' => $role->value,
                    'department_id' => (string) $this->forest->id,
                    'designation_id' => (string) Designation::query()->firstOrCreate(['name' => 'Deputy Secretary'], ['status' => 'active'])->id,
                ])
                ->assertSessionHasErrors(['role', 'department_id']);
        }

        $this->assertDatabaseMissing('users', ['email' => 'a.officer@cg.gov.in']);

        // The form offers neither.
        $this->get(route('admin.users.create'))->assertOk()
            ->assertDontSee('name="department_id"', false)
            ->assertDontSee('value="'.Role::AuthorizedOfficer->value.'"', false)
            ->assertDontSee('value="'.Role::DepartmentAdmin->value.'"', false)
            ->assertSee('value="'.Role::Secretary->value.'"', false);
    }

    public function test_provisioning_a_commission_role_refuses_a_department(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.users.store'), [
                'date_of_birth' => '1979-09-09', 'gender' => 'M', // checked against DigiLocker (2026-10-27)
                'name' => 'Hon. Member',
                'email' => 'member@cgpsc.gov.in',
                'mobile' => '9800000002',
                'role' => Role::Member->value,
                'department_id' => $this->forest->id,
            ])
            ->assertSessionHasErrors('department_id');
    }

    /**
     * A designation comes from the Designation master only (2026-11-04): an
     * unknown id or a withdrawn designation is refused. An officer's account needs
     * one when it is edited here.
     */
    public function test_a_designation_comes_from_the_master_only(): void
    {
        $withdrawn = Designation::query()->create(['name' => 'Retired Rank', 'status' => MasterStatus::Inactive->value]);
        $post = fn (mixed $designation): array => [
            'date_of_birth' => '1979-09-09', 'gender' => 'M', 'name' => 'Shri A. Staff', 'email' => 'a.staff@cg.gov.in',
            'mobile' => '9800000003', 'role' => Role::CgpscStaff->value, 'designation_id' => $designation,
        ];

        foreach (['999999', (string) $withdrawn->id] as $designation) {
            $this->actingAs($this->admin)->post(route('admin.users.store'), $post($designation))->assertSessionHasErrors('designation_id');
        }

        $this->assertFalse(User::query()->where('email', 'a.staff@cg.gov.in')->exists());

        // A Department Admin's account needs a post; an AO's or AH's never does (2026-12-09).
        $departmentAdmin = User::factory()->assignedTo($this->higherEducation, Role::DepartmentAdmin)->create(['designation_id' => null]);
        $this->put(route('admin.users.update', $departmentAdmin), [
            'name' => $departmentAdmin->name, 'email' => $departmentAdmin->email, 'mobile' => $departmentAdmin->mobile, 'designation_id' => '',
        ])->assertSessionHasErrors('designation_id');

        // An AO's form shows no post field (2026-12-14); saved without one, the post
        // recorded before is left as it is, and a post sent anyway is refused.
        $kept = (int) Designation::query()->firstOrCreate(['name' => 'Deputy Secretary'], ['status' => 'active'])->id;
        $officer = User::factory()->create(['designation_id' => $kept]);
        $officer->assignRole(Role::AuthorizedOfficer->value);
        $this->get(route('admin.users.edit', $officer))->assertOk()->assertDontSee('name="designation_id"', false);
        $this->get(route('admin.users.edit', $departmentAdmin))->assertOk()->assertSee('name="designation_id"', false);
        $this->put(route('admin.users.update', $officer), [
            'name' => $officer->name, 'email' => $officer->email, 'mobile' => '9800000044',
        ])->assertSessionHasNoErrors();
        $this->assertSame(['9800000044', $kept], [$officer->fresh()?->mobile, $officer->fresh()?->designation_id]);
        $this->put(route('admin.users.update', $officer), [
            'name' => $officer->name, 'email' => $officer->email, 'mobile' => '9800000044', 'designation_id' => (string) $kept,
        ])->assertSessionHasErrors('designation_id');
    }

    /**
     * An officer's account is edited for its details only (2026-12-08): its roles
     * follow its allotments, so a role or a department sent with it is refused and
     * the posting recorded before stays as it is.
     */
    public function test_an_officers_account_keeps_its_roles_when_its_details_are_edited(): void
    {
        $officer = User::factory()->assignedTo($this->higherEducation)->create(['email' => 'x@cg.gov.in']);
        // What the form posts: an AO's shows no post (2026-12-14).
        $details = ['name' => $officer->name, 'email' => 'x@cg.gov.in', 'mobile' => $officer->mobile];

        $this->actingAs($this->admin)->get(route('admin.users.edit', $officer))->assertOk()->assertDontSee('name="role"', false);

        $this->put(route('admin.users.update', $officer), $details + ['role' => Role::Chairman->value])->assertSessionHasErrors('role');
        $this->put(route('admin.users.update', $officer), $details + ['department_id' => (string) $this->forest->id])->assertSessionHasErrors('department_id');

        $this->put(route('admin.users.update', $officer), array_merge($details, ['mobile' => '9800000099']))->assertRedirect(route('admin.users.index'));

        $officer->refresh()->unsetRelation('activeAssignment');
        $officer->unsetRelation('roles');
        $this->assertSame('9800000099', $officer->mobile);
        $this->assertSame($this->higherEducation->id, $officer->department_id);
        $this->assertTrue($officer->hasRole(Role::AuthorizedOfficer->value));
        $this->assertFalse($officer->hasRole(Role::Chairman->value));
    }

    public function test_only_the_administrator_reaches_role_assignments(): void
    {
        $officer = User::factory()->assignedTo($this->higherEducation)->create();

        $this->actingAs($officer)
            ->get(route('admin.users.assignments.index', $officer))
            ->assertForbidden();
    }
}
