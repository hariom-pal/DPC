<?php

declare(strict_types=1);

namespace App\Domain\Dpc\Requests;

use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Dpc\Services\ProposalVacancyPosition;
use App\Domain\Dpc\Services\VacancyCalculationService;
use App\Domain\Dpc\Validation\DpcRowRules;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Seniority List (PPT S17) — M4 Phase 4. `reservation_category_id` must
 * resolve to an M2 master row; every other field is a plain snapshot
 * value, never validated against any live employee source.
 */
class SaveSeniorityEntriesRequest extends FormRequest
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
        return array_merge(
            ['entries' => ['array', 'max:'.(int) config('dpc.limits.seniority_entries')]],
            // Rule 1.6 — compared with the proposal's DPC year below.
            ['seniority_list_as_on' => [
                Rule::requiredIf((bool) config('dpc.seniority.require_as_on_date', true)),
                'nullable',
                'date',
            ]],
            DpcRowRules::prefix('entries.*.', DpcRowRules::seniorityEntry($this->storedEmployeeCodes())),
        );
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'entries.max' => 'A single save may carry at most :max seniority entries.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            // Step 1 before step 2: a Vacancy Management proposal's Working Officers
            // List must agree with the finalized record.
            $proposal = $this->route('dpcProposal');
            if ($proposal instanceof DpcProposal && $proposal->usesVacancyMaster()
                && ! app(ProposalVacancyPosition::class)->reconcile($proposal)['matches']) {
                $validator->errors()->add('entries', __('vacancymaster.proposal.working_list.seniority_blocked'));
            }

            /** @var array<int, array<string, mixed>> $entries */
            $entries = $this->input('entries', []);

            $numbers = array_column($entries, 'seniority_number');
            if (count($numbers) !== count(array_unique($numbers))) {
                $validator->errors()->add('entries', (string) __('messages.errors.seniority_number_not_unique'));
            }

            $employees = array_filter(array_map(
                static fn (mixed $number): string => mb_strtolower(trim((string) $number)),
                array_column($entries, 'employee_number'),
            ));
            if (count($employees) !== count(array_unique($employees))) {
                $validator->errors()->add('entries', __('dpc.seniority_list.duplicate_employee_manual'));
            }

            $this->assertListAsOn($validator);

        });
    }

    /**
     * The list must carry exactly as many officers as the zone admits
     * (business directive, 2026-08-22).
     *
     * **Silent when no exact count can be required**, and the three reasons are
     * genuinely different rather than three ways of saying "skip":
     *
     *   - the sanctioned strength has not been entered, so there is no vacancy
     *     to size a zone from;
     *   - the class pair has no zone formula in the deck, so no cap exists to
     *     match — see VacancyCalculationService for why that is not an
     *     oversight;
     *   - the vacancy is zero, so no officer is in contention.
     *
     * Refusing the save in any of those cases would be inventing a rule the
     * deck does not state, which is the one thing this codebase does not do.
     */
    private function assertListAsOn(Validator $validator): void
    {
        $proposal = $this->route('dpcProposal');
        $stated = $this->input('seniority_list_as_on');

        if (! $proposal instanceof DpcProposal || ! is_string($stated) || $stated === '' || strtotime($stated) === false) {
            return;
        }

        $required = $proposal->seniorityReferenceDate();

        if (! Carbon::parse($stated)->isSameDay($required)) {
            $validator->errors()->add('seniority_list_as_on', __('dpc.seniority_list.as_on_mismatch', [
                'date' => $required->format('d-m-Y'),
                'year' => $proposal->dpc_year ?: $proposal->proposal_date->year,
                'stated' => Carbon::parse($stated)->format('d-m-Y'),
            ]));
        }
    }

    /**
     * The Employee Codes this list already holds. Saved again unchanged they are
     * accepted even if not digits only (CGPSC correction list, item 7, 2026-12-06):
     * a list saved for an unrelated correction is not refused for an old code.
     *
     * @return list<string>
     */
    private function storedEmployeeCodes(): array
    {
        $proposal = $this->route('dpcProposal');

        if (! $proposal instanceof DpcProposal) {
            return [];
        }

        return $proposal->seniorityEntries()->whereNotNull('employee_number')->pluck('employee_number')
            ->map(fn (mixed $code): string => (string) $code)->values()->all();
    }
}
