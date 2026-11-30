<?php

declare(strict_types=1);

namespace App\Http\Controllers\Proceeding;

use App\Domain\Proceeding\Enums\DpcProceedingStatus;
use App\Domain\Proceeding\Models\DpcProceeding;
use App\Domain\Proceeding\Models\DpcResultDocument;
use App\Domain\Proceeding\Services\ResultDocumentService;
use App\Domain\Proceeding\Services\SealedCoverService;
use App\Domain\Shared\Workflow\WorkflowException;
use App\Domain\Signature\Services\EsignGate;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\SignedActions\SignResultDocuments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The result documents of a DPC (2026-11-25): read by its committee and the Commission,
 * by the department once final; eSigned by each committee member. No role guard, for
 * the sitting's reason — a committee member may hold none; every action asks
 * ResultDocumentService.
 */
class ResultDocumentController extends Controller
{
    public function __construct(private readonly ResultDocumentService $documents) {}

    public function show(Request $request, DpcProceeding $proceeding, DpcResultDocument $document): Response
    {
        abort_unless($document->dpc_proceeding_id === $proceeding->id, 404);
        abort_unless($this->documents->mayView($proceeding, $request->user()), 403);

        try {
            $contents = $this->documents->contents($document);
        } catch (WorkflowException $e) {
            abort(409, $e->getMessage());
        }

        return response($contents, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$document->filename($document->final_path !== null).'"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** Each member's eSign on them all, through the eSign. */
    public function sign(Request $request, DpcProceeding $proceeding): RedirectResponse
    {
        abort_unless($this->documents->mayView($proceeding, $request->user()), 403);

        if (($refusal = $this->documents->signRefusal($proceeding, $request->user())) !== null) {
            return back()->withErrors(['result_documents' => $refusal]);
        }

        return app(EsignGate::class)->begin($request, $request->user(), SignResultDocuments::class, ['proceeding' => $proceeding->uuid]);
    }

    /**
     * Make the result documents (MoM of 27 November 2026, point 13): the Secretary,
     * CGPSC, on the DPC Chairman's Karyawahi Vivran, before the result is approved. A
     * result approved before that order, whose documents could not be made, is made
     * as it was — by its DPC Chairman or the member who conducted it.
     */
    public function generate(Request $request, DpcProceeding $proceeding): RedirectResponse
    {
        $user = $request->user();
        $approvedBefore = $proceeding->status === DpcProceedingStatus::ResultApproved;
        abort_unless($approvedBefore
            ? ($proceeding->conducted_by === $user->id || app(SealedCoverService::class)->isDpcChairman($proceeding->proposal, $user))
            : $user->hasRole(Role::Secretary->value), 403);

        try {
            $this->documents->generate($proceeding, $user);
        } catch (WorkflowException $e) {
            return back()->withErrors(['result_documents' => $e->getMessage()]);
        }

        return back()->with('status', __($approvedBefore ? 'proceeding.result_documents.generated' : 'proceeding.karyavahi.generated'));
    }
}
