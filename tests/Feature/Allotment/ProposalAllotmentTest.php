<?php

declare(strict_types=1);

namespace Tests\Feature\Allotment;

use App\Domain\Allotment\Exceptions\AllotmentRefused;
use App\Domain\Allotment\Models\ProposalAllotment;
use App\Domain\Allotment\Services\ProposalAllotmentService;
use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\Master\Models\PayScale;
use App\Domain\PreDpc\Enums\PreDpcStatus;
use App\Domain\PreDpc\Models\PreDpcProposal;
use App\Domain\Shared\Events\WorkflowTransitioned;
use App\Domain\Shared\Services\DashboardSummaryService;
use App\Domain\Signature\Models\Signature;
use App\Enums\MasterStatus;
use App\Enums\Role;
use Database\Seeders\LookupMasterSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\Support\PptPromotionRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\OpensPreDpcs;
use Tests\Concerns\PrescribesQualifications;
use Tests\Concerns\RaisesDpcProposals;
use Tests\Concerns\SignsAsDepartmentAdmin;
use Tests\TestCase;

/**
 * Per-proposal allotment to an AO and an AH (business decisions A1–A5,
 * 2026-10-26; docs/plans/PROPOSAL-ALLOTMENT-PLAN.md).
 */
class ProposalAllotmentTest extends TestCase
{
    use OpensPreDpcs, RaisesDpcProposals {
        OpensPreDpcs::allot insteadof RaisesDpcProposals;
        OpensPreDpcs::departmentHasOfficer insteadof RaisesDpcProposals;
        OpensPreDpcs::firstOfficer insteadof RaisesDpcProposals;
        OpensPreDpcs::allotInDepartment insteadof RaisesDpcProposals;
    }
    use PrescribesQualifications;
    use RefreshDatabase;
    use SignsAsDepartmentAdmin;

    private Department $department;

    private User $departmentAdmin;

    private User $ao;

    private User $otherAo;

    private User $ah;

    private User $otherAh;

    private DepartmentPost $fromPost;

    private DepartmentPost $toPost;

    protected function setUp(): void
    {
        parent::setUp();
        // Not about the Vacancy Management record that goes with a submission (CombinedPreDpcVacancyTest).
        config(['dpc.pre_dpc_submission.with_vacancy' => false]);
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(LookupMasterSeeder::class);
        // A DPC is raised only under a Class Master promotion rule.
        PptPromotionRules::record(['I-I' => 35, 'II-I' => 31, 'II-II' => 27, 'default' => 25], tribalBonus: 2, superSeatPoints: 9);

        $this->department = Department::query()->create(['code' => 'HE', 'name' => 'Higher Education Department', 'status' => 'registered']);
        $this->departmentAdmin = User::factory()->assignedTo($this->department, Role::DepartmentAdmin)->create();
        $this->ao = User::factory()->assignedTo($this->department, Role::AuthorizedOfficer)->create(['name' => 'Allotted AO']);
        $this->otherAo = User::factory()->assignedTo($this->department, Role::AuthorizedOfficer)->create(['name' => 'Other AO']);
        $this->ah = User::factory()->assignedTo($this->department, Role::AdministrativeHead)->create(['name' => 'Allotted AH']);
        $this->otherAh = User::factory()->assignedTo($this->department, Role::AdministrativeHead)->create(['name' => 'Other AH']);

        $scale = PayScale::query()->create(['code' => 'L12', 'label' => 'Level-12', 'minimum_pay' => 78800, 'status' => MasterStatus::Active->value]);
        $feederScale = PayScale::query()->create(['code' => 'L10', 'label' => 'Level-10', 'minimum_pay' => 56100, 'status' => MasterStatus::Active->value]);
        $this->fromPost = DepartmentPost::query()->create([
            'department_id' => $this->department->id, 'name' => 'Assistant Professor', 'class_level' => 'I',
            'pay_scale_id' => $feederScale->id, 'promotion_duration_years' => 5, 'retirement_age' => 62, 'status' => MasterStatus::Active->value,
        ]);
        $this->toPost = DepartmentPost::query()->create([
            'department_id' => $this->department->id, 'name' => 'Professor', 'class_level' => 'I',
            'pay_scale_id' => $scale->id, 'status' => MasterStatus::Active->value,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'cr_channel_count' => '3', // officers in the CR channel (2026-11-30)
            'declaration' => '1', // the preparer's declaration (2026-10-30)
            'dpc_year' => 2026,
            'promotion_to_post_id' => $this->toPost->id,
            'direct_recruitment_pct' => 0,
            'promotion_recruitment_pct' => 100,
            'promotion_sources' => [[
                'promotion_from_post_id' => $this->fromPost->id, 'promotion_percentage' => 100,
                'min_experience_years' => 5, 'cr_years' => 5, 'qualifying_total' => 25, 'qualification_ids' => $this->qualificationIds(),
            ]],
            'government_order_number' => 'GO/2026/HE/1',
            'effective_from' => '2026-01-01',
        ];
    }

    private function opened(): PreDpcProposal
    {
        $this->storePreDpc($this->ao, $this->payload(), $this->ah)->assertSessionHasNoErrors();

        return PreDpcProposal::query()->sole();
    }

    /**
     * The Department Admin opens the Pre-DPC and fills it in; nobody sees it until
     * it is allotted (2026-10-28).
     */
    private function filledByTheDepartmentAdmin(): PreDpcProposal
    {
        $this->actingAs($this->departmentAdmin)->post(route('department.allotments.pre-dpc.store'), [
            'dpc_year' => 2026, 'promotion_to_post_id' => $this->toPost->id,
        ])->assertRedirect(route('pre-dpc.edit', PreDpcProposal::query()->sole()));
        $proposal = PreDpcProposal::query()->sole();

        $this->put(route('pre-dpc.update', $proposal), $this->payload())
            ->assertRedirect(route('department.allotments.pre-dpc.edit', $proposal));

        return $proposal->fresh();
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function allotAs(PreDpcProposal $proposal, User $ao, User $ah, array $extra = []): TestResponse
    {
        return $this->actingAs($this->departmentAdmin)->signedAllot($proposal, ['ao_user_id' => $ao->id, 'ah_user_id' => $ah->id] + $extra);
    }

    // ------------------------------------------------------------ A1: opening

    public function test_the_department_admin_opens_fills_in_and_then_allots_a_pre_dpc(): void
    {
        $this->actingAs($this->departmentAdmin)->post(route('department.allotments.pre-dpc.store'), [
            'dpc_year' => 2026, 'promotion_to_post_id' => $this->toPost->id,
        ]);
        $proposal = PreDpcProposal::query()->sole();
        $this->assertSame(PreDpcStatus::Draft, $proposal->status);
        $this->assertSame($this->departmentAdmin->id, $proposal->prepared_by);
        $this->assertNull($proposal->currentAllotment, 'Nobody is allotted until the last step.');

        // Not complete yet: the last step waits.
        $this->allotAs($proposal, $this->ao, $this->ah)->assertSessionHasErrors('ao_user_id');
        $this->actingAs($this->ao)->get(route('pre-dpc.show', $proposal))->assertForbidden();

        // Filled in, then allotted.
        $this->actingAs($this->departmentAdmin)->put(route('pre-dpc.update', $proposal), $this->payload())
            ->assertRedirect(route('department.allotments.pre-dpc.edit', $proposal));
        $this->allotAs($proposal, $this->ao, $this->ah)->assertSessionHasNoErrors();

        $proposal->refresh();
        $this->assertSame([$this->ao->id, $this->ah->id], [$proposal->currentAllotment->ao_user_id, $proposal->currentAllotment->ah_user_id]);
        $this->assertSame($this->departmentAdmin->id, $proposal->currentAllotment->allotted_by);
        $this->assertDatabaseHas('activity_timelines', ['event' => 'proposal.allotted', 'causer_id' => $this->departmentAdmin->id]);
        // Allotted, but not yet sent (2026-12-15): still the Department Admin's alone.
        $this->actingAs($this->ao)->get(route('pre-dpc.show', $proposal))->assertForbidden();
        $this->actingAs($this->departmentAdmin)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1'])->assertSessionHasNoErrors();
        $this->actingAs($this->ao)->get(route('pre-dpc.show', $proposal))->assertOk();
    }

    /**
     * The department's own active officers, or one another department has
     * released, may be allotted (2026-10-29); an inactive account, one of the
     * Commission's, or another department's officer may not.
     */
    public function test_only_active_non_commission_officers_can_be_allotted(): void
    {
        $proposal = $this->filledByTheDepartmentAdmin();
        $inactiveAo = User::factory()->assignedTo($this->department, Role::AuthorizedOfficer)->inactive()->create();
        $member = User::factory()->create();
        $member->assignRole(Role::Member->value);

        foreach ([$inactiveAo, $member] as $ao) {
            $this->allotAs($proposal, $ao, $this->ah)->assertSessionHasErrors('ao_user_id');
        }
        $this->assertNull($proposal->fresh()->currentAllotment);

        // A department's Department Admin account is no officer to allot.
        $elsewhere = Department::query()->create(['code' => 'SE', 'name' => 'School Education Department', 'status' => 'registered']);
        $otherAdmin = User::factory()->assignedTo($elsewhere, Role::DepartmentAdmin)->create();
        $this->allotAs($proposal, $otherAdmin, $this->ah)->assertSessionHasErrors('ao_user_id');

        // Any other officer is (2026-12-08): one posted to another department before, or to none.
        $foreignAo = User::factory()->assignedTo($elsewhere, Role::AuthorizedOfficer)->create();
        $this->allotAs($proposal, $foreignAo, $this->ah)->assertSessionHasNoErrors();
        $this->assertSame($elsewhere->id, $foreignAo->fresh()->department_id, 'Posted nowhere by the allotment.');
    }

    /**
     * One officer is never both the AO and the AH of a proposal (Phase 0,
     * 2026-10-27) — refused by the form and by the service behind it.
     */
    public function test_the_same_officer_cannot_be_both_ao_and_ah(): void
    {
        $proposal = $this->filledByTheDepartmentAdmin();
        $this->allotAs($proposal, $this->ao, $this->ao)->assertSessionHasErrors(['ah_user_id' => __('allotments.errors.same_officer')]);

        $this->expectException(AllotmentRefused::class);
        app(ProposalAllotmentService::class)->allot($proposal, $this->ao, $this->ao, $this->departmentAdmin, 'x');
    }

    public function test_the_department_admin_cannot_reach_another_departments_proposal(): void
    {
        $proposal = $this->opened();
        $elsewhere = Department::query()->create(['code' => 'SE', 'name' => 'School Education Department', 'status' => 'registered']);
        $foreignAdmin = User::factory()->assignedTo($elsewhere, Role::DepartmentAdmin)->create();

        $this->actingAs($foreignAdmin)->get(route('department.allotments.pre-dpc.edit', $proposal))->assertForbidden();
        $this->actingAs($foreignAdmin)->signedAllot($proposal, [
            'ao_user_id' => $this->otherAo->id, 'ah_user_id' => $this->ah->id, 'reason' => 'transfer',
        ])->assertForbidden();
        $this->actingAs($foreignAdmin)->get(route('department.allotments.index', ['view' => 'pre-dpc']))->assertOk()->assertDontSee($proposal->pre_dpc_number);
    }

    /**
     * The Department Admin builds the whole Pre-DPC (2026-10-28) but never signs:
     * submitting is the allotted AO's, approving the allotted AH's.
     */
    /**
     * 2026-12-08: the Department Admin builds the whole Pre-DPC and sends it to the
     * allotted AO with an eSign, but never accepts it; the AO no longer edits it.
     */
    public function test_the_department_admin_fills_in_and_sends_the_pre_dpc_but_never_accepts_it(): void
    {
        $proposal = $this->opened();

        $this->actingAs($this->ao)->get(route('pre-dpc.edit', $proposal))->assertForbidden();
        $this->actingAs($this->ao)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1']);
        $this->assertSame(PreDpcStatus::Draft, $proposal->fresh()->status, 'The AO does not send.');

        $this->actingAs($this->departmentAdmin)->get(route('pre-dpc.show', $proposal))->assertOk();
        $this->get(route('pre-dpc.edit', $proposal))->assertOk();
        $this->post(route('pre-dpc.submit', $proposal), ['declaration' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(PreDpcStatus::Submitted, $proposal->fresh()->status);

        $this->post(route('pre-dpc.approve', $proposal))->assertSessionHasErrors('workflow');
        $this->get(route('pre-dpc.edit', $proposal))->assertRedirect(route('pre-dpc.show', $proposal));
        $this->assertSame(PreDpcStatus::Submitted, $proposal->fresh()->status);

        // Another department's Department Admin sees nothing of it.
        $elsewhere = Department::query()->create(['code' => 'OTH', 'name' => 'Other Department', 'status' => 'registered']);
        $foreignAdmin = User::factory()->assignedTo($elsewhere, Role::DepartmentAdmin)->create();
        $this->actingAs($foreignAdmin)->get(route('pre-dpc.show', $proposal))->assertForbidden();
    }

    // --------------------------------------------- A3: only the allotted see

    public function test_only_the_allotted_ao_sees_and_accepts_what_the_department_admin_sent(): void
    {
        $proposal = $this->opened();

        // The other officers of the same department do not see it at all.
        $this->actingAs($this->otherAo)->get(route('pre-dpc.index'))->assertOk()->assertDontSee($proposal->pre_dpc_number);
        $this->actingAs($this->otherAo)->get(route('pre-dpc.show', $proposal))->assertForbidden();
        $this->assertAhShutOut($this->otherAh, $proposal);
        $this->actingAs($this->otherAo)->get(route('pre-dpc.edit', $proposal))->assertForbidden();
        $this->actingAs($this->otherAo)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1'])->assertForbidden();

        // Nor does the allotted AO, until it is sent (2026-12-15).
        $this->actingAs($this->ao)->get(route('pre-dpc.index'))->assertOk()->assertDontSee($proposal->pre_dpc_number);
        $this->actingAs($this->departmentAdmin)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1'])->assertSessionHasNoErrors();
        $this->actingAs($this->ao)->get(route('pre-dpc.index'))->assertSee($proposal->pre_dpc_number);
        $this->actingAs($this->otherAo)->get(route('pre-dpc.index'))->assertOk()->assertDontSee($proposal->pre_dpc_number);
        $this->assertAhShutOut($this->otherAh, $proposal);
        // Nor its own allotted AH: no Pre-DPC access at all (2026-12-16).
        $this->assertAhShutOut($this->ah, $proposal);

        $this->actingAs($this->otherAo)->post(route('pre-dpc.approve', $proposal))->assertForbidden();
        $this->actingAs($this->otherAh)->post(route('pre-dpc.approve', $proposal))->assertForbidden();
        // The allotted AH no longer approves a Pre-DPC (2026-12-08): only the DPC.
        $this->actingAs($this->ah)->post(route('pre-dpc.approve', $proposal))->assertForbidden();
        $this->assertSame(PreDpcStatus::Submitted, $proposal->fresh()->status);

        $this->agreePreDpc($proposal, $this->ao);
        $this->actingAs($this->ao)->post(route('pre-dpc.approve', $proposal))->assertSessionHasNoErrors();
        $this->assertSame(PreDpcStatus::Approved, $proposal->fresh()->status);
    }

    public function test_the_ahs_dashboard_counts_only_what_is_allotted_to_them(): void
    {
        $proposal = $this->opened();
        $this->raiseFromApproved($proposal);
        DpcProposal::query()->sole()->forceFill(['status' => 'submitted'])->save();

        $awaiting = fn (User $user): int => (int) collect(app(DashboardSummaryService::class)->for($user))
            ->flatMap(fn (array $group): array => $group['cards'])
            ->firstWhere('label', 'Awaiting your approval')['value'];

        $this->assertSame(1, $awaiting($this->ah));
        $this->assertSame(0, $awaiting($this->otherAh));
    }

    // ----------------------------------------- A4: nobody works unallotted

    public function test_a_proposal_with_no_allotment_waits_for_the_department_admin(): void
    {
        $proposal = $this->opened();
        ProposalAllotment::query()->toBase()->delete(); // as a proposal from before allotment existed

        foreach ([$this->ao, $this->ah, $this->otherAo] as $officer) {
            $this->actingAs($officer)->get(route('pre-dpc.show', $proposal))->assertForbidden();
        }

        $this->actingAs($this->departmentAdmin)->get(route('department.allotments.index', ['view' => 'pre-dpc']))
            ->assertOk()->assertSee('data-allotment-pending', false);

        // Allotting it needs no reason: there is nothing to replace.
        $this->actingAs($this->departmentAdmin)->signedAllot($proposal, [
            'ao_user_id' => $this->ao->id, 'ah_user_id' => $this->ah->id,
        ])->assertRedirect(route('pre-dpc.send', $proposal).'#pre-dpc-declaration'); // on to its send (2026-12-14)
        // The AO reads it once it is sent (2026-12-15).
        $this->actingAs($this->ao)->get(route('pre-dpc.show', $proposal))->assertForbidden();
        $this->actingAs($this->departmentAdmin)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1'])->assertSessionHasNoErrors();
        $this->actingAs($this->ao)->get(route('pre-dpc.show', $proposal))->assertOk();
    }

    // ------------------------------------------------ A5: reassignment

    public function test_reassignment_needs_a_reason_moves_the_work_and_keeps_the_history(): void
    {
        $proposal = $this->opened();

        $this->actingAs($this->departmentAdmin)->signedAllot($proposal, [
            'ao_user_id' => $this->otherAo->id, 'ah_user_id' => $this->ah->id,
        ])->assertSessionHasErrors('ao_user_id');
        $this->assertSame($this->ao->id, $proposal->fresh()->currentAllotment->ao_user_id, 'Refused without a reason.');

        $this->actingAs($this->departmentAdmin)->signedAllot($proposal, [
            'ao_user_id' => $this->otherAo->id, 'ah_user_id' => $this->otherAh->id, 'reason' => 'transfer',
        ])->assertRedirect(route('pre-dpc.send', $proposal).'#pre-dpc-declaration');

        // The work moves at once; neither reads it before it is sent (2026-12-15).
        $this->actingAs($this->ao)->get(route('pre-dpc.show', $proposal))->assertForbidden();
        $this->actingAs($this->otherAo)->get(route('pre-dpc.show', $proposal))->assertForbidden();

        // Nothing is rewritten: the first allotment is ended, not changed.
        $rows = ProposalAllotment::query()->where('pre_dpc_proposal_id', $proposal->id)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertNotNull($rows[0]->ended_at);
        $this->assertSame($this->departmentAdmin->id, $rows[0]->ended_by);
        $this->assertSame([$this->ao->id, $this->ah->id], [$rows[0]->ao_user_id, $rows[0]->ah_user_id]);
        $this->assertNull($rows[1]->ended_at);
        $this->assertSame('transfer', $rows[1]->reason);
        $this->assertDatabaseHas('activity_timelines', ['event' => 'proposal.reallotted', 'causer_id' => $this->departmentAdmin->id]);

        // The order and the declaration go with it (MoM of 2026-10-29); a Pre-DPC being
        // prepared has no eSign of its own (2026-12-14) — the send signs it, naming them.
        $this->assertSame('assignment-order.pdf', $rows[1]->order_name);
        $this->assertNotNull($rows[1]->declaration_accepted_at);
        $this->assertFalse(Signature::query()->where('signable_type', $rows[1]->getMorphClass())->where('signable_id', $rows[1]->id)->exists());
        $this->actingAs($this->departmentAdmin)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1'])->assertSessionHasNoErrors();
        $sent = Signature::query()->where('signable_type', $proposal->getMorphClass())->where('signable_id', $proposal->id)->where('user_id', $this->departmentAdmin->id)->latest('id')->firstOrFail();
        $signed = (string) Storage::disk($sent->signed_disk)->get($sent->signed_path);
        $this->assertStringContainsString('Allotted:', $signed);
        $this->assertStringContainsString((string) $this->otherAo->email, $signed);
        $this->assertStringContainsString((string) $this->otherAh->email, $signed);
        $this->assertStringContainsString((string) $rows[1]->order_sha256, $signed);
        $this->actingAs($this->otherAo)->get(route('pre-dpc.show', $proposal))->assertOk();
        $this->actingAs($this->ao)->get(route('pre-dpc.show', $proposal))->assertForbidden();
        $this->actingAs($this->departmentAdmin);

        $this->actingAs($this->departmentAdmin)->get(route('department.allotments.pre-dpc.history', $proposal))
            ->assertOk()->assertSee('Allotted AO')->assertSee('Other AO')->assertSee(__('allotments.reasons.transfer'))->assertSee('assignment-order.pdf');
        $this->get(route('department.allotments.order', $rows[1]))->assertOk();
    }

    /**
     * The unsigned allotment is judged under the send's row lock (2026-12-14): once
     * the Pre-DPC has been sent, one asked for without an eSign is refused and nothing
     * changes, so no allotment after a send goes unsigned.
     */
    public function test_an_unsigned_allotment_is_refused_once_the_pre_dpc_has_been_sent(): void
    {
        $proposal = $this->opened();
        $this->actingAs($this->departmentAdmin)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('submitted', $proposal->fresh()->status->value);
        $before = ProposalAllotment::query()->count();
        $order = ['disk' => 'local', 'path' => 'allotment-orders/x.pdf', 'name' => 'x.pdf', 'sha256' => str_repeat('a', 64)];

        try {
            app(ProposalAllotmentService::class)->allot($proposal, $this->otherAo, $this->ah, $this->departmentAdmin, 'transfer', $order, sign: false);
            $this->fail('An unsigned allotment of a sent Pre-DPC was accepted.');
        } catch (AllotmentRefused $e) {
            $this->assertSame(__('allotments.errors.sent_meanwhile'), $e->getMessage());
        }

        $this->assertSame($before, ProposalAllotment::query()->count());
        $this->assertSame($this->ao->id, $proposal->fresh()->currentAllotment->ao_user_id);
    }

    /**
     * A Pre-DPC being prepared is allotted with its order and declaration and no eSign
     * (2026-12-14): the Department Admin signs once, sending it. Once it is sent, a
     * reassignment is eSigned as before, and an eSign in another name allots nothing
     * and keeps no order (MoM of 2026-10-29).
     */
    public function test_an_allotment_needs_its_order_and_declaration_and_an_esign_only_once_sent(): void
    {
        $proposal = $this->opened();
        Storage::fake((string) config('dpc.documents.disk', 'local'));

        // Being prepared: the order and the declaration, no consent to an eSign.
        $this->actingAs($this->departmentAdmin)->put(route('department.allotments.pre-dpc.update', $proposal), [
            'ao_user_id' => $this->otherAo->id, 'ah_user_id' => $this->ah->id, 'reason' => 'transfer',
        ])->assertSessionHasErrors(['order', 'declaration'])->assertSessionDoesntHaveErrors('consent');

        $this->get(route('department.allotments.pre-dpc.edit', $proposal))->assertOk()
            ->assertSee(config('dpc.declarations.allotment.hi'))->assertSee(config('dpc.declarations.allotment.en'))
            ->assertSee(__('allotments.reasons.official_permission'))
            ->assertDontSee('name="consent"', false)->assertSee('id="allotment-signed-with-send"', false)
            ->assertSee(__('allotments.save_go_to_send'));

        // Sent: a reassignment asks for the eSign, and one in another name allots nothing.
        $this->post(route('pre-dpc.submit', $proposal), ['declaration' => '1'])->assertSessionHasNoErrors();
        $this->get(route('department.allotments.pre-dpc.edit', $proposal))->assertOk()
            ->assertSee('name="consent"', false)->assertDontSee('id="allotment-signed-with-send"', false);
        $this->put(route('department.allotments.pre-dpc.update', $proposal), [
            'ao_user_id' => $this->otherAo->id, 'ah_user_id' => $this->ah->id, 'reason' => 'transfer',
        ])->assertSessionHasErrors(['order', 'declaration', 'consent']);

        $response = $this->put(route('department.allotments.pre-dpc.update', $proposal), [
            'ao_user_id' => $this->otherAo->id, 'ah_user_id' => $this->ah->id, 'reason' => 'transfer',
            'order' => UploadedFile::fake()->create('order.pdf', 20, 'application/pdf'), 'declaration' => '1', 'consent' => '1',
        ]);
        $this->assertStringContainsString('/esign/simulator', (string) $response->headers->get('Location'));
        $this->throughEsign($response, 'Somebody Else')->assertSessionHasErrors('ao_user_id');

        $this->assertSame($this->ao->id, $proposal->fresh()->currentAllotment->ao_user_id, 'Nothing was allotted.');
        $this->assertSame([], Storage::disk((string) config('dpc.documents.disk', 'local'))->allFiles('private/allotment-orders'));
    }

    public function test_an_allotment_is_never_edited_or_deleted(): void
    {
        $allotment = $this->opened()->currentAllotment;

        $this->expectException(\LogicException::class);
        $allotment->forceFill(['ao_user_id' => $this->otherAo->id])->save();
    }

    public function test_the_same_allotment_again_is_refused(): void
    {
        $proposal = $this->opened();

        $this->expectException(AllotmentRefused::class);
        app(ProposalAllotmentService::class)->allot($proposal, $this->ao, $this->ah, $this->departmentAdmin, 'again');
    }

    // ------------------------------------------- A2: DPC follows its Pre-DPC

    private function raiseFromApproved(PreDpcProposal $proposal): DpcProposal
    {
        $this->actingAs($this->departmentAdmin)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1']);
        $this->agreePreDpc($proposal, $this->ao);
        $this->actingAs($this->ao)->post(route('pre-dpc.approve', $proposal));

        $this->actingAs($this->ao)->post(route('dpc-proposals.store'), $this->dpcStorePayload($proposal->fresh(), [
            'promotion_from_post_id' => $this->fromPost->id,
        ]))->assertSessionHasNoErrors();

        return DpcProposal::query()->sole();
    }

    public function test_a_dpc_inherits_its_pre_dpc_allotment_and_is_reassigned_on_its_own(): void
    {
        $proposal = $this->opened();

        // Only the allotted AO may raise a DPC from it.
        $this->actingAs($this->departmentAdmin)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1']);
        $this->agreePreDpc($proposal, $this->ao);
        $this->actingAs($this->ao)->post(route('pre-dpc.approve', $proposal));
        // Refused at the choice of the Pre-DPC: it is not allotted to them (2026-12-08).
        $this->actingAs($this->otherAo)->post(route('dpc-proposals.store'), $this->dpcStorePayload($proposal->fresh(), [
            'promotion_from_post_id' => $this->fromPost->id,
        ]))->assertSessionHasErrors('pre_dpc_proposal_id');
        $this->assertSame(0, DpcProposal::query()->count());

        $this->actingAs($this->ao)->post(route('dpc-proposals.store'), $this->dpcStorePayload($proposal->fresh(), [
            'promotion_from_post_id' => $this->fromPost->id,
        ]));
        $dpc = DpcProposal::query()->sole();
        $this->assertSame([$this->ao->id, $this->ah->id], [$dpc->currentAllotment->ao_user_id, $dpc->currentAllotment->ah_user_id]);

        $this->actingAs($this->departmentAdmin)->signedAllot($dpc, [
            'ao_user_id' => $this->otherAo->id, 'ah_user_id' => $this->otherAh->id, 'reason' => 'official_permission',
        ])->assertRedirect(route('department.allotments.index'));

        $this->assertSame($this->otherAo->id, $dpc->fresh()->currentAllotment->ao_user_id);
        $this->assertSame($this->ao->id, $proposal->fresh()->currentAllotment->ao_user_id, 'The Pre-DPC keeps its own allotment.');
        $this->actingAs($this->ao)->get(route('dpc-proposals.show', $dpc))->assertForbidden();
        $this->actingAs($this->otherAo)->get(route('dpc-proposals.show', $dpc))->assertOk();
    }

    /**
     * An officer of another department's DPCs is allotted here too, at the same
     * time and in another role, and posted nowhere (business decision, 2026-12-08).
     */
    public function test_another_departments_officer_is_allotted_here_too_and_works_on_both(): void
    {
        $proposal = $this->opened();
        $this->actingAs($this->departmentAdmin)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1']);
        $this->agreePreDpc($proposal, $this->ao);
        $this->actingAs($this->ao)->post(route('pre-dpc.approve', $proposal));
        $this->actingAs($this->ao)->post(route('dpc-proposals.store'), $this->dpcStorePayload($proposal->fresh(), [
            'promotion_from_post_id' => $this->fromPost->id,
        ]));
        $dpc = DpcProposal::query()->sole();

        // The AH of a Pre-DPC of another department, still in progress there.
        $other = Department::query()->create(['code' => 'PW', 'name' => 'Public Works', 'status' => 'registered']);
        $officer = User::factory()->create(['name' => 'Shared Officer']);
        $this->allotInDepartment($officer, $other, Role::AdministrativeHead);

        $this->actingAs($this->departmentAdmin)->getJson(route('department.officers.lookup', ['email' => $officer->email]))
            ->assertOk()->assertJson(['found' => true, 'id' => $officer->id]);
        $this->signedAllot($dpc, [
            'ao_user_id' => $officer->id, 'ah_user_id' => $this->ah->id, 'reason' => 'official_permission',
        ])->assertSessionHasNoErrors()->assertRedirect(route('department.allotments.index'));

        $officer = $officer->fresh();
        $this->assertSame(0, $officer->assignments()->count(), 'Posted nowhere.');
        $this->assertEqualsCanonicalizing([Role::AuthorizedOfficer->value, Role::AdministrativeHead->value], $officer->grantedRoleNames());
        $this->assertEqualsCanonicalizing([$this->department->id, $other->id], app(ProposalAllotmentService::class)->departmentIdsOf($officer));
        $this->assertSame($officer->id, $dpc->fresh()->currentAllotment->ao_user_id);

        $this->actingAs($officer)->post(route('acting-as'), ['role' => Role::AuthorizedOfficer->value]);
        $this->get(route('dpc-proposals.show', $dpc))->assertOk();
        $this->get(route('dpc-proposals.index'))->assertOk()->assertSee((string) $dpc->dpc_id);
        $this->actingAs($this->ao)->get(route('dpc-proposals.show', $dpc))->assertForbidden();
    }

    /**
     * Every DPC screen reached by the proposal alone refuses an officer it is not
     * allotted to — a missed raw role check anywhere would show up here.
     */
    public function test_every_dpc_screen_refuses_an_officer_it_is_not_allotted_to(): void
    {
        $dpc = $this->raiseFromApproved($this->opened());

        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RouteDefinition $route): bool => str_starts_with((string) $route->getName(), 'dpc-proposals.')
                && in_array('GET', $route->methods(), true)
                && $route->parameterNames() === ['dpcProposal']);

        $this->assertGreaterThan(10, $routes->count());

        foreach ($routes as $route) {
            $url = route((string) $route->getName(), $dpc);

            foreach ([$this->otherAo, $this->otherAh] as $officer) {
                $status = $this->actingAs($officer)->get($url)->status();
                $this->assertContains($status, [403, 404], "{$route->getName()} answered {$status} to a non-allotted officer.");
            }
        }
    }

    // ------------------------------------------------------- notifications

    public function test_notifications_go_to_the_allotted_officers_only(): void
    {
        $proposal = $this->opened();
        Event::fake([WorkflowTransitioned::class]);

        // Sent by the Department Admin to the allotted AO (2026-12-08), and to no other AO.
        $this->actingAs($this->departmentAdmin)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1']);

        Event::assertDispatched(WorkflowTransitioned::class, fn (WorkflowTransitioned $event): bool => $event->event === 'submit'
            && $event->notifyUserIds === [$this->ao->id]
            && ! in_array(Role::AuthorizedOfficer->value, $event->notifyRoles, true));
    }

    // ------------------------- 2026-12-15: a Pre-DPC reaches its officers when sent

    /** What an AO or AH reaches of the Pre-DPC and its department, read every way. */
    private function assertReaches(User $officer, PreDpcProposal $proposal, bool $expected): void
    {
        $allotments = app(ProposalAllotmentService::class);
        $proposal = $proposal->fresh();
        $index = $this->actingAs($officer)->get(route('pre-dpc.index'))->assertOk();
        $expected ? $index->assertSee($proposal->pre_dpc_number) : $index->assertDontSee($proposal->pre_dpc_number);
        $this->get(route('pre-dpc.show', $proposal))->assertStatus($expected ? 200 : 403);
        $this->assertSame($expected, Gate::forUser($officer)->allows('view', $proposal));
        $this->assertSame($expected ? [$this->department->id] : [], $allotments->departmentIdsOf($officer->fresh()));
        $this->assertSame($expected, $allotments->isAllottedInDepartment($officer->fresh(), $this->department->id));
        // Vacancy Management: the department's screens open through the allotment.
        $this->get(route('vacancy-management.index'))->assertStatus($expected ? 200 : 403);
    }

    /**
     * The Administrative Head reaches no Pre-DPC (business decision, 2026-12-16): no
     * list, no page, no direct URL, no dashboard card, no Vacancy Management screen.
     */
    private function assertAhShutOut(User $ah, PreDpcProposal $proposal): void
    {
        $proposal = $proposal->fresh();
        $this->actingAs($ah)->get(route('pre-dpc.index'))->assertForbidden();
        $this->get(route('pre-dpc.show', $proposal))->assertForbidden();
        $this->get(route('pre-dpc.rules-document', $proposal))->assertForbidden();
        $this->get(route('vacancy-management.index'))->assertForbidden();
        $this->assertFalse(Gate::forUser($ah)->allows('view', $proposal));
        $this->assertNull(collect(app(DashboardSummaryService::class)->for($ah))
            ->flatMap(fn (array $group): array => $group['cards'])
            ->firstWhere('label', 'Pre-DPC in preparation'));
        $this->get(route('dashboard'))->assertOk()->assertDontSee('href="'.route('pre-dpc.index').'"', false);
    }

    private function preparationCount(User $officer): int
    {
        return (int) collect(app(DashboardSummaryService::class)->for($officer))
            ->flatMap(fn (array $group): array => $group['cards'])
            ->firstWhere('label', 'Pre-DPC in preparation')['value'];
    }

    /**
     * Before its first send a Pre-DPC is the Department Admin's alone: its allotted
     * AO and AH do not see it — list, page, dashboard — nor reach its department
     * through it, while the Department Admin edits and allots it as before.
     */
    public function test_an_unsent_pre_dpc_is_the_department_admins_alone(): void
    {
        $proposal = $this->opened();
        $this->assertNotNull($proposal->currentAllotment, 'Allotted, and still not theirs.');

        $this->assertReaches($this->ao, $proposal, false);
        $this->actingAs($this->ao)->get(route('pre-dpc.edit', $proposal))->assertForbidden();
        $this->actingAs($this->ao)->get(route('pre-dpc.rules-document', $proposal))->assertForbidden();
        $this->assertSame(0, $this->preparationCount($this->ao));
        $this->assertAhShutOut($this->ah, $proposal);
        foreach ([$this->ao, $this->ah] as $officer) {
            // No circulation reaches them either: those are a DPC's.
            $this->actingAs($officer)->get(route('dpc-circulations.index'))->assertOk()->assertDontSee($proposal->pre_dpc_number);
        }
        $this->assertFalse(app(ProposalAllotmentService::class)->isAllotted($this->ao, $proposal, Role::AuthorizedOfficer));

        // The Department Admin's draft: read, edited, reallotted.
        $this->actingAs($this->departmentAdmin)->get(route('pre-dpc.show', $proposal))->assertOk();
        $this->actingAs($this->departmentAdmin)->get(route('pre-dpc.edit', $proposal))->assertOk();
        $this->actingAs($this->departmentAdmin)->put(route('pre-dpc.update', $proposal), $this->payload())->assertSessionHasNoErrors();
        $this->actingAs($this->departmentAdmin)->signedAllot($proposal, [
            'ao_user_id' => $this->otherAo->id, 'ah_user_id' => $this->ah->id, 'reason' => 'transfer',
        ])->assertSessionHasNoErrors();
        $this->assertSame($this->otherAo->id, $proposal->fresh()->currentAllotment->ao_user_id);
        $this->flushSession(); // the allotment's flash names the Pre-DPC on the next page
        $this->assertReaches($this->otherAo, $proposal, false);
    }

    /** The first send opens it to the allotted AO — and to no one else; never the AH (2026-12-16). */
    public function test_the_first_send_opens_it_to_its_allotted_officers(): void
    {
        $proposal = $this->opened();
        $this->actingAs($this->departmentAdmin)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1'])->assertSessionHasNoErrors();
        $this->assertNotNull($proposal->fresh()->submitted_at);

        $this->assertReaches($this->ao, $proposal, true);
        $this->assertSame(1, $this->preparationCount($this->ao));
        $this->assertAhShutOut($this->ah, $proposal);
        foreach ([$this->otherAo, $this->otherAh] as $officer) {
            $this->actingAs($officer)->get(route('pre-dpc.show', $proposal))->assertForbidden();
        }
    }

    /**
     * Sent back, it stays theirs to read and not to change; cancelled after that, still
     * read — while one cancelled before it was ever sent never was theirs.
     */
    public function test_a_returned_pre_dpc_stays_read_only_with_its_officers(): void
    {
        $proposal = $this->opened();
        $this->actingAs($this->departmentAdmin)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1'])->assertSessionHasNoErrors();
        $this->actingAs($this->ao)->post(route('pre-dpc.return', $proposal), ['return_remarks' => 'Correct the order date.'])->assertSessionHasNoErrors();
        $this->assertSame(PreDpcStatus::Returned, $proposal->fresh()->status);
        $this->assertNotNull($proposal->fresh()->submitted_at, 'A return keeps the send on record.');

        $this->assertReaches($this->ao, $proposal, true);
        $this->assertAhShutOut($this->ah, $proposal);
        foreach ([$this->ao, $this->ah] as $officer) {
            if ($officer->is($this->ao)) {
                $this->actingAs($officer)->get(route('pre-dpc.show', $proposal))->assertDontSee(route('pre-dpc.edit', $proposal), false);
            }
            $this->actingAs($officer)->get(route('pre-dpc.edit', $proposal))->assertForbidden();
            $this->actingAs($officer)->put(route('pre-dpc.update', $proposal), $this->payload())->assertForbidden();
            $this->actingAs($officer)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1']);
            $this->assertSame(PreDpcStatus::Returned, $proposal->fresh()->status, 'Only the Department Admin sends.');
        }
        $this->actingAs($this->departmentAdmin)->get(route('pre-dpc.edit', $proposal))->assertOk();

        $this->actingAs($this->departmentAdmin)->post(route('pre-dpc.cancel', $proposal))->assertSessionHasNoErrors();
        $this->assertSame(PreDpcStatus::Cancelled, $proposal->fresh()->status);
        $this->actingAs($this->ao)->get(route('pre-dpc.show', $proposal))->assertOk();
    }

    /**
     * An amendment is a new, unsent draft: hidden from the officers until sent, while
     * the approved version it amends stays with them, and so does the department.
     */
    public function test_an_amendments_unsent_draft_is_hidden_but_the_approved_version_is_not(): void
    {
        $proposal = $this->opened();
        $this->actingAs($this->departmentAdmin)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1'])->assertSessionHasNoErrors();
        $this->agreePreDpc($proposal, $this->ao);
        $this->actingAs($this->ao)->post(route('pre-dpc.approve', $proposal))->assertSessionHasNoErrors();
        $this->requestPreDpcCorrection($proposal, $this->ao);
        $this->actingAs($this->departmentAdmin)->post(route('pre-dpc.amend', $proposal))->assertRedirect();

        $amendment = PreDpcProposal::query()->where('parent_version_id', $proposal->id)->sole();
        $this->assertNull($amendment->submitted_at, 'An amendment starts unsent.');
        $this->assertSame($this->ao->id, $amendment->currentAllotment?->ao_user_id, 'It keeps the allotment (A2).');

        $this->actingAs($this->ao)->get(route('pre-dpc.index'))->assertOk()
            ->assertSee($proposal->pre_dpc_number)->assertDontSee($amendment->pre_dpc_number);
        $this->actingAs($this->ao)->get(route('pre-dpc.show', $amendment))->assertForbidden();
        $this->actingAs($this->ao)->get(route('pre-dpc.show', $proposal))->assertOk();
        $this->assertAhShutOut($this->ah, $proposal);
        $this->assertAhShutOut($this->ah, $amendment);
        foreach ([$this->ao, $this->ah] as $officer) {
            $this->assertSame([$this->department->id], app(ProposalAllotmentService::class)->departmentIdsOf($officer->fresh()));
        }
        $this->assertSame(0, $this->preparationCount($this->ao));
        $this->actingAs($this->departmentAdmin)->get(route('pre-dpc.edit', $amendment))->assertOk();

        // The approved version still raises the DPC.
        $this->raiseFromApproved($proposal->fresh());
        $this->assertSame(1, DpcProposal::query()->count());
    }

    /**
     * Nothing about an unsent Pre-DPC is sent to its officers: cancelling one before
     * its first send tells its AO nothing; cancelling one sent and returned does.
     */
    public function test_an_unsent_pre_dpc_notifies_its_officers_of_nothing(): void
    {
        $proposal = $this->opened();
        Event::fake([WorkflowTransitioned::class]);
        $this->actingAs($this->departmentAdmin)->post(route('pre-dpc.cancel', $proposal))->assertSessionHasNoErrors();
        Event::assertDispatched(WorkflowTransitioned::class, fn (WorkflowTransitioned $event): bool => $event->event === 'cancel'
            && ! in_array($this->ao->id, $event->notifyUserIds, true)
            && ! in_array(Role::AuthorizedOfficer->value, $event->notifyRoles, true));
        $this->assertSame([], app(ProposalAllotmentService::class)->recipientIds($proposal->fresh(), [Role::AuthorizedOfficer->value, Role::AdministrativeHead->value]));
    }

    public function test_a_returned_pre_dpc_cancelled_still_tells_its_ao(): void
    {
        $proposal = $this->opened();
        $this->actingAs($this->departmentAdmin)->post(route('pre-dpc.submit', $proposal), ['declaration' => '1'])->assertSessionHasNoErrors();
        $this->actingAs($this->ao)->post(route('pre-dpc.return', $proposal), ['return_remarks' => 'Wrong year.'])->assertSessionHasNoErrors();
        Event::fake([WorkflowTransitioned::class]);
        $this->actingAs($this->departmentAdmin)->post(route('pre-dpc.cancel', $proposal))->assertSessionHasNoErrors();
        Event::assertDispatched(WorkflowTransitioned::class, fn (WorkflowTransitioned $event): bool => $event->event === 'cancel'
            && $event->notifyUserIds === [$this->ao->id]);
    }
}
