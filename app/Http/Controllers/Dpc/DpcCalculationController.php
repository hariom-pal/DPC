<?php

declare(strict_types=1);

namespace App\Http\Controllers\Dpc;

use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Eligibility\Models\DpcCalculationRun;
use App\Domain\Eligibility\Services\ExplainCalculationService;
use App\Domain\Proceeding\Services\CalculationGate;
use App\Domain\Proceeding\Services\CirRemarkService;
use App\Domain\Proceeding\Services\GenerateProceedingService;
use App\Domain\Shared\Workflow\WorkflowException;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * CALCULATE and calculation history (PPT S17/S18/S33) — M5 Phase 4.
 *
 * Authorization reuses M4's existing `view` ability on the parent proposal.
 * Running a calculation is deliberately **not** gated on `update`: a
 * calculation never mutates the proposal — it writes separate, immutable
 * evidence — and the Commission calculates *after* a proposal is submitted,
 * when the proposal itself is no longer editable. Gating on `update` would
 * make the engine unusable at exactly the point it is needed.
 *
 * Runs are addressed by **UUID only** (architect Decision 5); the
 * auto-increment id never appears in a URL. Individual officers within a run
 * are addressed by their serial number on the evaluation chart — business
 * data already printed on the PPT, not a database identifier.
 */
class DpcCalculationController extends Controller
{
    public function __construct(
        private readonly ExplainCalculationService $explanations,
    ) {}

    /**
     * Calculation history for a proposal, newest first. Every run ever
     * executed is listed — none is ever replaced, so the history is the
     * record of what the Commission could have acted on.
     */
    public function index(Request $request, DpcProposal $dpcProposal): View
    {
        $this->authorize('viewCalculation', $dpcProposal);

        return view('dpc-proposals.calculations.index', [
            'proposal' => $dpcProposal,
            // Queried directly rather than through a relation on DpcProposal:
            // M4 is architecture-frozen, and M5 has no business adding methods
            // to its models to make its own screens convenient.
            'runs' => DpcCalculationRun::query()
                ->where('dpc_proposal_id', $dpcProposal->id)
                ->with('executedBy')
                ->latest('executed_at')
                ->paginate(20),
        ]);
    }

    /**
     * Generate Proceeding (MoM of 27 November 2026, point 12): Calculate's place on the
     * DPC Chairman's sitting, the same gate and the same calculation, run inside the
     * sitting's proceeding (opened when none is). Then the proceeding's own page.
     */
    public function store(Request $request, DpcProposal $dpcProposal): RedirectResponse
    {
        // The DPC Chairman alone, once every member has agreed (2026-11-18).
        $this->authorize('viewCalculation', $dpcProposal);

        try {
            $run = app(GenerateProceedingService::class)->generate($dpcProposal, $request->user(), $request);
        } catch (WorkflowException $e) {
            return redirect()->route('sitting.show', $dpcProposal)->withErrors(['calculate' => $e->getMessage()]);
        }

        // Within the sitting's proceeding: its page. Without one (no sitting scheduled),
        // the calculation's own page, as before.
        return (int) app(CalculationGate::class)->proceeding($dpcProposal)?->latest_calculation_run_id === (int) $run->id
            ? redirect()->route('sitting.proceeding', $dpcProposal)->with('status', __('proceeding.generate.generated'))
            : redirect()->route('dpc-proposals.calculations.show', [$dpcProposal, $run->uuid])->with('status', __('messages.flash.calculation_complete'));
    }

    public function show(Request $request, DpcProposal $dpcProposal, DpcCalculationRun $calculationRun): View
    {
        $this->authorize('viewCalculation', $dpcProposal);
        $this->assertBelongsTo($dpcProposal, $calculationRun);

        $calculationRun->load('executedBy', 'results');

        return view('dpc-proposals.calculations.show', [
            'proposal' => $dpcProposal,
            'run' => $calculationRun,
            'runExplanation' => $this->explanations->explainRun($calculationRun),
            'mainList' => $calculationRun->mainList()->get(),
            'waitingList' => $calculationRun->waitingList()->get(),
            'allResults' => $calculationRun->results,
        ]);
    }

    /**
     * The DPC Chairman's remark on one CIR candidate of this calculation (MoM of
     * 27 November 2026, point 10). The service holds the rule; this only routes.
     */
    public function cirRemark(Request $request, DpcProposal $dpcProposal, DpcCalculationRun $calculationRun, int $sn): RedirectResponse
    {
        $this->authorize('viewCalculation', $dpcProposal);
        $this->assertBelongsTo($dpcProposal, $calculationRun);
        $result = $calculationRun->results()->where('sn', $sn)->firstOrFail();

        $data = $request->validate(['cir_remarks' => ['required', 'string']], ['cir_remarks.required' => __('proceeding.cir.remark_required')]);

        try {
            app(CirRemarkService::class)->save($calculationRun, $result, $request->user(), (string) $data['cir_remarks']);
        } catch (WorkflowException $e) {
            return back()->withInput()->withErrors(['cir_remarks_'.$sn => $e->getMessage()]);
        }

        return back()->with('status', __('proceeding.cir.saved', ['name' => $result->officer_name]));
    }

    /**
     * Explain Result for one officer (architect Decision 4 — an official
     * system capability). Addressed by the officer's serial number within the
     * run, never by a database id.
     */
    public function explain(Request $request, DpcProposal $dpcProposal, DpcCalculationRun $calculationRun, int $sn): View
    {
        $this->authorize('viewCalculation', $dpcProposal);
        $this->assertBelongsTo($dpcProposal, $calculationRun);

        $result = $calculationRun->results()->where('sn', $sn)->firstOrFail();

        return view('dpc-proposals.calculations.explain', [
            'proposal' => $dpcProposal,
            'run' => $calculationRun,
            'result' => $result,
            'explanation' => $this->explanations->explainResult($result),
        ]);
    }

    private function assertBelongsTo(DpcProposal $proposal, DpcCalculationRun $run): void
    {
        abort_unless($run->dpc_proposal_id === $proposal->id, 404);
    }
}
