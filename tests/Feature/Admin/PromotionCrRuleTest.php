<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Authentication\Models\User;
use App\Domain\Master\Models\ClassMaster;
use App\Domain\Master\Models\CrGradeValue;
use App\Domain\Master\Models\PromotionCrRule;
use App\Domain\Master\Models\PromotionCrRuleYear;
use App\Domain\Master\Services\PromotionCrRules;
use App\Enums\Role;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Class Master → a class → its promotion rules, and the Eligible CR Grades they use.
 */
class PromotionCrRuleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private ClassMaster $classOne;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create();
        $this->admin->assignRole(Role::Admin->value);
        $this->classOne = ClassMaster::query()->where('code', 'I')->firstOrFail();

        foreach ([9, 7, 5, 3, 1] as $value) {
            CrGradeValue::query()->create(['value' => $value, 'effective_from' => '2020-01-01']);
        }
    }

    /**
     * Class I to I: one line for every CR year (2026-12-08) — the DPC states how many.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function record(array $overrides = []): TestResponse
    {
        return $this->actingAs($this->admin)->post(route('admin.service-classes.promotion-rules.store', $this->classOne), array_replace_recursive([
            'from_class' => 'I',
            'effective_from_year' => '2026',
            'super_seat_grade' => '9',
            'tribal_bonus' => '1',
            'cr_min_marks' => '5',
            'cr_mandatory' => '1',
            'loyalty_mandatory' => '1',
            'property_mandatory' => '0',
        ], $overrides));
    }

    public function test_a_class_opens_its_promotion_rules_from_the_same_class_or_the_one_below(): void
    {
        $this->actingAs($this->admin)->get(route('admin.service-classes.index'))
            ->assertOk()
            ->assertSee(route('admin.service-classes.promotion-rules.index', $this->classOne), false);

        $this->actingAs($this->admin)->get(route('admin.service-classes.promotion-rules.index', $this->classOne))
            ->assertOk()
            ->assertSee(__('admin.promotion_rules.pair', ['from' => 'Class-I', 'to' => 'Class-I']))
            ->assertSee(__('admin.promotion_rules.pair', ['from' => 'Class-II', 'to' => 'Class-I']))
            ->assertDontSee(__('admin.promotion_rules.pair', ['from' => 'Class-III', 'to' => 'Class-I']));
    }

    public function test_the_old_cr_marks_screen_is_gone(): void
    {
        $this->assertFalse(Route::has('admin.dpc-rules.index'));
    }

    /**
     * 2026-12-08: the rule states no CR count — the Department Admin states it on each
     * Pre-DPC — and one line of requirements stands for every CR year.
     */
    public function test_a_rule_records_one_line_for_every_cr_year_and_no_count(): void
    {
        $this->actingAs($this->admin)->get(route('admin.service-classes.promotion-rules.create', [$this->classOne, 'from' => 'I', 'year' => 2026]))
            ->assertOk()
            ->assertSee('name="cr_min_marks"', false)
            // Not inside a .table-responsive, whose overflow hid the marks dropdown list (2026-12-09).
            ->assertSee('<div id="cr-line">', false)->assertDontSee('table-responsive', false)
            ->assertSee('name="cr_mandatory"', false)->assertSee('name="loyalty_mandatory"', false)->assertSee('name="property_mandatory"', false)
            ->assertDontSee('name="cr_years"', false)
            ->assertDontSee('name="qualifying_total"', false)
            ->assertDontSee('name="years[1][cr_min_marks]"', false)
            ->assertDontSee('id="property_years-derived"', false)
            ->assertSee('name="tribal_bonus"', false)
            ->assertSee('name="tribal_bonus_grades[]"', false);

        // A count or qualifying total posted by an old form is not taken: both are the DPC's.
        $this->record(['cr_years' => '5', 'qualifying_total' => '30', 'years' => [1 => ['cr_min_marks' => '7']]])
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.service-classes.promotion-rules.index', $this->classOne));

        $rule = PromotionCrRule::query()->with('years')->sole();
        $this->assertTrue($rule->isOneLine());
        $this->assertSame(['I', 'I', 2026, null], [$rule->to_class, $rule->from_class, $rule->effective_from_year, $rule->getAttributes()['cr_years']]);
        $this->assertSame([5, true, true, false], [$rule->cr_min_marks, $rule->cr_mandatory, $rule->loyalty_mandatory, $rule->property_mandatory]);
        $this->assertCount(0, $rule->years, 'No year-wise lines: the one line is every year\'s.');
        // The rest of the rule is as before.
        $this->assertSame(['year', true, null], [$rule->tribal_bonus_basis, $rule->tribal_bonus_skips_extremes, $rule->tribal_bonus_grades]);
        $this->assertSame([9, 1, null, null], [$rule->super_seat_grade, $rule->tribal_bonus, $rule->qualifying_total, $rule->qualifying_average]);

        $this->actingAs($this->admin)->get(route('admin.service-classes.promotion-rules.index', $this->classOne))
            ->assertOk()
            ->assertSee(__('admin.promotion_rules.in_force_now', ['year' => now()->year]), false)
            ->assertSee(__('admin.promotion_rules.counts_per_dpc'))
            ->assertSee(__('admin.promotion_rules.every_cr_year'))
            ->assertSee('data-one-line', false);
    }

    /** @return array<string, array{int}> */
    public static function crYearCounts(): array
    {
        return ['1 year' => [1], '3 years' => [3], '5 years' => [5], '7 years' => [7]];
    }

    /**
     * However many CRs the DPC takes, every one of those years asks the one line —
     * the same minimum marks, and the same mandatory CR, Integrity and IPR.
     */
    #[DataProvider('crYearCounts')]
    public function test_the_one_line_is_every_cr_year_the_dpc_takes(int $years): void
    {
        $this->record(['cr_min_marks' => '7', 'property_mandatory' => '1'])->assertSessionHasNoErrors();

        $rule = PromotionCrRule::query()->sole()->forDpc($years, 6 * $years);
        $this->assertSame([$years, $years, $years, $years], [$rule->cr_years, $rule->loyalty_years, $rule->property_years, $rule->span()]);
        // The DPC's qualifying total too (2026-12-08); the average is that total over its CRs.
        $this->assertSame([6 * $years, '6.00'], [$rule->qualifying_total, (string) $rule->qualifying_average]);
        $this->assertSame(range(1, $years), $rule->years->pluck('years_before')->all());
        foreach ($rule->years as $row) {
            $this->assertSame([7, true, true, true], [$row->cr_min_marks, $row->cr_mandatory, $row->loyalty_mandatory, $row->property_mandatory]);
        }
        $this->assertSame(range(2025, 2026 - $years), app(PromotionCrRules::class)->mandatoryPropertyYears($rule, 2026));
        $this->assertSame(0, PromotionCrRuleYear::query()->count(), 'Nothing is written: the years are read, not stored.');
        $this->assertTrue(PromotionCrRule::query()->sole()->isOneLine(), 'The stored rule is unchanged.');
        $this->assertNull(PromotionCrRule::query()->sole()->qualifying_total);
    }

    /**
     * A rule recorded before, with its own count and year-wise lines, is read as it
     * always was — and a DPC that states a count takes that count over the same lines.
     */
    public function test_a_rule_recorded_before_keeps_its_count_and_year_wise_lines(): void
    {
        $rule = PromotionCrRule::query()->create([
            'to_class' => 'I', 'from_class' => 'I', 'effective_from_year' => 2026, 'cr_years' => 5, 'loyalty_years' => 5, 'property_years' => 5,
            'qualifying_total' => 30, 'qualifying_average' => 6, 'tribal_bonus' => 0, 'recorded_by' => $this->admin->id,
        ]);
        for ($before = 1; $before <= 5; $before++) {
            $rule->years()->create(['years_before' => $before, 'cr_min_marks' => $before === 1 ? 7 : 5, 'cr_mandatory' => $before === 1, 'loyalty_mandatory' => true, 'property_mandatory' => true]);
        }
        $rule = $rule->fresh('years');

        $this->assertFalse($rule->isOneLine());
        $this->assertSame($rule, $rule->forDpc(null), 'A DPC raised before states no count: the rule\'s own.');
        $asFive = $rule->forDpc(5);
        $this->assertSame([5, 7, 5], [$asFive->cr_years, $asFive->years->firstWhere('years_before', 1)->cr_min_marks, $asFive->years->firstWhere('years_before', 5)->cr_min_marks]);

        $this->actingAs($this->admin)->get(route('admin.service-classes.promotion-rules.index', $this->classOne))->assertOk()
            ->assertSee(__('admin.promotion_rules.counts_value', ['cr' => 5, 'loyalty' => 5, 'property' => 5]))
            ->assertDontSee('data-one-line', false);

        // A new version starts from its first year's line.
        $html = $this->get(route('admin.service-classes.promotion-rules.create', [$this->classOne, 'from' => 'I', 'year' => 2027]))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<option value="7"\s+selected/', $html);
    }

    public function test_a_rule_applies_from_its_year_until_a_newer_one(): void
    {
        $this->record()->assertSessionHasNoErrors();
        $this->record(['effective_from_year' => '2028', 'cr_min_marks' => '7', 'tribal_bonus_skips_extremes' => '0'])->assertSessionHasNoErrors();

        $rules = app(PromotionCrRules::class);
        $this->assertNull($rules->ruleFor('I', 'I', 2025));
        $this->assertSame(5, $rules->ruleFor('I', 'I', 2027)?->cr_min_marks);
        $this->assertSame(7, $rules->ruleFor('I', 'I', 2030)?->cr_min_marks);
        $this->assertFalse($rules->ruleFor('I', 'I', 2030)?->tribal_bonus_skips_extremes, 'Unticked, every tribal year earns the bonus.');
        $this->assertNull($rules->ruleFor('I', 'II', 2027), 'Each promotion has its own rule.');
    }

    /**
     * 2026-11-18: a rule for a band of minimum experience. A DPC whose Pre-DPC asks at
     * most that experience is held to it; the narrowest band that covers it wins, and
     * otherwise the general rule.
     */
    public function test_a_rule_for_a_band_of_minimum_experience_is_chosen_by_the_dpcs_experience(): void
    {
        $this->record()->assertSessionHasNoErrors();
        $this->record(['max_experience_years' => '3', 'cr_min_marks' => '7', 'appointed_year_is_fit' => '1'])->assertSessionHasNoErrors();
        $this->record(['max_experience_years' => '5', 'cr_min_marks' => '9'])->assertSessionHasNoErrors();

        $rules = app(PromotionCrRules::class);
        $this->assertSame(5, $rules->ruleFor('I', 'I', 2027)?->cr_min_marks, 'No experience given: the general rule.');
        $this->assertSame(7, $rules->ruleFor('I', 'I', 2027, 36)?->cr_min_marks, 'Three years: the "up to 3" rule.');
        $this->assertSame(7, $rules->ruleFor('I', 'I', 2027, 18)?->cr_min_marks, 'Eighteen months is within "up to 3".');
        $this->assertSame(9, $rules->ruleFor('I', 'I', 2027, 48)?->cr_min_marks, 'Four years: the "up to 5" rule.');
        $this->assertSame(5, $rules->ruleFor('I', 'I', 2027, 84)?->cr_min_marks, 'Seven years: no band covers it, the general rule.');

        $banded = $rules->ruleFor('I', 'I', 2027, 36);
        $this->assertSame([3, true], [$banded->max_experience_years, $banded->appointed_year_is_fit]);

        // The screen shows every band in force, with what it asks.
        $this->actingAs($this->admin)->get(route('admin.service-classes.promotion-rules.index', $this->classOne))->assertOk()
            ->assertSee(__('admin.promotion_rules.band', ['years' => 3]))
            ->assertSee(__('admin.promotion_rules.band', ['years' => 5]))
            ->assertSee(__('admin.promotion_rules.band_general'))
            ->assertSee(__('admin.promotion_rules.appointed_fit'));
        $this->get(route('admin.service-classes.promotion-rules.create', $this->classOne))->assertOk()
            ->assertSee('name="max_experience_years"', false)->assertSee('name="appointed_year_is_fit"', false);
    }

    public function test_marks_come_from_the_eligible_grades_and_the_line_needs_them(): void
    {
        $this->record(['cr_min_marks' => '8'])->assertSessionHasErrors('cr_min_marks');
        $this->record(['cr_min_marks' => ''])->assertSessionHasErrors('cr_min_marks');
        $this->record(['from_class' => 'III'])->assertSessionHasErrors('from_class');

        // No grade is valid yet in 2018 (the rule-3.4 grades are valid from 2019).
        $this->record(['effective_from_year' => '2018'])->assertSessionHasErrors('effective_from_year');

        $this->assertSame(0, PromotionCrRule::query()->count());
    }

    /**
     * The five grades of the Coder Instructions, rule 3.4, are there from the start.
     */
    public function test_the_coder_instruction_grades_are_seeded(): void
    {
        $seeded = CrGradeValue::query()->whereDate('effective_from', '2019-01-01')->orderByDesc('value')->get();

        $this->assertSame([9, 7, 5, 3, 1], $seeded->pluck('value')->all());
        $this->assertStringContainsString('उत्कृष्ट', (string) $seeded->first()->remarks);
        $this->assertSame([9, 7, 5, 3, 1], app(PromotionCrRules::class)->gradesForYear(2026));

        $this->actingAs($this->admin)->get(route('admin.cr-grades.index'))
            ->assertOk()
            ->assertSee('बहुत अच्छा')
            ->assertSee('Remarks')
            ->assertDontSee('ui.remarks');
    }

    /**
     * CGPSC correction list, item 8 (2026-12-06): घ = 0 is entered here, with its own
     * effective date, and never by rewriting घ = 1. The old value, its date and every
     * Promotion CR Rule version stay exactly as they were. The date is a test fixture;
     * the real one follows the CGPSC's order.
     */
    public function test_a_new_gha_value_applies_from_its_own_date_and_keeps_the_old_one(): void
    {
        $old = CrGradeValue::query()->where('grade_code', 'घ')->sole();
        $this->assertSame([1, '2019-01-01'], [(int) $old->value, $old->effective_from->toDateString()]);

        $rule = PromotionCrRule::query()->create([
            'to_class' => 'I', 'from_class' => 'II', 'effective_from_year' => 2026, 'cr_years' => 2, 'loyalty_years' => 0, 'property_years' => 0,
            'qualifying_total' => 10, 'qualifying_average' => 5, 'super_seat_grade' => 1, 'tribal_bonus' => 1, 'tribal_bonus_grades' => [3, 1],
        ]);
        $rule->years()->create(['years_before' => 1, 'cr_min_marks' => 1, 'cr_mandatory' => true, 'loyalty_mandatory' => false, 'property_mandatory' => false]);

        $this->actingAs($this->admin)->post(route('admin.cr-grades.store'), ['value' => '0', 'grade_code' => 'घ', 'effective_from' => '2027-01-01', 'remarks' => 'घ'])
            ->assertSessionHasNoErrors();

        // On the old date घ is 1, on the new one 0.
        $rules = app(PromotionCrRules::class);
        $this->assertSame(1, $rules->pointsForYear(2026)['घ']);
        $this->assertSame(0, $rules->pointsForYear(2027)['घ']);
        $this->assertSame(1, $rules->pointsForYear(2019)['घ']);

        // The old record is untouched, and both are kept.
        $old->refresh();
        $this->assertSame([1, '2019-01-01', null], [(int) $old->value, $old->effective_from->toDateString(), $old->effective_to]);
        $this->assertSame([1, 0], CrGradeValue::query()->where('grade_code', 'घ')->orderBy('effective_from')->pluck('value')->map(fn ($v) => (int) $v)->all());

        // No Promotion CR Rule version is rewritten by it.
        $rule->refresh();
        $this->assertSame([1, [3, 1], 1], [(int) $rule->super_seat_grade, $rule->tribal_bonus_grades, (int) $rule->years()->sole()->cr_min_marks]);
    }

    public function test_an_eligible_grade_names_the_cr_grade_it_scores(): void
    {
        // The rule-3.4 values carry their grade codes from the migration.
        $this->assertSame(['क+' => 9, 'क' => 7, 'ख' => 5, 'ग' => 3, 'घ' => 1], app(PromotionCrRules::class)->pointsForYear(2026));

        $this->actingAs($this->admin)->post(route('admin.cr-grades.store'), ['value' => '10', 'grade_code' => 'क+', 'effective_from' => '2028-01-01'])
            ->assertSessionHasNoErrors();
        $this->assertSame(10, app(PromotionCrRules::class)->pointsForYear(2028)['क+']);

        $this->actingAs($this->admin)->post(route('admin.cr-grades.store'), ['value' => '12', 'grade_code' => 'Z', 'effective_from' => '2028-01-01'])
            ->assertSessionHasErrors('grade_code');

        $this->actingAs($this->admin)->get(route('admin.cr-grades.index'))
            ->assertOk()
            ->assertSee('name="grade_code"', false);
    }

    public function test_eligible_grades_are_valid_from_their_date(): void
    {
        $this->actingAs($this->admin)->post(route('admin.cr-grades.store'), ['value' => '10', 'effective_from' => '2027-01-01'])
            ->assertSessionHasNoErrors();

        $rules = app(PromotionCrRules::class);
        $this->assertNotContains(10, $rules->gradesForYear(2026));
        $this->assertContains(10, $rules->gradesForYear(2027));

        // The same value twice on the same date is refused beside the field.
        $this->actingAs($this->admin)->post(route('admin.cr-grades.store'), ['value' => '10', 'effective_from' => '2027-01-01'])
            ->assertSessionHasErrors('value');

        // A value already in force cannot be removed; an upcoming one can.
        $inForce = CrGradeValue::query()->where('value', 9)->firstOrFail();
        $this->actingAs($this->admin)->delete(route('admin.cr-grades.destroy', $inForce))->assertSessionHasErrors('value');
        $this->assertModelExists($inForce);

        $upcoming = CrGradeValue::query()->where('value', 10)->firstOrFail();
        $this->travelTo('2026-10-17');
        $this->actingAs($this->admin)->delete(route('admin.cr-grades.destroy', $upcoming))->assertSessionHasNoErrors();
        $this->assertModelMissing($upcoming);
    }

    /**
     * A grade is made inactive from a date, never deleted: every DPC year keeps the
     * grades that were valid on its 1 January, and the window stays on record.
     */
    public function test_a_grade_is_made_inactive_with_its_window_kept_for_earlier_years(): void
    {
        $this->travelTo('2026-10-17');
        $grade = CrGradeValue::query()->create(['value' => 11, 'effective_from' => '2021-01-01']);
        $deactivate = fn (array $data) => $this->actingAs($this->admin)->patch(route('admin.cr-grades.deactivate', $grade), $data);

        // Not into the past, and not without a reason.
        $deactivate(['effective_to' => '2025-12-31', 'deactivation_reason' => 'Order'])->assertSessionHasErrors('effective_to');
        $deactivate(['effective_to' => '2026-12-31'])->assertSessionHasErrors('deactivation_reason');

        $deactivate(['effective_to' => '2026-12-31', 'deactivation_reason' => 'GAD order 12/2026'])->assertSessionHasNoErrors();

        $grade->refresh();
        $this->assertSame('2026-12-31', $grade->effective_to?->toDateString());
        $this->assertSame($this->admin->id, $grade->deactivated_by);
        $this->assertNotNull($grade->deactivated_at);

        $rules = app(PromotionCrRules::class);
        $this->assertContains(11, $rules->gradesForYear(2022));
        $this->assertContains(11, $rules->gradesForYear(2026), 'Valid on 1 January 2026, so 2026 keeps it.');
        $this->assertNotContains(11, $rules->gradesForYear(2027));

        // Once only: the window it was valid for is not rewritten.
        $deactivate(['effective_to' => '2027-06-30', 'deactivation_reason' => 'Again'])->assertSessionHasErrors('effective_to');
        $this->assertSame('2026-12-31', $grade->fresh()->effective_to?->toDateString());

        // Brought back later as a new window; an overlapping one is refused.
        $this->actingAs($this->admin)->post(route('admin.cr-grades.store'), ['value' => '11', 'effective_from' => '2026-12-01'])
            ->assertSessionHasErrors('value');
        $this->actingAs($this->admin)->post(route('admin.cr-grades.store'), ['value' => '11', 'effective_from' => '2028-01-01'])
            ->assertSessionHasNoErrors();

        $this->assertSame(2, CrGradeValue::query()->where('value', 11)->count());
        $this->assertNotContains(11, $rules->gradesForYear(2027));
        $this->assertContains(11, $rules->gradesForYear(2028));

        $this->travelTo('2027-02-01');
        $this->actingAs($this->admin)->get(route('admin.cr-grades.index'))
            ->assertOk()
            ->assertSee('31-12-2026')
            ->assertSee('Inactive')
            ->assertSee('GAD order 12/2026');
    }

    public function test_a_grades_remarks_can_be_edited_and_the_old_wording_stays_in_the_audit(): void
    {
        config(['audit.console' => true]);
        $grade = CrGradeValue::query()->create(['value' => 12, 'effective_from' => '2021-01-01', 'remarks' => 'Old wording']);

        $this->actingAs($this->admin)->patch(route('admin.cr-grades.remarks', $grade), ['remarks' => 'क+ — उत्कृष्ट'])
            ->assertSessionHasNoErrors();

        $grade->refresh();
        $this->assertSame('क+ — उत्कृष्ट', $grade->remarks);
        $this->assertSame(12, $grade->value, 'Only the remarks change.');
        $this->assertSame('2021-01-01', $grade->effective_from->toDateString());

        $this->assertTrue(
            $grade->audits()->get()->contains(fn ($audit): bool => ($audit->old_values['remarks'] ?? null) === 'Old wording'),
            'The previous wording is kept in the audit trail.',
        );

        $this->actingAs($this->admin)->patch(route('admin.cr-grades.remarks', $grade), ['remarks' => str_repeat('x', 256)])
            ->assertSessionHasErrors('remarks');
    }

    public function test_only_the_administrator_sets_the_rules(): void
    {
        $officer = User::factory()->create();
        $officer->assignRole(Role::AuthorizedOfficer->value);

        $this->actingAs($officer)->get(route('admin.service-classes.promotion-rules.index', $this->classOne))->assertForbidden();
        $this->actingAs($officer)->post(route('admin.cr-grades.store'), ['value' => '4', 'effective_from' => '2027-01-01'])->assertForbidden();
        $this->actingAs($officer)->patch(route('admin.cr-grades.remarks', CrGradeValue::query()->firstOrFail()), ['remarks' => 'x'])->assertForbidden();
        $this->actingAs($officer)->patch(route('admin.cr-grades.deactivate', CrGradeValue::query()->firstOrFail()), [
            'effective_to' => now()->toDateString(), 'deactivation_reason' => 'x',
        ])->assertForbidden();
    }

    /**
     * UAT, 2026-11-02: "Is a super seat applicable?" Yes needs the grade; No records
     * none, whatever grade was left in the hidden field; the next version starts from it.
     */
    public function test_super_seat_is_a_yes_no_question_and_the_grade_only_follows_yes(): void
    {
        $this->record(['super_seat_applicable' => '1', 'super_seat_grade' => ''])->assertSessionHasErrors('super_seat_grade');

        $this->record(['super_seat_applicable' => '0', 'super_seat_grade' => '9'])->assertSessionHasNoErrors();
        $this->assertNull(PromotionCrRule::query()->sole()->super_seat_grade);

        $html = $this->actingAs($this->admin)->get(route('admin.service-classes.promotion-rules.create', [$this->classOne, 'from' => 'I', 'year' => 2027]))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/name="super_seat_applicable" value="0" required\s+checked/', (string) $html);

        $this->record(['effective_from_year' => '2027', 'super_seat_applicable' => '1', 'super_seat_grade' => '9'])->assertSessionHasNoErrors();
        $this->assertSame(9, PromotionCrRule::query()->where('effective_from_year', 2027)->sole()->super_seat_grade);
    }

    public function test_tribal_bonus_no_needs_neither_points_nor_grades_and_gives_none(): void
    {
        $this->record(['tribal_bonus_applicable' => '0', 'tribal_bonus' => ''])->assertSessionHasNoErrors();

        $rule = PromotionCrRule::query()->sole();
        $this->assertSame([false, 0, []], [$rule->tribal_bonus_applicable, $rule->tribal_bonus, $rule->tribal_bonus_grades]);

        $this->actingAs($this->admin)->get(route('admin.service-classes.promotion-rules.index', $this->classOne))
            ->assertOk()
            ->assertSee(__('admin.promotion_rules.no_bonus'));
    }

    public function test_tribal_bonus_yes_needs_positive_points_and_at_least_one_valid_grade_once(): void
    {
        $yes = ['tribal_bonus_applicable' => '1'];

        // Points: above zero, within the existing limit.
        $this->record($yes + ['tribal_bonus' => '0', 'tribal_bonus_grades' => ['7']])->assertSessionHasErrors('tribal_bonus');
        $this->record($yes + ['tribal_bonus' => '11', 'tribal_bonus_grades' => ['7']])->assertSessionHasErrors('tribal_bonus');
        $this->record($yes + ['tribal_bonus' => '', 'tribal_bonus_grades' => ['7']])->assertSessionHasErrors('tribal_bonus');

        // Grades: at least one, each a grade of the Grade Master in force, none twice.
        $this->record($yes + ['tribal_bonus' => '2'])->assertSessionHasErrors('tribal_bonus_grades');
        $this->record($yes + ['tribal_bonus' => '2', 'tribal_bonus_grades' => ['8']])->assertSessionHasErrors('tribal_bonus_grades.0');
        $this->record($yes + ['tribal_bonus' => '2', 'tribal_bonus_grades' => ['7', '7']])->assertSessionHasErrors('tribal_bonus_grades.0');
        $this->assertSame(0, PromotionCrRule::query()->count());

        $this->record($yes + ['tribal_bonus' => '2', 'tribal_bonus_grades' => ['5', '9', '7']])->assertSessionHasNoErrors();

        $rule = PromotionCrRule::query()->sole();
        $this->assertSame([true, 2, [9, 7, 5]], [$rule->tribal_bonus_applicable, $rule->tribal_bonus, $rule->tribal_bonus_grades]);

        $this->actingAs($this->admin)->get(route('admin.service-classes.promotion-rules.index', $this->classOne))
            ->assertOk()
            ->assertSee(__('admin.promotion_rules.tribal_value_grades', ['grades' => '9, 7, 5']), false);
    }

    public function test_a_new_version_starts_from_the_rule_in_force_and_a_grade_added_later_is_not_ticked(): void
    {
        $this->record(['tribal_bonus_applicable' => '1', 'tribal_bonus' => '2', 'tribal_bonus_grades' => ['9', '7']])->assertSessionHasNoErrors();

        // A grade added to the Grade Master afterwards.
        CrGradeValue::query()->create(['value' => 8, 'effective_from' => '2026-01-01']);

        $html = $this->actingAs($this->admin)->get(route('admin.service-classes.promotion-rules.create', [$this->classOne, 'from' => 'I', 'year' => 2027]))
            ->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/name="tribal_bonus_applicable" value="1" required\s+checked/', $html);
        $this->assertMatchesRegularExpression('/name="tribal_bonus_grades\[\]" value="9"\s+checked/', $html);
        $this->assertMatchesRegularExpression('/name="tribal_bonus_grades\[\]" value="7"\s+checked/', $html);
        $this->assertMatchesRegularExpression('/name="tribal_bonus_grades\[\]" value="8"\s*>/', $html, 'Offered, but not ticked.');
        $this->assertSame([9, 7], PromotionCrRule::query()->sole()->tribal_bonus_grades, 'The rule in force is unchanged.');
    }
}
