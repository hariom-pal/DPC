<?php

declare(strict_types=1);

namespace App\Domain\Proceeding\Services;

use App\Domain\Authentication\Models\User;
use App\Domain\Eligibility\Enums\RemarkCode;
use App\Domain\Eligibility\Models\DpcCalculationResult;
use App\Domain\Eligibility\Models\DpcCalculationRun;
use App\Domain\Proceeding\Enums\DpcProceedingStatus;
use App\Domain\Proceeding\Models\DpcCirRemark;
use App\Domain\Proceeding\Models\DpcProceeding;
use App\Domain\Shared\Services\ActivityTimelineService;
use App\Domain\Shared\Workflow\WorkflowException;
use Illuminate\Support\Collection;

/**
 * CIR remarks (MoM of 27 November 2026, point 10, as clarified on 30 November 2026).
 *
 * A candidate the calculation placed in CIR — a mandatory CR or Loyalty record missing,
 * the department's reason and document given — shows that reason as the department
 * gave it, and the DPC Chairman writes a remark on each, after the calculation. The
 * proceeding does not go on while any CIR candidate of the calculation lacks one.
 */
final class CirRemarkService
{
    public function __construct(private readonly ActivityTimelineService $timeline) {}

    /**
     * The calculation's CIR candidates, in seniority order.
     *
     * @return Collection<int, DpcCalculationResult>
     */
    public function cirResults(DpcCalculationRun $run): Collection
    {
        return DpcCalculationResult::query()->where('dpc_calculation_run_id', $run->id)->orderBy('sn')->get()
            ->filter(fn (DpcCalculationResult $result): bool => $result->status() === RemarkCode::Circulation)
            ->values();
    }

    /**
     * The department's reason for one CIR candidate, as the calculation recorded it.
     *
     * @return list<string>
     */
    public function departmentReasons(DpcCalculationResult $result): array
    {
        return array_values(array_filter(array_map('strval', (array) ($result->verdict['failure_reasons'] ?? []))));
    }

    /** @return Collection<int, DpcCirRemark> keyed by result id */
    public function remarks(DpcCalculationRun $run): Collection
    {
        return DpcCirRemark::query()->where('dpc_calculation_run_id', $run->id)->with('user')->get()->keyBy('dpc_calculation_result_id');
    }

    /**
     * The CIR candidates of the run still without the DPC Chairman's remark.
     *
     * @return Collection<int, DpcCalculationResult>
     */
    public function missing(DpcCalculationRun $run): Collection
    {
        $remarks = $this->remarks($run);

        return $this->cirResults($run)->reject(fn (DpcCalculationResult $result): bool => $remarks->has($result->id))->values();
    }

    /** Why the proceeding may not go on for want of CIR remarks, or null. */
    public function refusal(DpcCalculationRun $run): ?string
    {
        $missing = $this->missing($run);

        return $missing->isEmpty() ? null : (string) __('proceeding.cir.remarks_missing', ['names' => $missing->pluck('officer_name')->implode(', ')]);
    }

    /**
     * The DPC Chairman's remark on one CIR candidate of the run; written again, it
     * replaces the earlier one until the result is approved.
     *
     * @throws WorkflowException
     */
    public function save(DpcCalculationRun $run, DpcCalculationResult $result, User $chairman, string $remarks): DpcCirRemark
    {
        $proposal = $run->proposal;
        if ($proposal === null || ! app(SealedCoverService::class)->isDpcChairman($proposal, $chairman)) {
            throw new WorkflowException((string) __('proceeding.cir.only_dpc_chairman'));
        }
        if ((int) $result->dpc_calculation_run_id !== (int) $run->id || $result->status() !== RemarkCode::Circulation) {
            throw new WorkflowException((string) __('proceeding.cir.not_cir'));
        }
        if (DpcProceeding::query()->where('dpc_proposal_id', $proposal->id)->where('status', DpcProceedingStatus::ResultApproved->value)->exists()) {
            throw new WorkflowException((string) __('proceeding.cir.closed'));
        }
        $remarks = trim($remarks);
        if ($remarks === '') {
            throw new WorkflowException((string) __('proceeding.cir.remark_required'));
        }

        $saved = DpcCirRemark::query()->updateOrCreate(
            ['dpc_calculation_result_id' => $result->id],
            ['dpc_proposal_id' => $proposal->id, 'dpc_calculation_run_id' => $run->id, 'remarks' => $remarks, 'user_id' => $chairman->id],
        );

        $this->timeline->record('dpc_result.cir_remark', $proposal, sprintf('%s recorded the CIR remark on %s', $chairman->name, $result->officer_name), [
            'dpc_calculation_result_id' => $result->id,
        ], $chairman);

        return $saved;
    }
}
