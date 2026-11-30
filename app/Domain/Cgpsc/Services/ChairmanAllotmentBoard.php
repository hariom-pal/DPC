<?php

declare(strict_types=1);

namespace App\Domain\Cgpsc\Services;

use App\Domain\Cgpsc\Models\DpcAllotment;
use App\Domain\Dpc\Enums\DpcProposalStatus;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Proceeding\Enums\DpcProceedingStatus;
use App\Domain\Proceeding\Models\DpcProceeding;
use Illuminate\Support\Collection;

/**
 * The CGPSC Chairman's dashboard (MoM of 27 November 2026, point 6): the DPCs forwarded
 * to the Commission — Pending for Allotment; Allotted, either In Process or Completed;
 * and, on their own, Cancelled.
 *
 * Completed is a DPC whose result the Commission approved. Cancelled is a forwarded DPC
 * cancelled after it reached the Commission: its sitting cancelled by the Commission,
 * or the proposal itself cancelled. Every other allotted DPC is In Process; a DPC whose
 * allotment lapsed or was declined is pending allotment again.
 */
final class ChairmanAllotmentBoard
{
    /**
     * @return array{pending: Collection<int, DpcProposal>, in_process: Collection<int, DpcProposal>, completed: Collection<int, DpcProposal>, cancelled: Collection<int, DpcProposal>, allotments: Collection<int, DpcAllotment>}
     */
    public function lists(): array
    {
        $proposals = DpcProposal::query()
            ->whereIn('status', [DpcProposalStatus::Approved->value, DpcProposalStatus::Cancelled->value])
            ->whereNotNull('forwarded_at')
            ->with('department', 'promotionFromPost', 'promotionToPost')
            ->orderBy('forwarded_at')
            ->get();

        $allotments = DpcAllotment::query()
            ->whereIn('dpc_proposal_id', $proposals->pluck('id'))
            ->current()
            ->with('allottee')
            ->get()
            ->keyBy('dpc_proposal_id');

        // The latest proceeding of each DPC decides Completed or Cancelled.
        $latest = DpcProceeding::query()
            ->whereIn('dpc_proposal_id', $proposals->pluck('id'))
            ->orderBy('id')
            ->get()
            ->keyBy('dpc_proposal_id');
        $proceedingIs = fn (DpcProposal $p, DpcProceedingStatus $status): bool => $latest->get($p->id)?->status === $status;

        $cancelled = $proposals->filter(fn (DpcProposal $p): bool => $p->status === DpcProposalStatus::Cancelled || $proceedingIs($p, DpcProceedingStatus::Cancelled));
        $live = $proposals->diff($cancelled);
        $allotted = $live->filter(fn (DpcProposal $p): bool => $allotments->has($p->id));

        return [
            'pending' => $live->reject(fn (DpcProposal $p): bool => $allotments->has($p->id))->values(),
            'in_process' => $allotted->reject(fn (DpcProposal $p): bool => $proceedingIs($p, DpcProceedingStatus::ResultApproved))->values(),
            'completed' => $allotted->filter(fn (DpcProposal $p): bool => $proceedingIs($p, DpcProceedingStatus::ResultApproved))->values(),
            'cancelled' => $cancelled->values(),
            'allotments' => $allotments,
        ];
    }
}
