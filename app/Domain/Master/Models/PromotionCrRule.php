<?php

declare(strict_types=1);

namespace App\Domain\Master\Models;

use App\Domain\Authentication\Models\User;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Auditable as AuditableTrait;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * The CR, Loyalty and Property Declaration requirements for promotion into a class
 * from a class, from a DPC year until a newer rule. Never edited: a change is a new
 * rule, so the rule a past DPC followed stays readable.
 *
 * @property int $id
 * @property string $uuid
 * @property string $to_class
 * @property string $from_class
 * @property int|null $max_experience_years the rule is for a DPC whose minimum experience is at most this; null = the pair's general rule (2026-11-18)
 * @property bool $appointed_year_is_fit "appointed in this year" ends the years asked for and is not Unfit (2026-11-18)
 * @property int $effective_from_year
 * @property int|null $cr_years null on a rule recorded since 2026-12-08: each DPC states its own count
 * @property int|null $cr_min_marks the one line (2026-12-08): the minimum marks for every CR year
 * @property bool|null $cr_mandatory the one line: every CR year mandatory
 * @property bool|null $loyalty_mandatory the one line: every Integrity Certificate year mandatory
 * @property bool|null $property_mandatory the one line: every Property Return year mandatory
 * @property int $loyalty_years
 * @property int $property_years
 * @property string $qualifying_average
 * @property int|null $qualifying_total
 * @property string $tribal_bonus_basis `year` (each tribal CR year) or `officer` (one bonus, the PPT's)
 * @property bool $tribal_bonus_skips_extremes no bonus for a year at the highest or the lowest grade (rules without a grade list)
 * @property list<int>|null $tribal_bonus_grades the grade points a tribal CR year earns the bonus at; null on rules recorded before 2026-11-01
 * @property int|null $super_seat_grade
 * @property int $tribal_bonus
 * @property bool $tribal_bonus_applicable whether the rule gives the tribal posting bonus at all (2026-11-01)
 * @property string|null $remarks
 * @property int|null $recorded_by
 * @property Carbon $created_at
 */
class PromotionCrRule extends Model implements Auditable
{
    use AuditableTrait;
    use HasUuids;

    protected $fillable = [
        'to_class', 'from_class', 'max_experience_years', 'appointed_year_is_fit', 'effective_from_year', 'cr_years', 'loyalty_years', 'property_years',
        'qualifying_average', 'qualifying_total', 'cr_min_marks', 'cr_mandatory', 'loyalty_mandatory', 'property_mandatory', 'super_seat_grade', 'tribal_bonus', 'tribal_bonus_applicable', 'tribal_bonus_basis', 'tribal_bonus_skips_extremes', 'tribal_bonus_grades', 'remarks', 'recorded_by',
    ];

    /**
     * A rule created without saying whether the tribal bonus applies has it exactly
     * when it carries bonus points — the reading every rule recorded before the
     * Yes/No (2026-11-01) was given by its migration.
     */
    protected static function booted(): void
    {
        static::creating(function (self $rule): void {
            if (! array_key_exists('tribal_bonus_applicable', $rule->getAttributes())) {
                $rule->tribal_bonus_applicable = (int) $rule->tribal_bonus > 0;
            }
        });
    }

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'effective_from_year' => 'integer',
            'max_experience_years' => 'integer',
            'appointed_year_is_fit' => 'boolean',
            'cr_years' => 'integer',
            'cr_min_marks' => 'integer',
            'cr_mandatory' => 'boolean',
            'loyalty_mandatory' => 'boolean',
            'property_mandatory' => 'boolean',
            'qualifying_average' => 'decimal:2',
            'qualifying_total' => 'integer',
            'tribal_bonus_skips_extremes' => 'boolean',
            'tribal_bonus_grades' => 'array',
            'tribal_bonus_applicable' => 'boolean',
            'super_seat_grade' => 'integer',
            'tribal_bonus' => 'integer',
        ];
    }

    /**
     * @return HasMany<PromotionCrRuleYear, $this>
     */
    public function years(): HasMany
    {
        return $this->hasMany(PromotionCrRuleYear::class)->orderBy('years_before');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /**
     * The Property Declaration (IPR) years: always the CR years (business rule of
     * 2026-11-18 — "as many years of IPR and Integrity as of CR"). The CR years are
     * the one source; the stored column is not read, so a rule recorded before with
     * another figure (0, or 3 beside 5 CRs) asks the CR years too.
     *
     * @return Attribute<int, never>
     */
    protected function propertyYears(): Attribute
    {
        return Attribute::get(fn (): int => (int) ($this->attributes['cr_years'] ?? 0));
    }

    /**
     * The Integrity Certificate years: always the CR years, for the same reason.
     *
     * @return Attribute<int, never>
     */
    protected function loyaltyYears(): Attribute
    {
        return Attribute::get(fn (): int => (int) ($this->attributes['cr_years'] ?? 0));
    }

    /**
     * A rule of one line (business decision, 2026-12-08): no count of its own, one set
     * of requirements for every CR year. The DPC states how many.
     */
    public function isOneLine(): bool
    {
        return ($this->attributes['cr_years'] ?? null) === null;
    }

    /**
     * The rule as a DPC follows it (2026-12-08): the DPC's own count of CRs and
     * qualifying total, stated on its Pre-DPC, and — for a one-line rule — that line
     * as each of those years' requirements. A rule recorded before with its own
     * year-wise lines keeps them; a year beyond its lines has no minimum and is not
     * mandatory, as the calculation always read it. What the DPC does not state (a
     * DPC raised before) stays the rule's.
     *
     * The rule itself is not changed: this is a copy in memory, with the same id, so
     * what the calculation records still names the rule it followed.
     */
    public function forDpc(?int $crYears, ?int $qualifyingTotal = null): self
    {
        $crYears = $crYears !== null && $crYears >= 1 ? $crYears : null;
        $qualifyingTotal = $qualifyingTotal !== null && $qualifyingTotal >= 1 ? $qualifyingTotal : null;

        if ($crYears === null && $qualifyingTotal === null) {
            return $this;
        }

        $attributes = $this->getAttributes();

        if ($crYears !== null) {
            $attributes = array_replace($attributes, ['cr_years' => $crYears, 'loyalty_years' => $crYears, 'property_years' => $crYears]);
        }

        if ($qualifyingTotal !== null) {
            $count = $attributes['cr_years'] ?? null;
            $attributes = array_replace($attributes, [
                'qualifying_total' => $qualifyingTotal,
                // The average is that total over the CR years, kept for reading.
                'qualifying_average' => $count === null ? null : round($qualifyingTotal / max(1, (int) $count), 2),
            ]);
        }

        $copy = clone $this;
        $copy->setRawAttributes($attributes, true);
        $copy->exists = true;

        if ($crYears !== null && $this->isOneLine()) {
            $years = collect(range(1, $crYears))->map(fn (int $before): PromotionCrRuleYear => (new PromotionCrRuleYear)->forceFill([
                'promotion_cr_rule_id' => $this->id,
                'years_before' => $before,
                'cr_min_marks' => $this->cr_min_marks,
                'cr_mandatory' => (bool) $this->cr_mandatory,
                'loyalty_mandatory' => (bool) $this->loyalty_mandatory,
                'property_mandatory' => (bool) $this->property_mandatory,
            ]));
            $copy->setRelation('years', new Collection($years->all()));
        } else {
            $copy->setRelation('years', $this->relationLoaded('years') ? $this->years : $this->years()->get());
        }

        return $copy;
    }

    /** How many year rows the rule carries: the longest of the three requirements. */
    public function span(): int
    {
        return max($this->cr_years, $this->loyalty_years, $this->property_years);
    }
}
