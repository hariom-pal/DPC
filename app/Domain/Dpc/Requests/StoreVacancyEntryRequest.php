<?php

declare(strict_types=1);

namespace App\Domain\Dpc\Requests;

use App\Domain\Dpc\Enums\VacancyEntryKind;
use App\Domain\Dpc\Enums\VacancyReason;
use App\Support\Validation\EmployeeCode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * One row of a Vacancy Management record (2026-10-30): an officer here on
 * deputation (B1), an officer of ours on deputation elsewhere (B2), or a retirement
 * or promotion to a higher post during the year (C).
 *
 * Shape and type here; the Vacancy Year, the sanctioned ceiling and duplicates are
 * the service's, so they hold for any caller.
 */
class StoreVacancyEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $kindIs = fn (VacancyEntryKind $kind): \Closure => fn (): bool => $this->input('kind') === $kind->value;
        $higher = fn (): bool => $this->input('kind') === VacancyEntryKind::Anticipated->value
            && $this->input('reason') === VacancyReason::HigherPostPromotion->value;

        return [
            'kind' => ['required', Rule::in([VacancyEntryKind::DeputationIn->value, VacancyEntryKind::Deputation->value, VacancyEntryKind::Anticipated->value])],
            // Not on a promotion to a higher post, a total since 2026-12-16.
            'officer_name' => [Rule::requiredIf(fn (): bool => ! $higher()), 'nullable', 'string', 'max:255'],
            // Every officer with an Employee ID (2026-11-02), digits only (CGPSC
            // correction list, item 7, 2026-12-06). An entry is only ever added here.
            'employee_number' => [Rule::requiredIf(fn (): bool => ! $higher()), 'nullable', 'string', 'max:60', new EmployeeCode],
            'deputation_from' => [Rule::requiredIf(fn (): bool => $kindIs(VacancyEntryKind::DeputationIn)() || $kindIs(VacancyEntryKind::Deputation)()), 'nullable', 'date'],
            // Optional (2026-11-02): without it the deputation continues and is not counted.
            'deputation_to' => ['nullable', 'date'],
            // Asked only of a deputation more than a year long by 31 December
            // (2026-11-05); the service decides.
            'promotion_made' => ['nullable', Rule::in(['0', '1'])],
            // B1 (2026-11-02): is the post only for deputation? Yes: not counted.
            'deputation_only_post' => [Rule::requiredIf($kindIs(VacancyEntryKind::DeputationIn)), 'nullable', Rule::in(['0', '1'])],
            'reason' => [Rule::requiredIf($kindIs(VacancyEntryKind::Anticipated)), 'nullable', Rule::in([VacancyReason::Retirement->value, VacancyReason::HigherPostPromotion->value])],
            // A retirement's date is calculated from the date of birth where the
            // post's mapping gives a retirement age (2026-11-04); the service decides.
            'effective_date' => ['nullable', 'date'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'order_number' => ['nullable', 'string', 'max:120'],
            'order_date' => ['nullable', 'date', 'before_or_equal:today'],
            // A promotion to a higher post: its total and a supporting PDF (2026-12-16).
            'document' => [Rule::requiredIf($higher), 'nullable', 'file', 'mimes:pdf', 'max:'.(int) config('dpc.documents.max_kb', 10240)],
            'higher_post_count' => [Rule::requiredIf($higher), 'nullable', 'integer', 'min:1', 'max:10000'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * The labels the screen shows, so a message names the field the way the form does.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'kind' => __('vacancymaster.entries.kind'),
            'officer_name' => __('vacancymaster.entries.officer_name'),
            'employee_number' => __('vacancymaster.entries.employee_number'),
            'deputation_from' => __('vacancymaster.entries.deputation_from'),
            'deputation_to' => __('vacancymaster.entries.deputation_to'),
            'promotion_made' => __('vacancymaster.entries.promotion_made'),
            'deputation_only_post' => __('vacancymaster.entries.deputation_only_post'),
            'reason' => __('vacancymaster.entries.reason'),
            'effective_date' => __('vacancymaster.entries.date'),
            'date_of_birth' => __('vacancymaster.entries.date_of_birth'),
            'order_number' => __('vacancymaster.order_number'),
            'order_date' => __('vacancymaster.order_date'),
            'document' => __('vacancymaster.document'),
            'remarks' => __('vacancymaster.remarks'),
            'higher_post_count' => __('vacancymaster.entries.higher_post_count'),
        ];
    }
}
