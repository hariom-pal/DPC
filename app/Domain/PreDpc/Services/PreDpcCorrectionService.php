<?php

declare(strict_types=1);

namespace App\Domain\PreDpc\Services;

use App\Domain\Allotment\Services\ProposalAllotmentService;
use App\Domain\Authentication\Models\User;
use App\Domain\Dpc\Enums\DpcProposalStatus;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Dpc\Services\DpcProposalService;
use App\Domain\Dpc\Services\VacancyMasterService;
use App\Domain\Notification\Models\UserNewItem;
use App\Domain\Notification\Services\NewItemTracker;
use App\Domain\PreDpc\Enums\PreDpcStatus;
use App\Domain\PreDpc\Models\PreDpcCorrectionRequest;
use App\Domain\PreDpc\Models\PreDpcProposal;
use App\Domain\Shared\Services\ActivityTimelineService;
use App\Domain\Shared\Workflow\WorkflowException;
use App\Domain\UserManagement\Models\UserDepartmentAssignment;
use App\Enums\Role;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Correction of an approved Pre-DPC (confirmed workflow, 2026-12-16).
 *
 * The AO controls it: the AO sends the accepted Pre-DPC back to the Department
 * Admin with a reason, and only then may the Department Admin open its amendment.
 * The amendment goes the ordinary way — sent by the Department Admin, two Agrees
 * and Accept with eSign by the AO — and on that Accept the request closes and the
 * DPC raised from the corrected order moves onto it and is calculated again
 * ({@see DpcProposalService::adoptAmendedPreDpc()}).
 *
 * The AH has no part in it. While a request is open the DPC cannot be sent to the
 * AH ({@see blocksDpc()}), and a request cannot be raised while a DPC on the order
 * is out of the AO's hands — with the AH, CGPSC or the committee: the AO takes it
 * back first.
 */
class PreDpcCorrectionService
{
    public function __construct(
        private readonly ProposalAllotmentService $allotments,
        private readonly ActivityTimelineService $timeline,
    ) {}

    public function openFor(PreDpcProposal $proposal): ?PreDpcCorrectionRequest
    {
        return PreDpcCorrectionRequest::query()
            ->where('pre_dpc_proposal_id', $proposal->id)
            ->open()
            ->latest('id')
            ->first();
    }

    /** The open request on the order the DPC runs on, if any. */
    public function openForDpc(DpcProposal $proposal): ?PreDpcCorrectionRequest
    {
        return $proposal->pre_dpc_proposal_id === null ? null : PreDpcCorrectionRequest::query()
            ->where('pre_dpc_proposal_id', $proposal->pre_dpc_proposal_id)
            ->open()
            ->latest('id')
            ->first();
    }

    /** Why the DPC may not go to the AH now, or null when it may. */
    public function blocksDpc(DpcProposal $proposal): ?string
    {
        return $this->openForDpc($proposal) === null ? null : (string) __('predpc.correction.errors.dpc_blocked');
    }

    /**
     * The DPCs raised from this order that a change to it still reaches: not
     * cancelled, not completed, and without a CGPSC result.
     *
     * @return Collection<int, DpcProposal>
     */
    public function liveDpcs(PreDpcProposal $proposal): Collection
    {
        $vacancies = app(VacancyMasterService::class);

        return DpcProposal::query()
            ->where('pre_dpc_proposal_id', $proposal->id)
            ->where('status', '!=', DpcProposalStatus::Cancelled->value)
            ->get()
            ->reject(fn (DpcProposal $dpc): bool => $vacancies->resultIsOut($dpc))
            ->values();
    }

    /** Why this user may not send the order back for correction now, or null when they may. */
    public function requestRefusal(PreDpcProposal $proposal, ?User $actor): ?string
    {
        return match (true) {
            ! $this->allotments->isAllotted($actor, $proposal, Role::AuthorizedOfficer) => (string) __('predpc.correction.errors.not_ao'),
            $proposal->status !== PreDpcStatus::Approved || ! $proposal->isActive() => (string) __('predpc.correction.errors.not_in_force'),
            $this->openFor($proposal) !== null => (string) __('predpc.correction.errors.already_open'),
            $this->liveDpcs($proposal)->contains(fn (DpcProposal $dpc): bool => ! $dpc->status->isEditable()) => (string) __('predpc.correction.errors.dpc_not_with_ao'),
            default => null,
        };
    }

    public function request(PreDpcProposal $proposal, User $actor, string $reason): PreDpcCorrectionRequest
    {
        if (trim($reason) === '') {
            throw new WorkflowException((string) __('predpc.correction.errors.reason_required'));
        }

        return DB::transaction(function () use ($proposal, $actor, $reason): PreDpcCorrectionRequest {
            $locked = PreDpcProposal::query()->whereKey($proposal->id)->lockForUpdate()->firstOrFail();
            $refusal = $this->requestRefusal($locked, $actor);

            if ($refusal !== null) {
                throw new WorkflowException($refusal);
            }

            $request = PreDpcCorrectionRequest::query()->create([
                'pre_dpc_proposal_id' => $locked->id,
                'requested_by' => $actor->id,
                'reason' => trim($reason),
                'requested_at' => now(),
            ]);

            $this->timeline->record('pre_dpc.correction_requested', $locked, sprintf('Sent to the Department Admin for correction by %s', $actor->name), ['reason' => trim($reason), 'request' => $request->id], $actor);

            // NEW for the department's Department Admins until they open the Pre-DPC.
            foreach ($this->departmentAdminIds((int) $locked->department_id) as $userId) {
                app(NewItemTracker::class)->flag($userId, $locked, UserNewItem::PRE_DPC_CORRECTION, 'c'.$request->id, (string) $locked->pre_dpc_number, route('pre-dpc.show', $locked));
            }

            return $request;
        });
    }

    /** The AO withdraws a request the Department Admin has not yet answered with a sent amendment. */
    public function withdraw(PreDpcProposal $proposal, User $actor): void
    {
        DB::transaction(function () use ($proposal, $actor): void {
            $request = PreDpcCorrectionRequest::query()->where('pre_dpc_proposal_id', $proposal->id)->open()->lockForUpdate()->latest('id')->first();

            if ($request === null) {
                throw new WorkflowException((string) __('predpc.correction.errors.none_open'));
            }

            if (! $this->allotments->isAllotted($actor, $proposal, Role::AuthorizedOfficer)) {
                throw new WorkflowException((string) __('predpc.correction.errors.not_ao'));
            }

            if ($this->liveAmendment($proposal) !== null) {
                throw new WorkflowException((string) __('predpc.correction.errors.amendment_in_progress'));
            }

            $request->forceFill(['closed_at' => now(), 'outcome' => PreDpcCorrectionRequest::WITHDRAWN, 'closed_by' => $actor->id])->save();
            $this->timeline->record('pre_dpc.correction_withdrawn', $proposal, sprintf('Correction request withdrawn by %s', $actor->name), ['request' => $request->id], $actor);
        });
    }

    /** The Department Admin opened the amendment: it answers the open request. */
    public function attachAmendment(PreDpcProposal $parent, PreDpcProposal $amendment): void
    {
        PreDpcCorrectionRequest::query()
            ->where('pre_dpc_proposal_id', $parent->id)
            ->open()
            ->update(['amendment_id' => $amendment->id]);
    }

    /** The AO accepted the corrected order: the request on the order it replaces closes. */
    public function closeAccepted(PreDpcProposal $amendment, User $actor): void
    {
        if ($amendment->parent_version_id === null) {
            return;
        }

        PreDpcCorrectionRequest::query()
            ->where('pre_dpc_proposal_id', $amendment->parent_version_id)
            ->open()
            ->update(['closed_at' => now(), 'outcome' => PreDpcCorrectionRequest::ACCEPTED, 'closed_by' => $actor->id, 'amendment_id' => $amendment->id, 'updated_at' => now()]);
    }

    /** An amendment of the order still being prepared, sent, or sent back. */
    public function liveAmendment(PreDpcProposal $proposal): ?PreDpcProposal
    {
        return PreDpcProposal::query()
            ->where('parent_version_id', $proposal->id)
            ->whereIn('status', [PreDpcStatus::Draft->value, PreDpcStatus::Returned->value, PreDpcStatus::Submitted->value])
            ->latest('id')
            ->first();
    }

    /**
     * @return list<int>
     */
    private function departmentAdminIds(int $departmentId): array
    {
        return UserDepartmentAssignment::query()->current()
            ->where('department_id', $departmentId)
            ->where('role', Role::DepartmentAdmin->value)
            ->pluck('user_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }
}
