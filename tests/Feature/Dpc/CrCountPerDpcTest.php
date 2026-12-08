<?php

declare(strict_types=1);

namespace Tests\Feature\Dpc;

use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Dpc\Services\EmployeeDetailsService;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\Master\Models\PromotionCrRule;
use App\Domain\Master\Models\PromotionCrRuleYear;
use App\Domain\Master\Services\PromotionCrRules;
use App\Domain\PreDpc\Models\PreDpcProposal;
use App\Enums\Role;
use Database\Seeders\LookupMasterSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RaisesDpcProposals;
use Tests\TestCase;

/**
 * How many CRs a DPC takes, and the qualifying total of their marks, are the
 * Department Admin's to state, on the Pre-DPC, for each feeder (business decisions,
 * 2026-12-08). The CGPSC Administrator's promotion rule keeps one line — the minimum
 * marks and what is mandatory — for every one of those years. The DPC fixes both
 * when it is raised, as it fixes the rule.
 */
class CrCountPerDpcTest extends TestCase
{
    use RaisesDpcProposals;
    use RefreshDatabase;

    private User $ao;

    private DepartmentPost $from;

    private DepartmentPost $to;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(LookupMasterSeeder::class);
        Storage::fake((string) config('dpc.documents.disk'));

        $department = Department::query()->create(['code' => 'HE', 'name' => 'Higher Education Department', 'status' => 'active']);
        $this->ao = User::factory()->assignedTo($department->id, Role::AuthorizedOfficer)->create();
        $this->from = DepartmentPost::query()->create(['department_id' => $department->id, 'name' => 'Under Secretary', 'class_level' => 'I', 'status' => 'active']);
        $this->to = DepartmentPost::query()->create(['department_id' => $department->id, 'name' => 'Deputy Secretary', 'class_level' => 'I', 'status' => 'active']);
    }

    /** A Class I → I rule as the CGPSC Administrator records it now: one line, no count, no qualifying total. */
    private function oneLineRule(): PromotionCrRule
    {
        return PromotionCrRule::query()->create([
            'to_class' => 'I', 'from_class' => 'I', 'effective_from_year' => 2000,
            'cr_years' => null, 'loyalty_years' => null, 'property_years' => null,
            'cr_min_marks' => 5, 'cr_mandatory' => true, 'loyalty_mandatory' => false, 'property_mandatory' => true,
            'qualifying_total' => null, 'qualifying_average' => null, 'tribal_bonus' => 0,
        ]);
    }

    /** The approved Pre-DPC, its feeder stating `$crYears` CRs and their qualifying total. */
    private function preDpcStating(?int $crYears, ?int $qualifyingTotal): PreDpcProposal
    {
        $preDpc = $this->sanctioningPreDpc($this->from, $this->to);
        $preDpc->promotionSources()->update(['cr_years' => $crYears, 'qualifying_total' => $qualifyingTotal]);
        $this->allot($preDpc, $this->ao);

        return $preDpc->fresh();
    }

    private function raise(PreDpcProposal $preDpc): TestResponse
    {
        return $this->actingAs($this->ao)->post(route('dpc-proposals.store'), $this->dpcStorePayload($preDpc, ['promotion_from_post_id' => $this->from->id]));
    }

    public function test_a_dpc_takes_the_cr_count_its_pre_dpc_states_with_the_rules_one_line_for_each_year(): void
    {
        $rule = $this->oneLineRule();
        $this->raise($this->preDpcStating(3, 15))->assertSessionHasNoErrors();

        $dpc = DpcProposal::query()->sole();
        $this->assertSame([3, 15, $rule->id], [$dpc->cr_years, $dpc->qualifying_total, $dpc->promotion_cr_rule_id]);

        $applied = app(PromotionCrRules::class)->ruleForProposal($dpc);
        $this->assertSame([$rule->id, 3, 3, 3], [$applied->id, $applied->cr_years, $applied->loyalty_years, $applied->property_years]);
        $this->assertSame([15, '5.00'], [$applied->qualifying_total, (string) $applied->qualifying_average], 'The DPC\'s qualifying total.');
        $this->assertSame([1, 2, 3], $applied->years->pluck('years_before')->all());
        foreach ($applied->years as $year) {
            $this->assertSame([5, true, false, true], [$year->cr_min_marks, $year->cr_mandatory, $year->loyalty_mandatory, $year->property_mandatory]);
        }
        $this->assertSame(3, app(EmployeeDetailsService::class)->crSlots($dpc), 'The CR window is the count the Pre-DPC stated.');

        // The rule itself is not touched.
        $this->assertTrue($rule->fresh()->isOneLine());
        $this->assertNull($rule->fresh()->qualifying_total);
        $this->assertSame(0, PromotionCrRuleYear::query()->where('promotion_cr_rule_id', $rule->id)->count());
    }

    public function test_the_count_is_fixed_on_the_dpc_when_it_is_raised(): void
    {
        $this->oneLineRule();
        $preDpc = $this->preDpcStating(4, 20);
        $this->raise($preDpc)->assertSessionHasNoErrors();

        // A later change to the Pre-DPC's figures does not reach a DPC already raised.
        $preDpc->promotionSources()->update(['cr_years' => 7, 'qualifying_total' => 40]);
        $dpc = DpcProposal::query()->sole();
        $this->assertSame([4, 20], [$dpc->fresh()->cr_years, $dpc->fresh()->qualifying_total]);
        $this->assertSame(20, app(PromotionCrRules::class)->ruleForProposal($dpc->fresh())->qualifying_total);
        $this->assertSame(4, app(EmployeeDetailsService::class)->crSlots($dpc->fresh()));
    }

    public function test_a_one_line_rule_refuses_a_dpc_whose_pre_dpc_states_no_count(): void
    {
        $this->oneLineRule();
        $this->raise($this->preDpcStating(null, 20))->assertSessionHasErrors();

        $this->assertSame(0, DpcProposal::query()->count());
    }

    public function test_a_rule_without_a_qualifying_total_refuses_a_dpc_whose_pre_dpc_states_none(): void
    {
        $this->oneLineRule();
        $this->raise($this->preDpcStating(5, null))->assertSessionHasErrors();

        $this->assertSame(0, DpcProposal::query()->count());
    }

    /**
     * A rule recorded before, with its own count, total and year-wise lines: a DPC
     * raised without them follows the rule's (as every DPC raised before 2026-12-08
     * does), and what the Pre-DPC states is the DPC's.
     */
    public function test_a_rule_recorded_before_keeps_its_count_and_total_unless_the_pre_dpc_states_them(): void
    {
        // The PPT's rules: five CR years, year-wise lines, a qualifying total of 35 for I → I.
        $this->raise($this->preDpcStating(null, null))->assertSessionHasNoErrors();
        $first = DpcProposal::query()->sole();
        $this->assertFalse($first->promotionCrRule->isOneLine());
        $this->assertSame([null, null], [$first->cr_years, $first->qualifying_total]);
        $this->assertSame(5, app(EmployeeDetailsService::class)->crSlots($first));
        $this->assertSame(35, app(PromotionCrRules::class)->ruleForProposal($first)->qualifying_total);

        $first->forceFill(['status' => 'cancelled'])->save();
        PreDpcProposal::query()->sole()->promotionSources()->update(['cr_years' => 3, 'qualifying_total' => 18]);
        $this->raise(PreDpcProposal::query()->sole())->assertSessionHasNoErrors();
        $second = DpcProposal::query()->latest('id')->first();
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame([3, 18], [$second->cr_years, $second->qualifying_total]);
        $this->assertSame(3, app(EmployeeDetailsService::class)->crSlots($second));
        $this->assertSame(18, app(PromotionCrRules::class)->ruleForProposal($second)->qualifying_total);
    }
}
