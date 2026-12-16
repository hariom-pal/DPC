<?php

declare(strict_types=1);

namespace App\Domain\PreDpc\Services;

use App\Domain\Authentication\Models\User;
use App\Domain\PreDpc\Models\PreDpcProposal;
use App\Domain\PreDpc\Models\PreDpcSectionAgreement;
use App\Domain\Shared\Workflow\WorkflowException;
use App\Domain\Shared\Workflow\WorkflowTransition;
use Illuminate\Support\Collection;

/**
 * The AO's two Agrees before Accept with eSign (business decision, 2026-12-16).
 *
 * The AO agrees to the Pre-DPC Details and to its Vacancy Management, each on its
 * own; Accept with eSign opens only when both are agreed for the send in front of
 * the AO. The send is identified by its own workflow transition, so when the
 * Department Admin sends again after a return the earlier Agrees no longer count
 * (they are kept, not deleted) and the AO agrees afresh. An Agree today and an
 * eSign later stand together as long as nothing was sent in between. Send Back
 * needs no Agree. Nothing here goes into the signed document.
 */
class PreDpcAgreementService
{
    /**
     * Which send of the Pre-DPC is in front of the AO: its latest `submit`
     * transition, or — for a Pre-DPC sent before transitions were kept — its
     * version and send time.
     */
    public function revisionKey(PreDpcProposal $proposal): string
    {
        $transition = WorkflowTransition::query()
            ->where('workflow', 'pre_dpc')
            ->where('subject_type', $proposal->getMorphClass())
            ->where('subject_id', $proposal->id)
            ->where('event', 'submit')
            ->max('id');

        return $transition !== null
            ? 't'.$transition
            : 'v'.$proposal->version.'@'.($proposal->submitted_at?->format('YmdHis') ?? '0');
    }

    /**
     * The Agrees this AO has given on the send in front of them, by section.
     *
     * @return Collection<string, PreDpcSectionAgreement>
     */
    public function agreements(PreDpcProposal $proposal, User $user): Collection
    {
        return PreDpcSectionAgreement::query()
            ->where('pre_dpc_proposal_id', $proposal->id)
            ->where('user_id', $user->id)
            ->where('revision_key', $this->revisionKey($proposal))
            ->get()
            ->keyBy('section');
    }

    /**
     * The sections still to be agreed on this send.
     *
     * @return list<string>
     */
    public function missing(PreDpcProposal $proposal, User $user): array
    {
        $agreed = $this->agreements($proposal, $user);

        return array_values(array_filter(PreDpcSectionAgreement::SECTIONS, fn (string $section): bool => ! $agreed->has($section)));
    }

    public function agree(PreDpcProposal $proposal, User $user, string $section): PreDpcSectionAgreement
    {
        if (! in_array($section, PreDpcSectionAgreement::SECTIONS, true)) {
            throw new WorkflowException((string) __('predpc.accept.unknown_section'));
        }

        return PreDpcSectionAgreement::query()->firstOrCreate(
            [
                'pre_dpc_proposal_id' => $proposal->id,
                'user_id' => $user->id,
                'revision_key' => $this->revisionKey($proposal),
                'section' => $section,
            ],
            ['version' => (int) $proposal->version, 'agreed_at' => now()],
        );
    }

    /**
     * Refuses Accept with eSign until both sections are agreed on this send.
     */
    public function assertAgreed(PreDpcProposal $proposal, User $user): void
    {
        if ($this->missing($proposal, $user) !== []) {
            throw new WorkflowException((string) __('predpc.accept.agree_both_first'));
        }
    }
}
