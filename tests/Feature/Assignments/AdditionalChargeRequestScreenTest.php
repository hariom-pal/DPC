<?php

declare(strict_types=1);

namespace Tests\Feature\Assignments;

use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\UserManagement\Models\AssignmentRequest;
use App\Domain\UserManagement\Models\UserDepartmentAssignment;
use App\Domain\UserManagement\Services\AssignmentRequestService;
use App\Domain\UserManagement\Services\OfficerPool;
use App\Enums\Role;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\SignsAsDepartmentAdmin;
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
    use SignsAsDepartmentAdmin;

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

        // The charge is listed in Beta and ended there by Release: eSigned, with the
        // open-work check (safety audit of 2026-12-06).
        $charge = UserDepartmentAssignment::query()->current()->where('user_id', $this->officer->id)->where('department_id', $this->beta->id)->sole();
        $this->actingAs($this->betaAdmin)->get(route('department.assignment-requests.index'))->assertSee('data-charge="'.$charge->id.'"', false)
            ->assertSee(route('department.users.index'), false);
        $this->signedRelease($this->officer)->assertSessionHasNoErrors();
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

    public function test_an_approved_request_not_yet_in_effect_can_be_withdrawn(): void
    {
        // Effective next month: approved, but nothing has been granted yet. Until
        // now it could not be cancelled, and it blocked every other request for
        // the officer (safety audit of 2026-12-06).
        $this->actingAs($this->betaAdmin)->post(route('department.assignment-requests.store'), $this->form(['effective_from' => today()->addMonth()->toDateString()]));
        $request = AssignmentRequest::query()->sole();
        $this->actingAs($this->cgpscAdmin)->post(route('admin.assignment-requests.decide', $request), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame(AssignmentRequest::STATUS_APPROVED, $request->fresh()->status);

        // Another department still cannot.
        $this->actingAs($this->alphaAdmin)->post(route('department.assignment-requests.cancel', $request))->assertNotFound();

        $this->actingAs($this->betaAdmin)->get(route('department.assignment-requests.index'))
            ->assertSee(route('department.assignment-requests.cancel', $request), false);
        $this->post(route('department.assignment-requests.cancel', $request))->assertSessionHasNoErrors();
        $this->assertSame(AssignmentRequest::STATUS_CANCELLED, $request->fresh()->status);

        // Nothing takes effect on the day.
        $this->travel(2)->months();
        app(AssignmentRequestService::class)->processDue();
        $this->assertNotContains($this->officer->id, $this->betaIds());
    }

    public function test_a_request_already_in_effect_is_not_cancelled_but_released(): void
    {
        $this->actingAs($this->betaAdmin)->post(route('department.assignment-requests.store'), $this->form());
        $request = AssignmentRequest::query()->sole();
        $this->actingAs($this->cgpscAdmin)->post(route('admin.assignment-requests.decide', $request), ['decision' => 'approve']);
        $this->assertSame(AssignmentRequest::STATUS_EFFECTIVE, $request->fresh()->status);

        $this->actingAs($this->betaAdmin)->post(route('department.assignment-requests.cancel', $request))->assertSessionHasErrors('request');
        $this->assertSame(AssignmentRequest::STATUS_EFFECTIVE, $request->fresh()->status);
        $this->assertContains($this->officer->id, $this->betaIds());
    }

    public function test_the_officer_lookup_says_the_same_for_every_account_that_is_not_a_serving_officer(): void
    {
        // Whether an e-mail or mobile has an account at all is not the department's
        // to learn here (safety audit of 2026-12-06).
        $candidate = User::factory()->create(['email' => 'candidate@cg.gov.in', 'mobile' => '9111111111']);
        $inactive = User::factory()->assignedTo($this->alpha, Role::AuthorizedOfficer)->create(['email' => 'gone@cg.gov.in', 'is_active' => false]);

        $this->actingAs($this->betaAdmin);
        $messages = [];
        foreach (['nobody@cg.gov.in', $candidate->email, $candidate->mobile, $this->cgpscAdmin->email, $this->alphaAdmin->email, $inactive->email] as $needle) {
            $this->post(route('department.assignment-requests.store'), $this->form(['officer' => $needle]))->assertSessionHasErrors('officer');
            $messages[$needle] = session('errors')->first('officer');
        }

        $this->assertCount(1, array_unique($messages), 'One message for all: '.json_encode($messages));
        $this->assertSame(0, AssignmentRequest::query()->count());
    }

    public function test_the_officer_email_is_matched_whatever_its_case(): void
    {
        $this->officer->forceFill(['email' => 'Mixed.Case@CG.gov.in'])->save();

        $this->actingAs($this->betaAdmin)->post(route('department.assignment-requests.store'), $this->form(['officer' => 'mixed.case@cg.gov.in']))->assertSessionHasNoErrors();
        $this->assertSame($this->officer->id, AssignmentRequest::query()->sole()->user_id);
    }

    public function test_the_officer_lookup_is_throttled(): void
    {
        $route = Route::getRoutes()->getByName('department.assignment-requests.store');
        $this->assertContains('throttle:30,1', $route->gatherMiddleware());
    }

    public function test_a_transfer_request_is_not_decided_on_the_additional_charge_screen(): void
    {
        // A transfer is Release and pick-up (item 2). A transfer request made any
        // other way must not be approved here: it would move the officer's home
        // posting and hold their work without Release's checks (safety audit of
        // 2026-12-06).
        $request = app(AssignmentRequestService::class)->request($this->betaAdmin, $this->officer, [
            'type' => AssignmentRequest::TYPE_TRANSFER, 'role' => Role::AuthorizedOfficer->value,
            'order_number' => 'GAD/T/1', 'order_date' => today()->subDay()->toDateString(), 'effective_from' => today()->toDateString(),
        ], UploadedFile::fake()->create('order.pdf', 20, 'application/pdf'));

        $this->actingAs($this->cgpscAdmin)->get(route('admin.assignment-requests.index'))->assertOk()
            ->assertDontSee('data-request="'.$request->uuid.'"', false);
        $this->post(route('admin.assignment-requests.decide', $request), ['decision' => 'approve'])->assertNotFound();

        $this->assertSame(AssignmentRequest::STATUS_SUBMITTED, $request->fresh()->status);
        $this->assertContains($this->officer->id, app(OfficerPool::class)->selectable($this->alpha->id)->pluck('id')->all(), 'Still in Alpha.');
        $this->assertNotContains($this->officer->id, $this->betaIds());
    }

    public function test_an_approved_transfer_is_never_applied_by_the_scheduler(): void
    {
        // A transfer is Release and pick-up (item 2). A transfer approved before that
        // would otherwise move the home posting and hold the officer's work with no
        // eSign and no open-work check. It is left exactly as it was, approved and
        // untouched, for the Administrator; nothing marks it failed or cancelled.
        $transfer = app(AssignmentRequestService::class)->request($this->betaAdmin, $this->officer, [
            'type' => AssignmentRequest::TYPE_TRANSFER, 'role' => Role::AuthorizedOfficer->value,
            'order_number' => 'GAD/T/1', 'order_date' => today()->subDay()->toDateString(), 'effective_from' => today()->toDateString(),
        ], UploadedFile::fake()->create('order.pdf', 20, 'application/pdf'));
        $transfer->forceFill(['status' => AssignmentRequest::STATUS_APPROVED, 'decided_by' => $this->cgpscAdmin->id, 'decided_at' => now()->subDay()])->save();
        $before = $transfer->fresh()->only(['status', 'decided_by', 'decided_at', 'processed_at', 'failure_reason', 'resulting_assignment_id']);

        $result = app(AssignmentRequestService::class)->processDue();
        $this->artisan('dpc:process-assignments')->assertSuccessful();

        $this->assertSame(0, $result['effective']);
        $this->assertSame(0, $result['failed']);
        $this->assertSame(1, $result['transfers_held']);
        $this->assertEquals($before, $transfer->fresh()->only(['status', 'decided_by', 'decided_at', 'processed_at', 'failure_reason', 'resulting_assignment_id']));
        $this->assertContains($this->officer->id, app(OfficerPool::class)->selectable($this->alpha->id)->pluck('id')->all(), 'The home posting stands.');
        $this->assertNotContains($this->officer->id, $this->betaIds());
    }

    public function test_the_scheduler_still_applies_an_additional_charge_due_today(): void
    {
        $this->actingAs($this->betaAdmin)->post(route('department.assignment-requests.store'), $this->form(['effective_from' => today()->addDay()->toDateString()]));
        $request = AssignmentRequest::query()->sole();
        $this->actingAs($this->cgpscAdmin)->post(route('admin.assignment-requests.decide', $request), ['decision' => 'approve']);
        $this->assertSame(AssignmentRequest::STATUS_APPROVED, $request->fresh()->status);

        $this->travel(1)->days();
        $result = app(AssignmentRequestService::class)->processDue();

        $this->assertSame(1, $result['effective']);
        $this->assertSame(AssignmentRequest::STATUS_EFFECTIVE, $request->fresh()->status);
        $this->assertContains($this->officer->id, $this->betaIds());
    }
}
