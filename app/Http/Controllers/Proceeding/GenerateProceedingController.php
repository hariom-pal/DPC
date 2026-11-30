<?php

declare(strict_types=1);

namespace App\Http\Controllers\Proceeding;

use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Proceeding\Services\CommitteeSittingService;
use App\Domain\Proceeding\Services\GenerateProceedingService;
use App\Domain\Proceeding\Services\ProceedingCalculationService;
use App\Domain\Proceeding\Services\SealedCoverService;
use App\Domain\Shared\Workflow\WorkflowException;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The page Generate Proceeding opens (MoM of 27 November 2026, point 12): the result,
 * the CIR remarks, the instructions, the remark, "None of the Above" — and
 * "Karyawahi Vivran". Read by the committee; acted on by the DPC Chairman alone.
 */
class GenerateProceedingController extends Controller
{
    public function __construct(private readonly GenerateProceedingService $generate) {}

    public function show(Request $request, DpcProposal $dpcProposal): View|RedirectResponse
    {
        abort_unless(app(CommitteeSittingService::class)->isSeatedOn($dpcProposal, $request->user()), 403);

        $proceeding = $this->generate->current($dpcProposal);
        $run = $proceeding !== null ? app(ProceedingCalculationService::class)->latestRun($proceeding) : null;
        if ($proceeding === null || $run === null) {
            return redirect()->route('sitting.show', $dpcProposal)->withErrors(['calculate' => __('proceeding.generate.generate_first')]);
        }

        return view('proceedings.generate', [
            'proposal' => $dpcProposal,
            'proceeding' => $proceeding,
            'run' => $run->load('results'),
            'stale' => app(ProceedingCalculationService::class)->isStale($proceeding),
            'instructions' => $this->generate->instructions(),
            'karyavahi' => $this->generate->currentRequest($proceeding),
            'isDpcChairman' => app(SealedCoverService::class)->isDpcChairman($dpcProposal, $request->user()),
        ]);
    }

    public function karyavahi(Request $request, DpcProposal $dpcProposal): RedirectResponse
    {
        abort_unless(app(CommitteeSittingService::class)->isSeatedOn($dpcProposal, $request->user()), 403);
        $proceeding = $this->generate->current($dpcProposal) ?? abort(404);

        $data = $request->validate([
            'instructions' => ['nullable', 'array'],
            'instructions.*' => ['integer'],
            'none_of_the_above' => ['nullable', 'boolean'],
            'karyavahi_remarks' => ['nullable', 'string', 'max:20000'],
        ]);

        try {
            $this->generate->requestKaryavahi(
                $proceeding,
                $request->user(),
                array_map('intval', (array) ($data['instructions'] ?? [])),
                (bool) ($data['none_of_the_above'] ?? false),
                $data['karyavahi_remarks'] ?? null,
            );
        } catch (WorkflowException $e) {
            return back()->withInput()->withErrors(['karyavahi' => $e->getMessage()]);
        }

        return redirect()->route('sitting.proceeding', $dpcProposal)->with('status', __('proceeding.generate.karyavahi_requested'));
    }
}
