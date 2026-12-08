<?php

declare(strict_types=1);

namespace App\Domain\PreDpc\Services;

use App\Domain\Allotment\Models\ProposalAllotment;
use App\Domain\Allotment\Services\ProposalAllotmentService;
use App\Domain\Authentication\Models\User;
use App\Domain\Dpc\Models\VacancyPosition;
use App\Domain\Dpc\Services\VacancyMasterService;
use App\Domain\PreDpc\Enums\PreDpcStatus;
use App\Domain\PreDpc\Models\PreDpcProposal;
use App\Domain\UserManagement\Services\DepartmentUserAuthority;
use App\Enums\Role;

/**
 * The Pre-DPC and its Vacancy Management record as one task in Pending With You
 * (2026-11-19): the AO's to prepare and submit together, the AH's to approve or
 * return together.
 */
final class PreDpcPendingService
{
    public function __construct(
        private readonly ProposalAllotmentService $allotments,
        private readonly VacancyMasterService $vacancies,
    ) {}

    /**
     * @return list<array{proposal: PreDpcProposal, vacancy: VacancyPosition|null, task: string}>
     */
    public function pendingWith(User $user): array
    {
        $entries = [];

        // The Department Admin prepares and sends (business decision, 2026-12-08):
        // the department's drafts and those the AO sent back.
        if (app(DepartmentUserAuthority::class)->isDepartmentAdmin($user)) {
            $mine = PreDpcProposal::query()->where('department_id', $user->department_id)
                ->whereIn('status', [PreDpcStatus::Draft->value, PreDpcStatus::Returned->value])
                ->with('promotionToPost')->orderBy('id')->get();

            foreach ($mine as $proposal) {
                $task = $proposal->status === PreDpcStatus::Returned
                    ? __('predpc.pending.da_returned', ['remarks' => (string) $proposal->return_remarks])
                    : __('predpc.pending.da_prepare');
                $entries[] = ['proposal' => $proposal, 'vacancy' => $this->vacancies->recordForPreDpc($proposal), 'task' => (string) $task];
            }
        }

        // The allotted AO accepts what was sent, or sends it back.
        $ids = ProposalAllotment::query()->current()->whereNull('held_at')->whereNotNull('pre_dpc_proposal_id')
            ->where('ao_user_id', $user->id)
            ->pluck('pre_dpc_proposal_id');

        $sent = PreDpcProposal::query()->whereIn('id', $ids)
            ->where('status', PreDpcStatus::Submitted->value)
            ->with('promotionToPost')->orderBy('id')->get();

        foreach ($sent as $proposal) {
            if (! $this->allotments->isAllotted($user, $proposal, Role::AuthorizedOfficer)) {
                continue;
            }

            $task = $proposal->wasSentByDepartmentAdmin() ? __('predpc.pending.ao_accept') : __('predpc.pending.ao_send_back_only');
            $entries[] = ['proposal' => $proposal, 'vacancy' => $this->vacancies->recordForPreDpc($proposal), 'task' => (string) $task];
        }

        return $entries;
    }
}
