<?php

declare(strict_types=1);

namespace App\Domain\Master\Requests;

use App\Domain\Master\Models\ClassMaster;
use App\Domain\Master\Services\PromotionCrRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A new promotion CR rule for a class. Marks are chosen from the Eligible CR Grades
 * valid on 1 January of the rule's first DPC year.
 */
class RecordPromotionCrRuleRequest extends FormRequest
{
    /** The most CRs a DPC may take, as the Department Admin states them on a Pre-DPC. */
    public const MAX_YEARS = 10;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $to = $this->route('classMaster');
        $from = $to instanceof ClassMaster
            ? array_map(fn (ClassMaster $class): string => $class->code, app(PromotionCrRules::class)->fromClasses($to))
            : [];
        $grades = app(PromotionCrRules::class)->gradesForYear((int) $this->input('effective_from_year'));

        return [
            'from_class' => ['required', Rule::in($from)],
            'effective_from_year' => ['required', 'integer', 'min:2000', 'max:2100'],
            // For a DPC whose minimum experience is at most this many years (2026-11-18);
            // blank is the general rule for the pair.
            'max_experience_years' => ['nullable', 'integer', 'min:1', 'max:40'],
            // "Appointed in this year" ends the years asked for and is not Unfit (2026-11-18).
            'appointed_year_is_fit' => ['nullable', 'boolean'],
            // No count (2026-12-08): the Department Admin states the CRs on each Pre-DPC.
            // One line of requirements for every one of those CR years.
            'cr_min_marks' => ['required', 'integer', Rule::in($grades)],
            'cr_mandatory' => ['required', 'boolean'],
            'loyalty_mandatory' => ['required', 'boolean'],
            'property_mandatory' => ['required', 'boolean'],
            // Super seat (2026-11-02): Yes needs the grade; No records none.
            'super_seat_applicable' => ['nullable', 'boolean'],
            'super_seat_grade' => [$this->input('super_seat_applicable') === '1' ? 'required' : 'nullable', 'integer', Rule::in($grades)],
            /*
             | The tribal posting bonus (2026-11-01): Yes/No first. Yes needs points
             | above zero (within the existing 1–10) and at least one grade of the
             | Grade Master in force for the rule's year, none twice. No needs neither.
             | A caller that does not say (older forms) gives the points alone, as before.
             */
            'tribal_bonus_applicable' => ['nullable', 'boolean'],
            'tribal_bonus' => $this->has('tribal_bonus_applicable')
                ? ($this->boolean('tribal_bonus_applicable') ? ['required', 'integer', 'min:1', 'max:10'] : ['nullable', 'integer', 'min:0', 'max:10'])
                : ['required', 'integer', 'min:0', 'max:10'],
            'tribal_bonus_skips_extremes' => ['nullable', 'boolean'],
            'tribal_bonus_grades' => $this->boolean('tribal_bonus_applicable') ? ['required', 'array', 'min:1'] : ['nullable', 'array'],
            'tribal_bonus_grades.*' => ['integer', 'distinct', Rule::in($grades)],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<int, \Closure>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $year = (int) $this->input('effective_from_year');

            if (! $validator->errors()->has('effective_from_year') && app(PromotionCrRules::class)->gradesForYear($year) === []) {
                $validator->errors()->add('effective_from_year', __('admin.promotion_rules.errors.no_grades', ['year' => $year]));
            }
        }];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $attributes = [
            'from_class' => __('admin.promotion_rules.from_class'),
            'effective_from_year' => __('admin.promotion_rules.effective_from_year'),
            'cr_min_marks' => __('admin.promotion_rules.cr_min_marks'),
            'super_seat_applicable' => __('admin.promotion_rules.super_seat_applicable'),
            'super_seat_grade' => __('admin.promotion_rules.super_seat_grade'),
            'tribal_bonus' => __('admin.promotion_rules.tribal_bonus'),
            'tribal_bonus_applicable' => __('admin.promotion_rules.tribal_applicable'),
            'tribal_bonus_grades' => __('admin.promotion_rules.tribal_grades'),
            'tribal_bonus_grades.*' => __('admin.promotion_rules.tribal_grades'),
        ];

        return $attributes;
    }

    protected function prepareForValidation(): void
    {
        $line = [];

        foreach (['cr_mandatory', 'loyalty_mandatory', 'property_mandatory'] as $field) {
            $line[$field] = filter_var($this->input($field, false), FILTER_VALIDATE_BOOL);
        }

        $this->merge([...$line, 'tribal_bonus' => in_array($this->input('tribal_bonus'), ['', null], true) && ! $this->boolean('tribal_bonus_applicable') ? 0 : $this->input('tribal_bonus')]);
    }
}
