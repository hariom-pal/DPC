<?php

declare(strict_types=1);

namespace App\Domain\Proceeding\Services;

use App\Domain\Cgpsc\Models\DpcAllotment;
use App\Domain\Dpc\Models\DpcProposal;

/**
 * The committee members' view of an allotted DPC.
 *
 * As soon as the CGPSC Chairman allots a DPC, every member of its committee sees it,
 * with the same details the Secretary sees (MoM of 27 November 2026, point 11). Until
 * then it is not the committee's, and no member sees it. This replaces the DPC
 * Chairman opening it to the members (2026-11-24).
 */
final class MemberViewService
{
    public function allotment(DpcProposal $proposal): ?DpcAllotment
    {
        return DpcAllotment::query()->where('dpc_proposal_id', $proposal->id)->current()->latest('id')->first();
    }

    /** Whether the committee members may see the DPC now: once it is allotted. */
    public function isActive(DpcProposal $proposal): bool
    {
        return $this->allotment($proposal) !== null;
    }
}
