<?php

declare(strict_types=1);

namespace App\Domain\PreDpc\Policies;

use App\Domain\Allotment\Services\ProposalAllotmentService;
use App\Domain\Authentication\Models\User;
use App\Domain\PreDpc\Enums\PreDpcStatus;
use App\Domain\PreDpc\Models\PreDpcProposal;
use App\Domain\PreDpc\Services\PreDpcCorrectionService;
use App\Domain\UserManagement\Services\DepartmentUserAuthority;
use App\Enums\Role;

/**
 * Who may act on a Pre-DPC proposal (PPT S7–S11).
 *
 * **TD-26, closed 2026-08-18.** M3 predates the architect ruling of 2026-08-13
 * that authorization lives in Policies from M4 onward, so its rules were spelled
 * out twice: `abort_unless(...)` in the controller and `$isAO` / `hasRole(...)`
 * in the Blade views. Both were enforced — this was never a security gap — but
 * two statements of one rule is the shape that lets a screen drift from the
 * check behind it, which is precisely the defect class the 2026-08-18 visibility
 * sweep was cleaning up. **The view now asks this class the same question the
 * controller asks it.**
 *
 * **Two independent axes, deliberately kept separate.**
 *
 * 1. **The department boundary.** Every ability below is scoped to the actor's
 *    own department. A Pre-DPC belongs to the department that filed it, and no
 *    other department may read it, let alone act on it.
 * 2. **The two-level split (S7).** *"यह प्रविष्ठी डी.पी.सी. हेतु अधिकृत अधिकारी
 *    द्वारा की जाएगी एवं प्रशासकीय प्रमुख द्वारा प्रविष्ठी का अनुमोदन किया
 *    जाएगा"* — the entry is made by the **Authorized Officer** and approved by
 *    the **Administrative Head**. An AH who authored the proposal would be
 *    approving their own work, so authoring and approving are disjoint here,
 *    not merely ordered.
 *
 * **Workflow state is checked by the workflow engine, not here** — with one
 * exception, `update`, because that is the ability the *screen* needs in order
 * to decide whether to offer an Edit button at all. Every other transition is
 * refused by `WorkflowEngine::assertAllowed()` with a message that says which
 * transition was attempted from which state, which is more use to the user than
 * a bare 403.
 *
 * 3. **The allotment (2026-10-26, docs/plans/PROPOSAL-ALLOTMENT-PLAN.md).** A
 *    Pre-DPC is the work of the one AO and one AH the Department Admin allotted
 *    to it — not of every AO and AH of the department. An officer who is not
 *    allotted does not see it at all (A3); a proposal with no allotment waits for
 *    the Department Admin (A4). The Department Admin opens a Pre-DPC (A1), and
 *    reads every one of the department's proposals, but never prepares or
 *    approves one.
 */
class PreDpcProposalPolicy
{
    public function __construct(private readonly ProposalAllotmentService $allotments) {}

    public function viewAny(User $user): bool
    {
        // The list is scoped by allotment, in any department (2026-10-27). The
        // Administrative Head has no Pre-DPC access at all (business decision,
        // 2026-12-16): the AH works on the DPC only.
        return $user->hasRole(Role::AuthorizedOfficer->value);
    }

    /**
     * The allotted AO (A3) once the Department Admin has sent it (2026-12-15:
     * isAllotted() reads an unsent Pre-DPC's allotment as conferring nothing), and
     * the department's Department Admin throughout. Not the Administrative Head —
     * no list, detail, read-only page or direct URL (business decision, 2026-12-16).
     */
    public function view(User $user, PreDpcProposal $proposal): bool
    {
        return $this->allotments->isAllotted($user, $proposal, Role::AuthorizedOfficer) || $this->isItsDepartmentAdmin($user, $proposal);
    }

    /**
     * Opening a Pre-DPC is the Department Admin's (A1): the DPC year and the
     * promotion-to post, with the AO and AH allotted in the same step.
     */
    public function create(User $user): bool
    {
        return app(DepartmentUserAuthority::class)->isDepartmentAdmin($user);
    }

    /**
     * The derived pay scale, class and qualifying service the form fills in — asked
     * by the AO preparing a Pre-DPC.
     */
    public function derive(User $user): bool
    {
        // The endpoint answers only for departments the officer is allotted in, or
        // the Department Admin's own.
        return $user->hasRole(Role::AuthorizedOfficer->value) || app(DepartmentUserAuthority::class)->isDepartmentAdmin($user);
    }

    /**
     * Filling the Pre-DPC in: the Department Admin prepares the whole of it, its CR
     * Rule and Vacancy Management included (business decision, 2026-12-08). The
     * allotted AO reads it, and accepts it or sends it back; the AO no longer edits.
     */
    public function update(User $user, PreDpcProposal $proposal): bool
    {
        return $proposal->status->isEditable() && $this->isItsDepartmentAdmin($user, $proposal);
    }

    /**
     * The Department Admin signs and sends it to the allotted AO (2026-12-08).
     */
    public function submit(User $user, PreDpcProposal $proposal): bool
    {
        return $this->update($user, $proposal);
    }

    public function cancel(User $user, PreDpcProposal $proposal): bool
    {
        return $this->update($user, $proposal);
    }

    public function delete(User $user, PreDpcProposal $proposal): bool
    {
        return $this->isItsDepartmentAdmin($user, $proposal)
            && $proposal->status === PreDpcStatus::Draft;
    }

    /**
     * A new version of an approved Pre-DPC is the Department Admin's to prepare — only
     * while its AO has sent it back for correction (confirmed workflow, 2026-12-16:
     * the AO controls the correction), and once per request.
     */
    public function amend(User $user, PreDpcProposal $proposal): bool
    {
        $corrections = app(PreDpcCorrectionService::class);

        return $this->isItsDepartmentAdmin($user, $proposal)
            && $proposal->status->value === 'approved'
            && $corrections->openFor($proposal) !== null
            && $corrections->liveAmendment($proposal) === null;
    }

    /** The allotted AO sends the accepted Pre-DPC back to the Department Admin for correction. */
    public function requestCorrection(User $user, PreDpcProposal $proposal): bool
    {
        return app(PreDpcCorrectionService::class)->requestRefusal($proposal, $user) === null;
    }

    /** …and withdraws that request before the Department Admin sends an amendment. */
    public function withdrawCorrection(User $user, PreDpcProposal $proposal): bool
    {
        $corrections = app(PreDpcCorrectionService::class);

        return $this->allotments->isAllotted($user, $proposal, Role::AuthorizedOfficer)
            && $corrections->openFor($proposal) !== null
            && $corrections->liveAmendment($proposal) === null;
    }

    /**
     * The allotted AO accepts what the Department Admin sent (2026-12-08). A Pre-DPC
     * the AO itself submitted before the change is not the AO's to accept: it can
     * only be sent back to the Department Admin.
     */
    public function approve(User $user, PreDpcProposal $proposal): bool
    {
        return $this->allotments->isAllotted($user, $proposal, Role::AuthorizedOfficer)
            && $proposal->status->value === 'submitted'
            && $proposal->wasSentByDepartmentAdmin();
    }

    /**
     * The AO's Agree on a section of what was sent (2026-12-16): whoever may accept it.
     */
    public function agree(User $user, PreDpcProposal $proposal): bool
    {
        return $this->approve($user, $proposal);
    }

    /**
     * The allotted AO sends back to the Department Admin what was sent (2026-12-08).
     */
    public function return(User $user, PreDpcProposal $proposal): bool
    {
        // Only what was sent (2026-12-08): a draft is the Department Admin's to finish,
        // including one an AO had started before.
        return $this->allotments->isAllotted($user, $proposal, Role::AuthorizedOfficer)
            && $proposal->status->value === 'submitted';
    }

    public function downloadSignature(User $user, PreDpcProposal $proposal): bool
    {
        return $this->view($user, $proposal);
    }

    private function isItsDepartmentAdmin(User $user, PreDpcProposal $proposal): bool
    {
        return app(DepartmentUserAuthority::class)->isDepartmentAdmin($user)
            && $user->department_id === $proposal->department_id;
    }
}
