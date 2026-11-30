<?php

declare(strict_types=1);

namespace Tests\Feature\Proceeding;

use App\Domain\Authentication\Models\User;
use App\Domain\Cgpsc\Models\DpcAllotment;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Dpc\Services\DpcStageService;
use App\Domain\Proceeding\Services\CalculationGate;
use App\Domain\Proceeding\Services\CommitteeSittingService;
use App\Domain\Proceeding\Services\MemberViewService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Proceeding\Concerns\BuildsProceedings;
use Tests\TestCase;

/**
 * The committee members' view of an allotted DPC: every member sees it as soon as it is
 * allotted (MoM of 27 November 2026, point 11). Calculate is offered only at the
 * sitting, its day from its hour, and to the DPC Chairman alone.
 */
final class MemberViewModeTest extends TestCase
{
    use BuildsProceedings;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootProceeding();
        $this->officer(1, 'US1', $this->urCategoryId(), [2021 => 'क', 2022 => 'क', 2023 => 'क', 2024 => 'क', 2025 => 'क']);

        $this->member = User::factory()->create(['name' => 'Seated Member']);
        $this->seatAccountOnCommittee($this->proposal, $this->member);

        // Closed to the members again, as just allotted.
        DpcProposal::query()->whereKey($this->proposal->id)->update(['member_view_allotment_id' => null, 'member_view_enabled_at' => null, 'member_view_enabled_by' => null]);
        $this->proposal->refresh();
    }

    private function allotment(): DpcAllotment
    {
        return DpcAllotment::query()->where('dpc_proposal_id', $this->proposal->id)->current()->sole();
    }

    private function assertMemberSeesNothing(): void
    {
        $this->assertFalse(app(CommitteeSittingService::class)->isSeatedOn($this->proposal->fresh(), $this->member));
        $this->actingAs($this->member)->get(route('sitting.index'))->assertOk()->assertDontSee($this->proposal->dpc_code);
        $this->get(route('sitting.show', $this->proposal))->assertForbidden();
        $this->get(route('dpc-proposals.tabulation-chart', $this->proposal))->assertForbidden();
        $this->assertSame([], array_filter(app(DpcStageService::class)->pendingAt($this->member), fn (array $entry): bool => $entry['proposal']->id === $this->proposal->id));
    }

    /**
     * MoM of 27 November 2026, point 11: the members see the DPC as soon as it is
     * allotted. Nobody opens it to them, and nothing waits for days to pass.
     */
    public function test_the_members_see_the_dpc_as_soon_as_it_is_allotted(): void
    {
        $chairman = $this->allotment()->allotted_to;
        DB::table('dpc_allotments')->where('dpc_proposal_id', $this->proposal->id)->delete();
        $this->assertMemberSeesNothing();

        $this->allotForTest($this->proposal, User::query()->findOrFail($chairman), openToMembers: false);

        $this->assertTrue(app(MemberViewService::class)->isActive($this->proposal->fresh()));
        $this->assertTrue(app(CommitteeSittingService::class)->isSeatedOn($this->proposal->fresh(), $this->member));
        $this->actingAs($this->member)->get(route('sitting.index'))->assertOk()->assertSee($this->proposal->dpc_code);
        $this->get(route('sitting.show', $this->proposal))->assertOk();
        $this->get(route('dpc-proposals.tabulation-chart', $this->proposal))->assertOk();

        // The whole proposal, read-only, as the Secretary reads it (point 11) — and
        // nothing of it is theirs to change.
        $this->get(route('sitting.show', $this->proposal))->assertSee('id="sitting-proposal-link"', false);
        $this->get(route('dpc-proposals.show', $this->proposal))->assertOk()->assertSee($this->proposal->dpc_code);
        $this->get(route('dpc-proposals.edit', $this->proposal))->assertForbidden();
        $this->put(route('dpc-proposals.update', $this->proposal), [])->assertForbidden();
        $this->post(route('dpc-proposals.approve', $this->proposal))->assertForbidden();

        // Somebody on no committee of this DPC reads nothing of it.
        $this->actingAs(User::factory()->create())->get(route('dpc-proposals.show', $this->proposal))->assertForbidden();

        // The DPC Chairman has nothing to open.
        $this->actingAs($this->memberOne)->get(route('sitting.show', $this->proposal))->assertOk()
            ->assertDontSee('id="member-view"', false)->assertDontSee('id="activate-member-view"', false);
    }

    public function test_calculate_is_offered_only_at_the_sitting_and_to_the_dpc_chairman(): void
    {
        $this->openToMembers($this->proposal);
        $this->everyMemberAgrees($this->proposal);
        $gate = app(CalculationGate::class);
        $schedule = app(CommitteeSittingService::class)->schedule($this->proposal);
        $this->assertNotNull($schedule);

        // The day before: not yet.
        Carbon::setTestNow($schedule->scheduledFor()->copy()->subDay());
        $this->assertSame(__('dpc.calculation_gate.awaiting_sitting', ['when' => $schedule->scheduledFor()->format('d-m-Y H:i')]), $gate->refusal($this->proposal->fresh(), $this->memberOne));
        $this->actingAs($this->memberOne)->get(route('sitting.show', $this->proposal))->assertOk()->assertDontSee('id="committee-calculate"', false);

        // An hour before, on the day: not yet.
        Carbon::setTestNow($schedule->scheduledFor()->copy()->subHour());
        $this->assertNotNull($gate->refusal($this->proposal->fresh(), $this->memberOne));

        // From its hour: the DPC Chairman's alone.
        Carbon::setTestNow($schedule->scheduledFor()->copy()->addMinute());
        $this->assertNull($gate->refusal($this->proposal->fresh(), $this->memberOne));
        $this->get(route('sitting.show', $this->proposal))->assertOk()->assertSee('id="committee-calculate"', false);
        $this->assertSame(__('dpc.calculation_gate.only_dpc_chairman'), $gate->refusal($this->proposal->fresh(), $this->member));
        $this->actingAs($this->member)->get(route('sitting.show', $this->proposal))->assertOk()->assertDontSee('id="committee-calculate"', false);
    }
}
