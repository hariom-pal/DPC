<?php

declare(strict_types=1);

namespace App\Domain\Master\Services;

use App\Domain\Authentication\Models\User;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Master\Models\ClassMaster;
use App\Domain\Master\Models\CrGradeValue;
use App\Domain\Master\Models\PromotionCrRule;
use App\Domain\Shared\Services\ActivityTimelineService;
use App\Enums\MasterStatus;
use App\Enums\ServiceClass;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The promotion CR rules on the Class Master, and the Eligible CR Grades they use.
 *
 * A promotion into a class comes from the same class or the class just below it.
 * Each rule applies from a DPC year until a newer one for the same pair. Rules are
 * recorded, never edited.
 */
final class PromotionCrRules
{
    /** @var array<string, PromotionCrRule|null> */
    private array $resolved = [];

    public function __construct(private readonly ActivityTimelineService $timeline) {}

    /**
     * The rule a DPC proposal is held to: the one fixed on it when it was raised; for
     * a proposal raised before that, its Promotion From Post's class into its Promotion
     * To Post's class, in force in its DPC year. Asked once per rule.
     */
    public function ruleForProposal(DpcProposal $proposal): ?PromotionCrRule
    {
        // Fixed on the proposal when it was raised (2026-10-21).
        if ($proposal->promotion_cr_rule_id !== null) {
            $key = 'id|'.$proposal->promotion_cr_rule_id;

            if (! array_key_exists($key, $this->resolved)) {
                $this->resolved[$key] = PromotionCrRule::query()->with('years')->find($proposal->promotion_cr_rule_id);
            }

            // The DPC's own count of CRs and qualifying total (2026-12-08), the rule's line for each CR.
            return $this->resolved[$key]?->forDpc($this->crYearsOf($proposal), $this->qualifyingTotalOf($proposal));
        }

        $year = (int) ($proposal->dpc_year ?: $proposal->proposal_date->year);
        $from = self::classCode($proposal->promotionFromPost?->class_level);
        $to = self::classCode($proposal->promotionToPost?->class_level);

        if ($from === null || $to === null) {
            return null;
        }

        // The feeder's minimum experience on its Pre-DPC picks the band (2026-11-18).
        $experience = $proposal->preDpcProposal?->promotionSources
            ->firstWhere('promotion_from_post_id', $proposal->promotion_from_post_id)?->experienceInMonths();
        $key = $to.'|'.$from.'|'.$year.'|'.($experience ?? '');

        if (! array_key_exists($key, $this->resolved)) {
            $this->resolved[$key] = $this->ruleFor($to, $from, $year, $experience);
        }

        return $this->resolved[$key]?->forDpc($this->crYearsOf($proposal), $this->qualifyingTotalOf($proposal));
    }

    /**
     * How many CRs the DPC takes (business decision, 2026-12-08): fixed on it when it
     * was raised, from the Pre-DPC's feeder line. Null on a DPC raised before, which
     * keeps its rule's own count.
     */
    private function crYearsOf(DpcProposal $proposal): ?int
    {
        return $proposal->cr_years === null ? null : (int) $proposal->cr_years;
    }

    /** The qualifying total of the DPC's CRs (2026-12-08), fixed on it as its count is; null keeps the rule's. */
    private function qualifyingTotalOf(DpcProposal $proposal): ?int
    {
        return $proposal->qualifying_total === null ? null : (int) $proposal->qualifying_total;
    }

    /**
     * The calendar years whose CR the rule makes mandatory for a DPC year (year 1 is
     * the year just before it), newest first.
     *
     * @return list<int>
     */
    public function mandatoryCrYears(PromotionCrRule $rule, int $dpcYear): array
    {
        return $rule->years
            ->filter(fn ($year): bool => $year->years_before <= $rule->cr_years && $year->cr_mandatory)
            ->map(fn ($year): int => $dpcYear - $year->years_before)
            ->values()
            ->all();
    }

    /**
     * The calendar years whose property return the rule makes mandatory: every one of
     * its property years before the DPC year (2026-11-22: "a Property File missing for
     * any year goes to Circulation, with its reason") — the per-year tick no longer
     * narrows it. Latest first.
     *
     * @return list<int>
     */
    public function mandatoryPropertyYears(PromotionCrRule $rule, int $dpcYear): array
    {
        $count = (int) $rule->property_years;

        return $count < 1 ? [] : range($dpcYear - 1, $dpcYear - $count);
    }

    public static function classCode(mixed $level): ?string
    {
        return match (true) {
            $level instanceof ServiceClass => $level->value,
            is_string($level) && $level !== '' => $level,
            default => null,
        };
    }

    /**
     * The classes a promotion into `$to` may come from: the same class, and the one
     * just below it — the next Level number (the Class Master's Level replaced its
     * display order as the hierarchy, 2026-11-03).
     *
     * @return list<ClassMaster>
     */
    public function fromClasses(ClassMaster $to): array
    {
        if ($to->level === null) {
            return [$to];   // no place in the hierarchy, so no class below it
        }

        $below = ClassMaster::query()
            ->where('status', MasterStatus::Active->value)
            ->where('level', '>', $to->level)
            ->orderBy('level')
            ->first();

        return $below === null ? [$to] : [$to, $below];
    }

    /**
     * The Eligible CR Grades valid on 1 January of a year, highest first — a grade
     * deactivated before that day is not one of them, and one deactivated later still
     * is, so a year always answers with the grades that applied to it.
     *
     * @return list<int>
     */
    public function gradesForYear(int $year): array
    {
        return CrGradeValue::query()
            ->validOn(Carbon::create($year, 1, 1)->startOfDay())
            ->orderByDesc('value')
            ->pluck('value')
            ->map(fn ($value): int => (int) $value)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Points of each CR grade code valid on 1 January of a year (rule 3.4), from the
     * Eligible CR Grades that name a grade code.
     *
     * @return array<string, int>
     */
    public function pointsForYear(int $year): array
    {
        return CrGradeValue::query()
            ->validOn(Carbon::create($year, 1, 1)->startOfDay())
            ->whereNotNull('grade_code')
            ->orderByDesc('effective_from')
            ->get(['grade_code', 'value'])
            ->unique('grade_code')
            ->mapWithKeys(fn (CrGradeValue $grade): array => [(string) $grade->grade_code => (int) $grade->value])
            ->all();
    }

    /**
     * The rule in force for a promotion and DPC year. With the DPC's minimum
     * experience in months (2026-11-18), the rule of the narrowest band that covers it
     * — "up to 3 years" before "up to 5" — and otherwise the pair's general rule.
     * Within a band, the latest effective year.
     */
    public function ruleFor(string $toClass, string $fromClass, int $year, ?int $experienceMonths = null): ?PromotionCrRule
    {
        $query = fn () => PromotionCrRule::query()
            ->with('years')
            ->where('to_class', $toClass)
            ->where('from_class', $fromClass)
            ->where('effective_from_year', '<=', $year);

        if ($experienceMonths !== null && $experienceMonths > 0) {
            $banded = $query()
                ->whereNotNull('max_experience_years')
                ->where('max_experience_years', '>=', (int) ceil($experienceMonths / 12))
                ->orderBy('max_experience_years')
                ->orderByDesc('effective_from_year')
                ->orderByDesc('id')
                ->first();

            if ($banded !== null) {
                return $banded;
            }
        }

        return $query()
            ->whereNull('max_experience_years')
            ->orderByDesc('effective_from_year')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Every rule for promotion into a class, newest first, by the class it comes from.
     *
     * @return Collection<int|string, Collection<int, PromotionCrRule>>
     */
    public function historyInto(ClassMaster $to): Collection
    {
        return PromotionCrRule::query()
            ->with(['years', 'recorder'])
            ->where('to_class', $to->code)
            ->orderByDesc('effective_from_year')
            ->orderByDesc('id')
            ->get()
            ->toBase()
            ->groupBy('from_class');
    }

    /**
     * @param  array<string, mixed>  $data  validated rule: one line of requirements, no CR count
     */
    public function record(ClassMaster $to, array $data, User $actor): PromotionCrRule
    {
        return DB::transaction(function () use ($to, $data, $actor): PromotionCrRule {
            $rule = PromotionCrRule::query()->create([
                'to_class' => $to->code,
                'from_class' => $data['from_class'],
                // A band of minimum experience (2026-11-18); blank is the general rule.
                'max_experience_years' => ($data['max_experience_years'] ?? '') === '' || $data['max_experience_years'] === null ? null : (int) $data['max_experience_years'],
                'appointed_year_is_fit' => (bool) ($data['appointed_year_is_fit'] ?? false),
                'effective_from_year' => (int) $data['effective_from_year'],
                // No count and no qualifying total (2026-12-08): each DPC takes the CRs
                // its Pre-DPC states, with their qualifying total, so both are the DPC's.
                'cr_years' => null,
                'loyalty_years' => null,
                'property_years' => null,
                'qualifying_total' => null,
                'qualifying_average' => null,
                // One line for every CR year the DPC takes.
                'cr_min_marks' => (int) $data['cr_min_marks'],
                'cr_mandatory' => (bool) $data['cr_mandatory'],
                'loyalty_mandatory' => (bool) $data['loyalty_mandatory'],
                'property_mandatory' => (bool) $data['property_mandatory'],
                'super_seat_grade' => ($data['super_seat_grade'] ?? '') === '' || (array_key_exists('super_seat_applicable', $data) && $data['super_seat_applicable'] !== null && ! (bool) $data['super_seat_applicable'])
                    ? null
                    : (int) $data['super_seat_grade'],
                // Yes/No (2026-11-01). A caller that does not say has a bonus exactly
                // when it gives points, which is how every rule read before.
                'tribal_bonus_applicable' => $applicable = array_key_exists('tribal_bonus_applicable', $data) && $data['tribal_bonus_applicable'] !== null
                    ? (bool) $data['tribal_bonus_applicable']
                    : (int) ($data['tribal_bonus'] ?? 0) > 0,
                'tribal_bonus' => $applicable ? (int) ($data['tribal_bonus'] ?? 0) : 0,
                // Given for each CR year served in a tribal area (2026-10-21).
                'tribal_bonus_basis' => 'year',
                'tribal_bonus_skips_extremes' => (bool) ($data['tribal_bonus_skips_extremes'] ?? true),
                // The grades the bonus is given at (2026-11-01): the points of the Grade
                // Master grades ticked, fixed on this version. A grade added later is not
                // on it; a new version takes it. A rule recorded without the list keeps the
                // highest/lowest exclusion above; a rule with no bonus has none.
                'tribal_bonus_grades' => match (true) {
                    ! $applicable => [],
                    isset($data['tribal_bonus_grades']) => collect((array) $data['tribal_bonus_grades'])->map(fn ($points): int => (int) $points)->unique()->sortDesc()->values()->all(),
                    default => null,
                },
                'remarks' => $data['remarks'] ?? null,
                'recorded_by' => $actor->id,
            ]);

            $this->timeline->record('promotion_cr_rule.recorded', $rule, sprintf(
                'Promotion rule %s → %s recorded, from DPC year %d.',
                $rule->from_class,
                $rule->to_class,
                $rule->effective_from_year,
            ), [], $actor);

            return $rule;
        });
    }
}
