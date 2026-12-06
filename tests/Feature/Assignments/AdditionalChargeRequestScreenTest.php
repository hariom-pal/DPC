<?php

declare(strict_types=1);

namespace Tests\Feature\Assignments;

use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\UserManagement\Models\AssignmentRequest;
use App\Domain\UserManagement\Models\UserDepartmentAssignment;
use App\Domain\UserManagement\Services\OfficerPool;
use App\Enums\Role;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * One AO / AH in more than one department (CGPSC correction list, item 2,
 * 2026-12-06): the screens on the existing additional-charge workflow. The
 * receiving department's Department Admin asks, with the order; the CGPSC Admin
 * approves; the officer then holds both departments, each isolated.
 */
class AdditionalChargeRequestScreenTest extends TestCase
{
    use RefreshDatabase;

    private Department $alpha;

    private Department $beta;

    private User $officer;

    private User $betaAdmin;

    private User $alphaAdmin;

    private User $cgpscAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Storage::fake((string) config('dpc.documents.disk', 'local'));

        $this->alpha = Department::query()->create(['code' => 'ALPHA', 'name' => 'Alpha Department', 'status' => 'registered']);
        $this->beta = Department::query()->create(['code' => 'BETA', 'name' => 'Beta Department', 'status' => 'registered']);

        $this->officer = User::factory()->assignedTo($this->alpha, Role::AuthorizedOfficer)->create(['must_change_password' => false]);
        $this->alphaAdmin = User::factory()->assignedTo($this->alpha, Role::DepartmentAdmin)->create(['must_change_password' => false]);
        $this->betaAdmin = User::factory()->assignedTo($this->beta, Role::DepartmentAdmin)->create(['must_change_password' => false]);
        $this->cgpscAdmin = User::factory()->create(['must_change_password' => false]);
        $this->cgpscAdmin->assignRole(Role::Admin->value);
    }

    /** @return array<string, mixed> */
    private function form(array $overrides = []): array
    {
        return array_merge([
            'officer' => $this->officer->email,
            'role' => Role::AdministrativeHead->value,
            'order_number' => 'GAD/AC/12',
            'order_date' => today()->subDay()->toDateString(),
            'effective_from' => today()->toDateString(),
            'reason' => 'Vacant post of AH',
            'order' => UploadedFile::fake()->create('order.pdf', 20, 'application/pdf'),
        ], $overrides);
    }

    private function betaIds(): array
    {
        return app(OfficerPool::class)->selectable($this->beta->id)->pluck('id')->all();
    }

    public function test_the_department_admin_asks_and_the_cgpsc_approves_and_the_officer_holds_both(): void
    {
        $this->actingAs($this->betaAdmin)->get(route('department.assignment-requests.index'))->assertOk()
            ->assertSee('id="additional-charge-form"', false);

        $this->post(route('department.assignment-requests.store'), $this->form())
            ->assertRedirect(route('department.assignment-requests.index'))->assertSessionHasNoErrors();

        $request = AssignmentRequest::query()->sole();
        $this->assertSame(AssignmentRequest::TYPE_ADDITIONAL_CHARGE, $request->type);
        $this->assertSame(AssignmentRequest::STATUS_SUBMITTED, $request->status);
        $this->assertNotContains($this->officer->id, $this->betaIds(), 'Nothing in Beta before the CGPSC approves.');

        $this->actingAs($this->cgpscAdmin)->get(route('admin.assignment-requests.index'))->assertOk()
            ->assertSee('data-request="'.$request->uuid.'"', false);
        $this->post(route('admin.assignment-requests.decide', $request), ['decision' => 'approve'])->assertSessionHasNoErrors();

        $this->assertSame(AssignmentRequest::STATUS_EFFECTIVE, $request->fresh()->status);
        $this->assertContains($this->officer->id, $this->betaIds(), 'The officer may now be allotted in Beta.');
        $this->assertContains($this->officer->id, app(OfficerPool::class)->selectable($this->alpha->id)->pluck('id')->all(), 'And still in Alpha.');
        $this->assertSame(2, UserDepartmentAssignment::query()->current()->where('user_id', $this->officer->id)->count());
        $this->assertSame(1, User::query()->where('email', $this->officer->email)->count(), 'One account.');

        // The charge is listed in Beta and may be ended there.
        $charge = UserDepartmentAssignment::query()->current()->where('user_id', $this->officer->id)->where('department_id', $this->beta->id)->sole();
        $this->actingAs($this->betaAdmin)->get(route('department.assignment-requests.index'))->assertSee('data-charge="'.$charge->id.'"', false);
        $this->post(route('department.additional-charges.end', $charge), ['reason' => 'Regular AH joined'])->assertSessionHasNoErrors();
        $this->assertNotContains($this->officer->id, $this->betaIds());
        $this->assertContains($this->officer->id, app(OfficerPool::class)->selectable($this->alpha->id)->pluck('id')->all(), 'The primary posting is untouched.');
    }

    public function test_a_single_department_officer_keeps_exactly_their_one_department(): void
    {
        $this->assertSame(1, UserDepartmentAssignment::query()->current()->where('user_id', $this->officer->id)->count());
        $this->assertNotContains($this->officer->id, $this->betaIds(), 'The AO role alone opens no other department.');
        $this->assertContains($this->officer->id, app(OfficerPool::class)->selectable($this->alpha->id)->pluck('id')->all());
    }

    public function test_rejection_gives_nothing_and_needs_a_reason(): void
    {
        $this->actingAs($this->betaAdmin)->post(route('department.assignment-requests.store'), $this->form());
        $request = AssignmentRequest::query()->sole();

        $this->actingAs($this->cgpscAdmin)->post(route('admin.assignment-requests.decide', $request), ['decision' => 'reject'])->assertSessionHasErrors('decision');
        $this->post(route('admin.assignment-requests.decide', $request), ['decision' => 'reject', 'reason' => 'Order not of the competent authority'])->assertSessionHasNoErrors();

        $this->assertSame(AssignmentRequest::STATUS_REJECTED, $request->fresh()->status);
        $this->assertNotContains($this->officer->id, $this->betaIds());
    }

    public function test_only_the_cgpsc_admin_decides_and_only_the_asking_department_sees_its_request(): void
    {
        $this->actingAs($this->betaAdmin)->post(route('department.assignment-requests.store'), $this->form());
        $request = AssignmentRequest::query()->sole();

        // A Department Admin cannot approve, not even their own request.
        $this->actingAs($this->betaAdmin)->post(route('admin.assignment-requests.decide', $request), ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($this->officer)->get(route('admin.assignment-requests.index'))->assertForbidden();

        // Another department's Admin neither sees, cancels nor downloads it.
        $this->actingAs($this->alphaAdmin)->get(route('department.assignment-requests.index'))->assertOk()
            ->assertDontSee('data-request="'.$request->uuid.'"', false);
        $this->post(route('department.assignment-requests.cancel', $request))->assertNotFound();
        $this->get(route('department.assignment-requests.document', $request))->assertNotFound();
        $this->assertSame(AssignmentRequest::STATUS_SUBMITTED, $request->fresh()->status);

        // An officer is not a Department Admin.
        $this->actingAs($this->officer)->get(route('department.assignment-requests.index'))->assertForbidden();

        // The asking Admin may cancel it.
        $this->actingAs($this->betaAdmin)->post(route('department.assignment-requests.cancel', $request))->assertSessionHasNoErrors();
        $this->assertSame(AssignmentRequest::STATUS_CANCELLED, $request->fresh()->status);
    }

    public function test_the_existing_rules_refuse_what_they_refused(): void
    {
        $this->actingAs($this->betaAdmin);

        // No such account.
        $this->post(route('department.assignment-requests.store'), $this->form(['officer' => 'nobody@cg.gov.in']))->assertSessionHasErrors('officer');
        // A Department Admin is not an AO / AH with a posting.
        $this->post(route('department.assignment-requests.store'), $this->form(['officer' => $this->alphaAdmin->email]))->assertSessionHasErrors('officer');
        // Only AO or AH.
        $this->post(route('department.assignment-requests.store'), $this->form(['role' => Role::DepartmentAdmin->value]))->assertSessionHasErrors('role');
        // The order is mandatory.
        $this->post(route('department.assignment-requests.store'), $this->form(['order' => null]))->assertSessionHasErrors('order');

        // One open request per officer.
        $this->post(route('department.assignment-requests.store'), $this->form())->assertSessionHasNoErrors();
        $this->post(route('department.assignment-requests.store'), $this->form())->assertSessionHasErrors('officer');

        $this->assertSame(1, AssignmentRequest::query()->count());
    }
}
