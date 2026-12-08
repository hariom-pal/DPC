<?php

declare(strict_types=1);

namespace Tests\Feature\Allotment;

use App\Domain\Allotment\Services\ProposalAllotmentService;
use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\Master\Models\Designation;
use App\Domain\Master\Models\DpcType;
use App\Domain\PreDpc\Models\PreDpcProposal;
use App\Domain\PreDpc\Services\PreDpcProposalService;
use App\Domain\UserManagement\Models\UserDepartmentAssignment;
use App\Enums\MasterStatus;
use App\Enums\Role;
use Database\Seeders\LookupMasterSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AllotsProposals;
use Tests\Concerns\PrescribesQualifications;
use Tests\Concerns\SignsAsDepartmentAdmin;
use Tests\TestCase;

/**
 * The Department Admin's DPC screens (2026-10-28, reworked 2026-10-29 and
 * 2026-12-08): the AO / AH picker suggests every officer on the portal — an
 * officer belongs to no department — finds one by e-mail, or adds one with both
 * OTPs, with personal details and post only; the DPCs are listed as running or
 * signed. User Management, Release and the additional charge are gone.
 */
class DepartmentOfficerPickerTest extends TestCase
{
    use AllotsProposals;
    use PrescribesQualifications;
    use RefreshDatabase;
    use SignsAsDepartmentAdmin;

    private Department $department;

    private Department $other;

    private User $admin;

    private DepartmentPost $post;

    private Designation $designation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolesAndPermissionsSeeder::class, LookupMasterSeeder::class]);

        $this->department = Department::query()->create(['code' => 'PHE', 'name' => 'Public Health Engineering', 'status' => 'registered']);
        $this->other = Department::query()->create(['code' => 'HED', 'name' => 'Higher Education', 'status' => 'registered']);
        $this->admin = User::factory()->assignedTo($this->department, Role::DepartmentAdmin)->create();
        $this->post = DepartmentPost::query()->create(['department_id' => $this->department->id, 'name' => 'Executive Engineer', 'class_level' => 'I', 'status' => MasterStatus::Active->value]);
        // The designation the department has mapped (2026-10-30).
        $this->designation = Designation::query()->create(['name' => 'Executive Engineer', 'status' => MasterStatus::Active->value]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function newOfficer(array $overrides = []): array
    {
        return $overrides + [
            'employee_number' => '2101', 'name' => 'Shri New Officer', 'email' => 'new.officer@cg.gov.in', 'mobile' => '9123456780',
            'gender' => 'M', 'date_of_birth' => '1980-05-01',
            'email_code' => '123456', 'mobile_code' => '123456',
            'designation_id' => (string) $this->designation->id,
        ];
    }

    public function test_every_officer_on_the_portal_is_found_but_no_commission_department_admin_or_candidate_account(): void
    {
        $own = User::factory()->assignedTo($this->department, Role::AuthorizedOfficer)->create(['email' => 'phe.officer@cg.gov.in', 'name' => 'PHE Officer']);
        $otherDepartments = User::factory()->assignedTo($this->other, Role::AuthorizedOfficer)->create(['email' => 'he.officer@cg.gov.in', 'name' => 'HE Officer']);
        $free = User::factory()->create(['email' => 'free.officer@cg.gov.in', 'name' => 'Free Officer']);

        $this->actingAs($this->admin)->getJson(route('department.officers.lookup', ['email' => 'PHE.Officer@cg.gov.in']))
            ->assertOk()->assertJson(['found' => true, 'id' => $own->id, 'name' => 'PHE Officer'])->assertJsonMissing(['released' => false]);
        $this->getJson(route('department.officers.lookup', ['email' => 'he.officer@cg.gov.in']))
            ->assertOk()->assertJson(['found' => true, 'id' => $otherDepartments->id]);
        $this->getJson(route('department.officers.lookup', ['email' => 'free.officer@cg.gov.in']))
            ->assertOk()->assertJson(['found' => true, 'id' => $free->id]);
        $this->getJson(route('department.officers.lookup', ['email' => 'nobody@cg.gov.in']))->assertOk()->assertJson(['found' => false]);

        $member = User::factory()->create(['email' => 'member@cgpsc.gov.in']);
        $member->assignRole(Role::Member->value);
        $this->getJson(route('department.officers.lookup', ['email' => 'member@cgpsc.gov.in']))->assertOk()->assertJson(['found' => false, 'blocked' => true]);
        // A department's own Department Admin account — this one's or another's — is not an officer to allot.
        $otherAdmin = User::factory()->assignedTo($this->other, Role::DepartmentAdmin)->create(['email' => 'he.admin@cg.gov.in']);
        $this->getJson(route('department.officers.lookup', ['email' => $otherAdmin->email]))->assertOk()->assertJson(['found' => false, 'blocked' => true]);
        User::factory()->create(['email' => 'inactive.officer@cg.gov.in', 'is_active' => false]);
        $this->getJson(route('department.officers.lookup', ['email' => 'inactive.officer@cg.gov.in']))->assertOk()->assertJson(['found' => false, 'blocked' => true]);
        // A Promotion Candidate's login is never an AO or AH (security review, 2026-12-08).
        $candidate = User::factory()->create(['email' => 'candidate.officer@cg.gov.in', 'name' => 'Candidate Officer']);
        $candidate->assignRole(Role::PromotionCandidate->value);
        $this->getJson(route('department.officers.lookup', ['email' => 'candidate.officer@cg.gov.in']))->assertOk()->assertJson(['found' => false, 'blocked' => true]);

        // Suggestions as the e-mail is typed: every officer, never a Department Admin.
        $emails = collect($this->getJson(route('department.officers.search', ['q' => 'officer']))->assertOk()->json('officers'))->pluck('email')->all();
        $this->assertEqualsCanonicalizing(['phe.officer@cg.gov.in', 'he.officer@cg.gov.in', 'free.officer@cg.gov.in'], $emails);
        $this->assertSame([], $this->getJson(route('department.officers.search', ['q' => $this->admin->email]))->json('officers'));
        $this->assertSame([], $this->getJson(route('department.officers.search', ['q' => 'he.admin']))->json('officers'));

        // From the first character typed (2026-10-30).
        $emails = collect($this->getJson(route('department.officers.search', ['q' => 'f']))->assertOk()->json('officers'))->pluck('email')->all();
        $this->assertContains('free.officer@cg.gov.in', $emails);
        $this->assertNotContains($this->admin->email, $emails);
        $this->assertSame([], $this->getJson(route('department.officers.search', ['q' => ' ']))->json('officers'));

        // A suggestion names the officer and nothing more: no mobile, date of birth,
        // Employee ID or key (security review, 2026-12-08).
        foreach ($this->getJson(route('department.officers.search', ['q' => 'officer']))->json('officers') as $suggestion) {
            $this->assertSame(['designation', 'email', 'name'], collect($suggestion)->keys()->sort()->values()->all());
        }
    }

    /**
     * Another department's officer, or one in no department's work, is shown with
     * the mobile masked and cannot be changed (security review, 2026-12-08): the
     * mobile is the sign-in OTP number.
     */
    public function test_an_officer_in_no_departments_work_is_shown_masked_and_changed_by_no_department_admin(): void
    {
        $free = User::factory()->create(['email' => 'free.officer@cg.gov.in', 'mobile' => '9876543210', 'employee_number' => '4401']);
        $posted = User::factory()->assignedTo($this->department, Role::AuthorizedOfficer)->create(['email' => 'posted.officer@cg.gov.in', 'mobile' => '9876500000']);

        $this->actingAs($this->admin);
        foreach ([$free, $posted] as $officer) {
            $this->getJson(route('department.officers.lookup', ['email' => $officer->email]))->assertOk()
                ->assertJson(['found' => true, 'editable' => false, 'mobile' => substr((string) $officer->mobile, 0, 2).'xxxxxx'.substr((string) $officer->mobile, -2)]);
            $this->postJson(route('department.officers.mobile.otp', $officer), ['mobile' => '9000000077'])->assertForbidden();
            $this->putJson(route('department.officers.mobile', $officer), ['mobile' => '9000000077', 'mobile_code' => '123456'])->assertForbidden();
            $this->putJson(route('department.officers.designation', $officer), ['designation_id' => (string) $this->designation->id])->assertForbidden();
        }
        $this->assertSame(['9876543210', '9876500000'], [$free->fresh()?->mobile, $posted->fresh()?->mobile]);

        // Allotted here, the officer is this Department Admin's to correct, in full.
        $this->allotInDepartment($free, $this->department);
        $this->getJson(route('department.officers.lookup', ['email' => $free->email]))->assertOk()
            ->assertJson(['found' => true, 'editable' => true, 'mobile' => '9876543210', 'employee_number' => '4401']);
        $this->putJson(route('department.officers.designation', $free), ['designation_id' => (string) $this->designation->id])->assertOk();

        // The CGPSC Administrator edits an officer with no role from the user list.
        $portalAdmin = User::factory()->create();
        $portalAdmin->assignRole(Role::Admin->value);
        $roleless = User::factory()->create(['name' => 'Roleless Officer']);
        $this->actingAs($portalAdmin)->get(route('admin.users.index'))->assertOk()->assertSee(route('admin.users.edit', $roleless), false);
    }

    /**
     * Whose account a Department Admin changes (2026-12-08): one allotted in this
     * department's proposals in progress — never one who is now in another
     * department only, nor one in no department's work (security review).
     */
    public function test_an_officer_now_in_another_department_is_changed_only_by_that_departments_admin(): void
    {
        $elsewhere = User::factory()->create(['mobile' => '9000000011']);
        $this->allotInDepartment($elsewhere, $this->other);
        $here = User::factory()->create();
        $this->allotInDepartment($here, $this->department);
        $this->allotInDepartment($here, $this->other, Role::AdministrativeHead);

        $this->actingAs($this->admin);
        $this->postJson(route('department.officers.mobile.otp', $elsewhere), ['mobile' => '9000000012'])->assertForbidden();
        $this->getJson(route('department.officers.lookup', ['email' => $elsewhere->email]))->assertOk()->assertJson(['editable' => false, 'mobile' => '90xxxxxx11']);
        $this->putJson(route('department.officers.designation', $elsewhere), ['designation_id' => (string) $this->designation->id])->assertForbidden();
        // In both departments: either Department Admin.
        $this->putJson(route('department.officers.designation', $here), ['designation_id' => (string) $this->designation->id])->assertOk();
        $otherAdmin = User::factory()->assignedTo($this->other, Role::DepartmentAdmin)->create();
        $this->actingAs($otherAdmin)->postJson(route('department.officers.mobile.otp', $elsewhere), ['mobile' => '9000000012'])->assertOk();
    }

    public function test_a_chosen_officers_mobile_changes_only_with_an_otp_to_the_new_number(): void
    {
        $own = User::factory()->assignedTo($this->department, Role::AuthorizedOfficer)->create(['mobile' => '9000000001']);
        $this->allotInDepartment($own, $this->department); // the AO of this department's work (2026-12-08)
        // Now the AO of another department's Pre-DPC, and of none here (2026-12-08).
        $foreign = User::factory()->create();
        $this->allotInDepartment($foreign, $this->other);

        // The picker builds these URLs from the key the lookup returns.
        $key = $this->actingAs($this->admin)->getJson(route('department.officers.lookup', ['email' => $own->email]))->json('key');
        $this->assertSame($own->uuid, $key);
        $this->assertStringContainsString('/officers/'.$key.'/mobile', route('department.officers.mobile', ['officer' => $key]));

        $this->postJson(route('department.officers.mobile.otp', ['officer' => $key]), ['mobile' => '9000000002'])->assertOk();
        $this->putJson(route('department.officers.mobile', $own), ['mobile' => '9000000002', 'mobile_code' => '000000'])->assertStatus(422);
        $this->assertSame('9000000001', $own->fresh()?->mobile);

        $this->putJson(route('department.officers.mobile', $own), ['mobile' => '9000000002', 'mobile_code' => '123456'])
            ->assertOk()->assertJson(['mobile' => '9000000002']);
        $this->assertNotNull($own->fresh()?->mobile_verified_at);

        $this->postJson(route('department.officers.mobile.otp', $foreign), ['mobile' => '9000000003'])->assertForbidden();
    }

    public function test_a_chosen_officers_post_is_changed_from_the_post_master(): void
    {
        $own = User::factory()->assignedTo($this->department, Role::AuthorizedOfficer)->create(['email' => 'phe.post@cg.gov.in']);
        $this->allotInDepartment($own, $this->department); // the AO of this department's work (2026-12-08)
        // Now the AO of another department's Pre-DPC, and of none here (2026-12-08).
        $foreign = User::factory()->create();
        $this->allotInDepartment($foreign, $this->other);
        $this->actingAs($this->admin);

        $key = (string) $this->getJson(route('department.officers.lookup', ['email' => 'phe.post@cg.gov.in']))->json('key');
        $this->putJson(route('department.officers.designation', ['officer' => $key]), ['designation_id' => (string) $this->designation->id])
            ->assertOk()->assertJsonPath('designation_id', $this->designation->id);
        $this->assertSame($this->designation->id, $own->fresh()->designation_id);

        $this->putJson(route('department.officers.designation', ['officer' => $key]), ['designation_id' => '999999'])->assertStatus(422);

        // The whole master for an AO / AH (2026-10-30), mapped here or not; an inactive one is refused.
        $unmapped = Designation::query()->create(['name' => 'Professor', 'status' => MasterStatus::Active->value]);
        $this->putJson(route('department.officers.designation', ['officer' => $key]), ['designation_id' => (string) $unmapped->id])->assertOk();
        $inactive = Designation::query()->create(['name' => 'Retired Post', 'status' => MasterStatus::Inactive->value]);
        $this->putJson(route('department.officers.designation', ['officer' => $key]), ['designation_id' => (string) $inactive->id])->assertStatus(422);
        $this->putJson(route('department.officers.designation', ['officer' => $foreign->uuid]), ['designation_id' => (string) $this->designation->id])->assertForbidden();
    }

    public function test_a_new_officer_is_added_only_with_both_otps(): void
    {
        $this->actingAs($this->admin)->postJson(route('department.officers.otp'), ['email' => 'new.officer@cg.gov.in', 'mobile' => '9123456780'])
            ->assertOk()->assertJson(['sent' => true]);

        $this->postJson(route('department.officers.store'), $this->newOfficer(['mobile_code' => '000000']))->assertStatus(422);
        $this->assertDoesNotMatchRegularExpression('/picker-department/', (string) file_get_contents(resource_path('views/department/allotments/_officers.blade.php')));
        $this->assertFalse(User::query()->where('email', 'new.officer@cg.gov.in')->exists());

        // A role or a department sent by the browser is not taken (2026-12-08).
        $response = $this->postJson(route('department.officers.store'), $this->newOfficer(['department_id' => $this->other->id, 'role' => Role::AuthorizedOfficer->value]))->assertOk()->assertHeader('Cache-Control');
        $officer = User::query()->where('email', 'new.officer@cg.gov.in')->sole();
        $this->assertSame($officer->id, $response->json('id'));
        $this->assertNotEmpty($response->json('password'));
        $this->assertSame(['1980-05-01', 'M'], [$officer->date_of_birth?->toDateString(), $officer->gender]);
        // The Employee ID is taken for an AO or AH too (2026-11-04), and shown when chosen.
        $this->assertSame(['2101', '2101'], [$officer->employee_number, $response->json('employee_number')]);
        $this->assertSame($this->designation->id, $officer->designation_id); // the post (MoM of 2026-10-29)
        $this->assertNotNull($officer->email_verified_at);
        $this->assertNotNull($officer->mobile_verified_at);
        $this->assertTrue($officer->must_change_password);
        // Personal details and post only (2026-12-08): no role, no department. The AO or
        // AH role comes with an allotment, in whichever department makes it.
        $this->assertSame(0, UserDepartmentAssignment::query()->where('user_id', $officer->id)->count());
        $this->assertSame([], $officer->grantedRoleNames());
        $this->assertNull($officer->department_id);

        // An e-mail that already has an account is chosen, never added twice.
        $this->travel(2)->minutes(); // past the OTP rate limit
        $this->postJson(route('department.officers.otp'), ['email' => 'new.officer@cg.gov.in', 'mobile' => '9123456789'])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_the_messages_say_what_is_wrong(): void
    {
        $this->actingAs($this->admin)->postJson(route('department.officers.otp'), ['email' => 'someone@gmail.com', 'mobile' => '9123456780'])
            ->assertStatus(422)->assertJsonPath('errors.email.0', __('department.users.validation.gov_email'));

        $this->post(route('department.allotments.pre-dpc.store'), ['dpc_year' => 2026, 'promotion_to_post_id' => $this->post->id]);
        $this->put(route('department.allotments.pre-dpc.update', PreDpcProposal::query()->sole()), [])
            ->assertSessionHasErrors(['ao_user_id' => __('allotments.picker.choose_ao'), 'ah_user_id' => __('allotments.picker.choose_ah')]);
    }

    public function test_a_complete_pre_dpc_is_allotted_to_any_officer_who_is_posted_nowhere_by_it(): void
    {
        $ao = User::factory()->create();
        $foreign = User::factory()->assignedTo($this->other, Role::AdministrativeHead)->create();
        $otherAdmin = User::factory()->assignedTo($this->other, Role::DepartmentAdmin)->create();
        $feeder = DepartmentPost::query()->create(['department_id' => $this->department->id, 'name' => 'Assistant Engineer', 'class_level' => 'II', 'status' => MasterStatus::Active->value]);
        $proposal = app(PreDpcProposalService::class)->createDraft($this->department, $this->admin, [
            'dpc_year' => 2026, 'promotion_to_post_id' => $this->post->id, 'direct_recruitment_pct' => 0, 'promotion_recruitment_pct' => 100,
            'promotion_sources' => [['promotion_from_post_id' => $feeder->id, 'promotion_percentage' => 100, 'min_experience_years' => 5, 'experience_unit' => 'years', 'cr_years' => 5, 'qualifying_total' => 25, 'qualification_ids' => $this->qualificationIds()]],
            'government_order_number' => 'GO/2026/PHE/1', 'effective_from' => '2026-01-01',
        ]);

        $this->actingAs($this->admin)->get(route('department.allotments.pre-dpc.edit', $proposal))->assertOk()
            ->assertSee('officer-picker', false)->assertSee('js/forms/officer-picker.js', false)
            ->assertSee(__('allotments.picker.hint'));

        // A department's Department Admin account is no officer to allot.
        $this->signedAllot($proposal, ['ao_user_id' => $ao->id, 'ah_user_id' => $otherAdmin->id])
            ->assertSessionHasErrors(['ao_user_id' => __('allotments.errors.not_in_pool', ['name' => $otherAdmin->name])]);

        // An officer of no department and one posted elsewhere before: both allotted, and posted nowhere.
        $this->signedAllot($proposal, ['ao_user_id' => $ao->id, 'ah_user_id' => $foreign->id])->assertSessionHasNoErrors()
            // The pop-up's words (MoM of 12 November 2026).
            ->assertSessionHas('next_step', 'Allotment is Done. Now ask your AO to create DPC.');
        $this->get(route('department.allotments.index', ['view' => 'pre-dpc']))->assertSee('id="next-step-modal"', false)->assertSee('Allotment is Done. Now ask your AO to create DPC.');

        $allotments = app(ProposalAllotmentService::class);
        $this->assertTrue($allotments->isAllotted($ao->fresh(), $proposal, Role::AuthorizedOfficer));
        $this->assertTrue($allotments->isAllotted($foreign->fresh(), $proposal, Role::AdministrativeHead));
        $this->assertSame(0, $ao->fresh()->assignments()->count());
        $this->assertSame($this->other->id, $foreign->fresh()?->department_id, 'The posting recorded before is left as it is.');
        $this->assertSame([Role::AuthorizedOfficer->value], $ao->fresh()->grantedRoleNames());
    }

    public function test_pre_dpcs_running_dpcs_and_closed_dpcs_are_listed_apart(): void
    {
        $preDpc = PreDpcProposal::query()->forceCreate([
            'pre_dpc_number' => 'PDPC-2026-PHE-0001', 'department_id' => $this->department->id, 'dpc_year' => 2026,
            'promotion_to_post_id' => $this->post->id, 'version' => 1, 'status' => 'draft',
        ]);
        $raised = PreDpcProposal::query()->forceCreate([
            'pre_dpc_number' => 'PDPC-2025-PHE-0002', 'department_id' => $this->department->id, 'dpc_year' => 2025,
            'promotion_to_post_id' => $this->post->id, 'version' => 1, 'status' => 'approved', 'approved_at' => now(),
        ]);
        $type = DpcType::query()->where('code', 'fresh')->value('id');
        $running = DpcProposal::query()->forceCreate([
            'department_id' => $this->department->id, 'pre_dpc_proposal_id' => $raised->id, 'dpc_code' => 'DPC-2025-PHE-0001', 'dpc_type_id' => $type, 'promotion_to_post_id' => $this->post->id, 'promotion_from_post_id' => $this->post->id,
            'status' => 'submitted', 'proposal_date' => now()->toDateString(),
        ]);
        $closed = DpcProposal::query()->forceCreate([
            'department_id' => $this->department->id, 'pre_dpc_proposal_id' => $raised->id, 'dpc_code' => 'DPC-2025-PHE-0002', 'dpc_type_id' => $type, 'promotion_to_post_id' => $this->post->id, 'promotion_from_post_id' => $this->post->id,
            'status' => 'cancelled', 'proposal_date' => now()->toDateString(),
        ]);
        [$running, $closed] = [$running->fresh(), $closed->fresh()];

        $this->actingAs($this->admin)->get(route('department.allotments.index', ['view' => 'pre-dpc']))->assertOk()
            ->assertSee('PDPC-2026-PHE-0001')->assertDontSee('PDPC-2025-PHE-0002', false);
        $this->get(route('department.allotments.index'))->assertOk()
            ->assertSee($running->citation())->assertDontSee($closed->citation())->assertDontSee('PDPC-2026-PHE-0001');
        $this->get(route('department.allotments.index', ['view' => 'closed']))->assertOk()
            ->assertSee($closed->citation())->assertDontSee($running->citation());
    }

    public function test_a_draft_pre_dpc_can_be_filled_in_from_the_list_even_before_allotment(): void
    {
        $this->actingAs($this->admin)->post(route('department.allotments.pre-dpc.store'), ['dpc_year' => 2026, 'promotion_to_post_id' => $this->post->id]);
        $draft = PreDpcProposal::query()->sole();

        $this->get(route('department.allotments.index', ['view' => 'pre-dpc']))->assertOk()
            ->assertSee(route('pre-dpc.edit', $draft), false)->assertSee(__('allotments.edit_pre_dpc'));
        $this->get(route('pre-dpc.edit', $draft))->assertOk();
        $this->get(route('department.allotments.pre-dpc.edit', $draft))->assertOk()->assertSee(route('pre-dpc.edit', $draft), false);
    }

    /** User Management, Release and the additional charge are gone (2026-12-08): an officer belongs to no department. */
    public function test_there_is_no_user_management_release_or_additional_charge_any_more(): void
    {
        $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()
            ->assertDontSee('/department/users', false)
            ->assertDontSee('/department/assignment-requests', false);
        $this->get('/department/users')->assertNotFound();
        $this->get('/department/assignment-requests')->assertNotFound();
        $officer = User::factory()->create();
        $this->post('/department/users/'.$officer->getRouteKey().'/release', [])->assertNotFound();

        $superAdmin = User::factory()->create();
        $superAdmin->assignRole(Role::Admin->value);
        $this->actingAs($superAdmin)->get('/admin/assignment-requests')->assertNotFound();
    }

    public function test_only_the_department_admin_uses_the_picker(): void
    {
        $officer = User::factory()->assignedTo($this->department, Role::AuthorizedOfficer)->create();

        $this->actingAs($officer)->getJson(route('department.officers.lookup', ['email' => 'x@cg.gov.in']))->assertForbidden();
        $this->postJson(route('department.officers.store'), $this->newOfficer())->assertForbidden();
    }

    /**
     * A new AO or AH needs an Employee ID, and one already held by another account
     * is refused (2026-11-04).
     */
    public function test_a_new_officer_needs_an_employee_id_no_other_account_holds(): void
    {
        User::factory()->create(['employee_number' => '2999']);
        $this->actingAs($this->admin)->postJson(route('department.officers.otp'), ['email' => 'new.officer@cg.gov.in', 'mobile' => '9123456780'])->assertOk();

        $this->postJson(route('department.officers.store'), $this->newOfficer(['employee_number' => '']))
            ->assertStatus(422)->assertJsonValidationErrors('employee_number');
        $this->postJson(route('department.officers.store'), $this->newOfficer(['employee_number' => '2999']))
            ->assertStatus(422)->assertJsonPath('errors.employee_number.0', __('allotments.picker.employee_number_taken'));

        $this->assertFalse(User::query()->where('email', 'new.officer@cg.gov.in')->exists());
    }
}
