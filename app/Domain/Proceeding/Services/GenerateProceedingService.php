<?php

declare(strict_types=1);

namespace App\Domain\Proceeding\Services;

use App\Domain\Authentication\Models\User;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Eligibility\Models\DpcCalculationRun;
use App\Domain\Eligibility\Services\DpcCalculationService;
use App\Domain\Master\Models\ProceedingInstruction;
use App\Domain\Proceeding\Models\DpcKaryavahiRequest;
use App\Domain\Proceeding\Models\DpcProceeding;
use App\Domain\Shared\Services\ActivityTimelineService;
use App\Domain\Shared\Workflow\WorkflowException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Generate Proceeding (MoM of 27 November 2026, point 12, as clarified on 30 November
 * 2026).
 *
 * It takes Calculate's place on the DPC Chairman's sitting: the same gate (the DPC
 * Chairman, at the sitting, once every member has agreed), and the same calculation,
 * unchanged — run inside the sitting's proceeding, which it opens when none is open.
 * Then the DPC Chairman, on the proceeding's own page, writes each CIR remark, ticks
 * the instructions the CGPSC Admin keeps (or "None of the Above"), may add a remark,
 * and presses "Karyawahi Vivran".
 */
final class GenerateProceedingService
{
    public function __construct(
        private readonly CalculationGate $gate,
        private readonly ProceedingService $proceedings,
        private readonly ProceedingCalculationService $calculations,
        private readonly CirRemarkService $cir,
        private readonly ActivityTimelineService $timeline,
    ) {}

    /**
     * Generate Proceeding: open the sitting's proceeding if none is, and calculate in it.
     *
     * @throws WorkflowException
     */
    public function generate(DpcProposal $proposal, User $chairman, Request $request): DpcCalculationRun
    {
        $run = $this->gate->calculateUnderLock($proposal, $chairman, function () use ($proposal, $chairman, $request) {
            if ($this->karyavahiGenerated($proposal)) {
                return (string) __('proceeding.generate.documents_made');
            }
            $proceeding = $this->gate->proceeding($proposal) ?? $this->openIfPossible($proposal, $chairman, $request);

            // Where no proceeding can be opened (no sitting scheduled), the calculation
            // is made as Calculate made it, on the proposal alone.
            return $proceeding !== null
                ? $this->calculations->calculate($proceeding, $chairman)
                : app(DpcCalculationService::class)->calculate($proposal, $chairman);
        });

        if (is_string($run)) {
            throw new WorkflowException($run);
        }

        return $run;
    }

    private function openIfPossible(DpcProposal $proposal, User $chairman, Request $request): ?DpcProceeding
    {
        try {
            return $this->proceedings->open($proposal, $chairman, $request);
        } catch (WorkflowException) {
            return null;
        }
    }

    /** The open proceeding of the DPC and its latest calculation, or null. */
    public function current(DpcProposal $proposal): ?DpcProceeding
    {
        return $this->gate->proceeding($proposal);
    }

    /** @return Collection<int, ProceedingInstruction> */
    public function instructions(): Collection
    {
        return ProceedingInstruction::query()->offered()->get();
    }

    public function latestRequest(DpcProceeding $proceeding): ?DpcKaryavahiRequest
    {
        return DpcKaryavahiRequest::query()->where('dpc_proceeding_id', $proceeding->id)->latest('requested_at')->latest('id')->first();
    }

    /**
     * The Karyawahi Vivran request on the proceeding's latest calculation, or null —
     * one made on an earlier calculation no longer counts.
     */
    public function currentRequest(DpcProceeding $proceeding): ?DpcKaryavahiRequest
    {
        $request = $this->latestRequest($proceeding);

        return $request !== null && (int) $request->dpc_calculation_run_id === (int) $proceeding->latest_calculation_run_id ? $request : null;
    }

    /**
     * The DPC Chairman presses "Karyawahi Vivran".
     *
     * @param  list<int>  $instructionIds
     *
     * @throws WorkflowException
     */
    public function requestKaryavahi(DpcProceeding $proceeding, User $chairman, array $instructionIds, bool $noneOfTheAbove, ?string $remarks): DpcKaryavahiRequest
    {
        $proposal = $proceeding->proposal;
        if (! app(SealedCoverService::class)->isDpcChairman($proposal, $chairman)) {
            throw new WorkflowException((string) __('proceeding.generate.only_dpc_chairman'));
        }
        if (! $proceeding->isOpen()) {
            throw new WorkflowException((string) __('proceeding.generate.not_open'));
        }
        $run = $this->calculations->latestRun($proceeding);
        if ($run === null || $this->calculations->isStale($proceeding)) {
            throw new WorkflowException((string) __('proceeding.generate.generate_first'));
        }

        // The instructions are the CGPSC Admin's to configure; none, and nothing can be ticked.
        $offered = $this->instructions();
        if ($offered->isEmpty()) {
            throw new WorkflowException((string) __('proceeding.generate.instructions_not_configured'));
        }

        $instructionIds = array_values(array_unique(array_map('intval', $instructionIds)));
        if (array_diff($instructionIds, $offered->pluck('id')->all()) !== []) {
            throw new WorkflowException((string) __('proceeding.generate.unknown_instruction'));
        }
        // One or more instructions, or "None of the Above" alone.
        if ($instructionIds === [] && ! $noneOfTheAbove) {
            throw new WorkflowException((string) __('proceeding.generate.choose_one'));
        }
        if ($instructionIds !== [] && $noneOfTheAbove) {
            throw new WorkflowException((string) __('proceeding.generate.not_both'));
        }

        if (($cir = $this->cir->refusal($run)) !== null) {
            throw new WorkflowException($cir);
        }

        return DB::transaction(function () use ($proceeding, $run, $offered, $instructionIds, $noneOfTheAbove, $remarks, $chairman, $proposal): DpcKaryavahiRequest {
            $request = DpcKaryavahiRequest::query()->create([
                'dpc_proceeding_id' => $proceeding->id,
                'dpc_calculation_run_id' => $run->id,
                'instructions' => $offered->whereIn('id', $instructionIds)->map(fn (ProceedingInstruction $i): array => ['id' => $i->id, 'text_en' => $i->text_en, 'text_hi' => $i->text_hi])->values()->all(),
                'none_of_the_above' => $noneOfTheAbove,
                'remarks' => trim((string) $remarks) === '' ? null : trim((string) $remarks),
                'requested_by' => $chairman->id,
                'requested_at' => now(),
            ]);

            $this->timeline->record('dpc_result.karyavahi_requested', $proposal, sprintf('%s pressed Karyawahi Vivran', $chairman->name), [
                'proceeding_uuid' => $proceeding->uuid, 'run_uuid' => $run->uuid,
            ], $chairman);

            return $request;
        });
    }

    /** Whether the result documents are already made for this DPC's open proceeding (Phase 5). */
    private function karyavahiGenerated(DpcProposal $proposal): bool
    {
        $proceeding = $this->gate->proceeding($proposal);

        return $proceeding !== null && app(ResultDocumentService::class)->documents($proceeding)->isNotEmpty();
    }
}
