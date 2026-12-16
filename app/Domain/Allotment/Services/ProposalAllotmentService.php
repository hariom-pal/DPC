<?php

declare(strict_types=1);

namespace App\Domain\Allotment\Services;

use App\Domain\Allotment\Exceptions\AllotmentRefused;
use App\Domain\Allotment\Models\ProposalAllotment;
use App\Domain\Authentication\Models\User;
use App\Domain\Authentication\Services\SecurityLog;
use App\Domain\Circulation\Models\DpcCirculation;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\PreDpc\Models\PreDpcProposal;
use App\Domain\Shared\Services\ActivityTimelineService;
use App\Domain\Signature\Exceptions\SignatureVerificationFailed;
use App\Domain\Signature\Services\SignatureAttemptLog;
use App\Domain\Signature\Services\SignatureService;
use App\Domain\UserManagement\Services\DepartmentAssignmentService;
use App\Domain\UserManagement\Services\OfficerPool;
use App\Enums\OfficerChangeReason;
use App\Enums\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Who works on a Pre-DPC or DPC proposal (business decisions A1–A5, 2026-10-26;
 * docs/plans/PROPOSAL-ALLOTMENT-PLAN.md).
 *
 * The Department Admin allots one Authorized Officer and one Administrative Head
 * to each proposal, and may reassign them with a reason. A DPC raised from a
 * Pre-DPC, and an amendment of a Pre-DPC, inherit the allotment they came from.
 *
 * **`isAllotted()` is the one question.** Policies, listings, dashboards, reports
 * and notification recipients all ask it, so they cannot disagree. A proposal with
 * no current allotment is allotted to nobody: it waits for the Department Admin.
 *
 * **A Pre-DPC reaches its officers when first sent (2026-12-15).** Until the
 * Department Admin sends it, isAllotted(), scopeTo(), departmentIdsOf() and
 * recipientIds() all read its allotment as conferring nothing — see
 * reachesOfficers() and PreDpcProposal::hasBeenSent().
 */
class ProposalAllotmentService
{
    public function __construct(
        private readonly ActivityTimelineService $timeline,
        private readonly DepartmentAssignmentService $assignments,
        private readonly OfficerPool $pool,
        private readonly SignatureService $signatures,
    ) {}

    public function current(PreDpcProposal|DpcProposal $proposal): ?ProposalAllotment
    {
        return ProposalAllotment::query()
            ->current()
            ->where($this->key($proposal), $proposal->getKey())
            ->latest('id')
            ->first();
    }

    /**
     * Whether the user is the proposal's allotted officer in the given role.
     */
    public function isAllotted(?User $user, PreDpcProposal|DpcProposal $proposal, Role $role): bool
    {
        if ($user === null || ! $user->is_active) {
            return false;
        }

        $column = $this->column($role);

        if ($column === null || ! $this->reachesOfficers($proposal)) {
            return false;
        }

        // The DPC's own allotment, and nothing department-wide (2026-10-27): an
        // officer of any department may be this DPC's AO or AH. An allotment on
        // hold (its officer transferred or their charge ended) confers nothing.
        return $this->isEligible($user, (int) $proposal->department_id, $role)
            && ProposalAllotment::query()
                ->current()
                ->whereNull('held_at')
                ->where($this->key($proposal), $proposal->getKey())
                ->where($column, $user->id)
                ->exists();
    }

    /**
     * Whether the user is allotted to the proposal in any role.
     */
    public function isAllottedInAnyRole(?User $user, PreDpcProposal|DpcProposal $proposal): bool
    {
        return $this->isAllotted($user, $proposal, Role::AuthorizedOfficer)
            || $this->isAllotted($user, $proposal, Role::AdministrativeHead);
    }

    /**
     * Whether the user is the current AO or AH (or, given roles, one of those) of
     * any proposal of the department — Pre-DPC or DPC, as scopeTo() reads it. Since
     * 2026-12-08 an officer is posted to no department, so this, not a posting, is
     * what opens a department's screens (its vacancy records, its circulations, its
     * post mapping) to an AO or AH.
     *
     * @param  list<Role>  $roles
     */
    public function isAllottedInDepartment(?User $user, int $departmentId, array $roles = [Role::AuthorizedOfficer, Role::AdministrativeHead]): bool
    {
        return $user !== null && in_array($departmentId, $this->departmentIdsOf($user, $roles), true);
    }

    /**
     * The departments the user is allotted in, in the officer role the request
     * acts as (the `roles` relation is narrowed to it, ResolveActiveRole): an AO
     * acting as AH elsewhere does not open this department as its AO.
     *
     * @return list<int>
     */
    public function actingDepartmentIdsOf(User $user): array
    {
        $roles = array_values(array_filter(
            [Role::AuthorizedOfficer, Role::AdministrativeHead],
            fn (Role $role): bool => $user->hasRole($role->value),
        ));

        return $roles === [] ? [] : $this->departmentIdsOf($user, $roles);
    }

    /**
     * The departments the user is currently allotted in (see isAllottedInDepartment()).
     *
     * @param  list<Role>  $roles
     * @return list<int>
     */
    public function departmentIdsOf(User $user, array $roles = [Role::AuthorizedOfficer, Role::AdministrativeHead]): array
    {
        $columns = array_values(array_filter(array_map(fn (Role $role): ?string => $this->column($role), $roles)));

        if ($columns === []) {
            return [];
        }

        return ProposalAllotment::query()
            ->current()
            ->whereNull('held_at')
            ->where(function ($who) use ($columns, $user): void {
                foreach ($columns as $column) {
                    $who->orWhere($column, $user->id);
                }
            })
            // A Pre-DPC not yet sent opens nothing (2026-12-15): a DPC's allotment,
            // or a sent Pre-DPC's, is what opens the department.
            ->where(fn ($opens) => $opens->whereNull('pre_dpc_proposal_id')
                ->orWhereIn('pre_dpc_proposal_id', PreDpcProposal::query()->sent()->select('id')))
            ->distinct()
            ->pluck('department_id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Whether an allotment is eSigned on its own (2026-12-14). A Pre-DPC still being
     * prepared — a draft, or one sent back — is not: the Department Admin signs once,
     * when sending it, and that signed document names its AO, AH and assignment
     * order. A reassignment after the send, and a DPC's allotment, are signed as
     * before, there being no send to sign them with.
     */
    public function signsAllotment(PreDpcProposal|DpcProposal $proposal): bool
    {
        return ! ($proposal instanceof PreDpcProposal && $proposal->status->isEditable());
    }

    /**
     * Allot the proposal, or reassign it (ending the current allotment).
     *
     * A reassignment needs a reason (A5); a first allotment does not.
     *
     * With an $order (MoM of 2026-10-29) — the Government Order / assignment
     * document the Department Admin uploaded and declared against — the
     * allotment carries it and is eSigned by the Department Admin in the same
     * transaction: an eSign that fails or does not match allots nothing.
     *
     * @param  array{disk: string, path: string, name: string, sha256: string}|null  $order
     *
     * @throws AllotmentRefused
     */
    public function allot(PreDpcProposal|DpcProposal $proposal, User $ao, User $ah, ?User $by, ?string $reason = null, ?array $order = null, bool $sign = true): ProposalAllotment
    {
        if ($order === null || $by === null) {
            return $this->record($proposal, $ao, $ah, $by, $reason, null);
        }

        // Kept with its order and declaration, signed later with the Pre-DPC's send
        // (2026-12-14): see signsAllotment().
        if (! $sign) {
            return $this->record($proposal, $ao, $ah, $by, $reason, $order, sign: false);
        }

        try {
            return $this->record($proposal, $ao, $ah, $by, $reason, $order);
        } catch (SignatureVerificationFailed $e) {
            app(SecurityLog::class)->record('esign.'.$e->reason, $by, context: ['subject' => 'allotment', 'id' => $proposal->getKey(), 'action' => 'allot']);
            app(SignatureAttemptLog::class)->record($by, $proposal, 'allot', $e->reason, $e->assertedName);

            throw new AllotmentRefused($e->getMessage());
        }
    }

    /**
     * @param  array{disk: string, path: string, name: string, sha256: string}|null  $order
     */
    private function record(PreDpcProposal|DpcProposal $proposal, User $ao, User $ah, ?User $by, ?string $reason, ?array $order, bool $sign = true): ProposalAllotment
    {
        // One officer is never both the AO and the AH of a proposal: the AH
        // approves what the AO prepared (Phase 0, 2026-10-27).
        if ($ao->is($ah)) {
            throw new AllotmentRefused((string) __('allotments.errors.same_officer'));
        }

        $this->assertOfficer($ao, $proposal->department_id, Role::AuthorizedOfficer);
        $this->assertOfficer($ah, $proposal->department_id, Role::AdministrativeHead);

        return DB::transaction(function () use ($proposal, $ao, $ah, $by, $reason, $order, $sign): ProposalAllotment {
            // Unsigned only while still being prepared, judged under the same row lock
            // the send takes: a Pre-DPC sent meanwhile is allotted with an eSign, so
            // no allotment after a send goes unsigned (2026-12-14).
            if (! $sign && $this->signsAllotment($proposal->newQuery()->lockForUpdate()->findOrFail($proposal->getKey()))) {
                throw new AllotmentRefused((string) __('allotments.errors.sent_meanwhile'));
            }

            $current = ProposalAllotment::query()
                ->current()
                ->where($this->key($proposal), $proposal->getKey())
                ->lockForUpdate()
                ->first();

            // Any officer on the portal (2026-12-08): an officer belongs to no
            // department, and choosing one posts them nowhere. An officer already
            // allotted to this proposal stays choosable.
            foreach ([$ao, $ah] as $officer) {
                $kept = $current !== null && in_array($officer->id, [$current->ao_user_id, $current->ah_user_id], true);

                if (! $kept && ! $this->pool->isSelectable($officer)) {
                    throw new AllotmentRefused((string) __('allotments.errors.not_in_pool', ['name' => $officer->name]));
                }
            }

            $reason = $reason !== null ? trim($reason) : null;

            if ($current !== null) {
                // Never replace an officer whose signature stands (2026-10-27,
                // refined 2026-10-28): nothing changes once the proposal is approved
                // or cancelled, and while it is submitted the AO who signed the
                // submission stays. An officer who has not signed — an AH whose
                // eSign did not match, an AO of a draft or a returned proposal —
                // may be replaced; earlier signatures stay on record. The lock
                // orders this against a concurrent approval of the same proposal.
                $locked = $proposal->newQuery()->lockForUpdate()->findOrFail($proposal->getKey());
                // Since 2026-12-08 the Department Admin signs a Pre-DPC's sending and
                // the AO signs only its acceptance, so the AO of a sent Pre-DPC has not
                // signed and may be replaced — unless the AO sent it, as before.
                $aoSigned = $locked->status->value === 'submitted' && $current->ao_user_id !== $ao->id
                    && ($locked instanceof DpcProposal || ! $locked->wasSentByDepartmentAdmin());

                // An approved DPC still has steps ahead of its AO and AH — the
                // promotion order, a circulation, a Review DPC, a sealed cover's
                // order — so its officers may be reassigned until it is cancelled
                // (2026-11-12); the signatures already given stand. A Pre-DPC is
                // finished once approved.
                // A DPC until it is cancelled or the AO marks it complete (MoM of 12 November 2026).
                $closed = $locked instanceof DpcProposal
                    ? $locked->status->value === 'cancelled' || $locked->proceeding_completed_at !== null
                    : $locked->status->isTerminal();

                if ($closed || $aoSigned) {
                    throw new AllotmentRefused((string) __('allotments.errors.locked_after_signature'));
                }

                if ($current->ao_user_id === $ao->id && $current->ah_user_id === $ah->id) {
                    throw new AllotmentRefused((string) __('allotments.errors.unchanged'));
                }

                if ($reason === null || $reason === '') {
                    throw new AllotmentRefused((string) __('allotments.errors.reason_required'));
                }

                $current->forceFill(['ended_at' => now(), 'ended_by' => $by?->id])->save();
            }

            $allotment = ProposalAllotment::query()->create([
                'department_id' => $proposal->department_id,
                $this->key($proposal) => $proposal->getKey(),
                'ao_user_id' => $ao->id,
                'ah_user_id' => $ah->id,
                'allotted_by' => $by?->id,
                'allotted_at' => now(),
                'reason' => $reason !== '' ? $reason : null,
            ] + ($order === null ? [] : [
                'order_disk' => $order['disk'], 'order_path' => $order['path'],
                'order_name' => $order['name'], 'order_sha256' => $order['sha256'],
                'declaration_accepted_at' => now(),
            ]));

            if ($order !== null && $by !== null && $sign) {
                $this->signatures->signVerified($by, $allotment, $this->document($proposal, $allotment, $ao, $ah, $by, $reason, $order), "allotment-{$allotment->id}.txt", ['action' => 'allot']);
            }

            // The AO and AH roles follow the allotments (2026-10-27): the incoming
            // officers gain them, the outgoing ones keep them only while another
            // current allotment grants them.
            foreach (array_unique(array_filter([$ao->id, $ah->id, $current?->ao_user_id, $current?->ah_user_id])) as $affected) {
                $this->assignments->projectRoles(User::query()->findOrFail($affected));
            }

            $this->timeline->record(
                $current === null ? 'proposal.allotted' : 'proposal.reallotted',
                $proposal,
                $current === null
                    ? "Allotted to {$ao->name} (AO) and {$ah->name} (AH)"
                    : "Reassigned to {$ao->name} (AO) and {$ah->name} (AH): ".OfficerChangeReason::describe($reason),
                ['ao_user_id' => $ao->id, 'ah_user_id' => $ah->id, 'previous_allotment_id' => $current?->id],
                $by,
            );

            return $allotment;
        });
    }

    /**
     * Carry the source's current allotment over to a proposal raised from it — a
     * DPC from its Pre-DPC, or an amendment from the version it amends (A2).
     * Nothing is written when the source has no allotment.
     */
    public function inherit(PreDpcProposal|DpcProposal $proposal, PreDpcProposal|DpcProposal $source, ?User $by): ?ProposalAllotment
    {
        $from = $this->current($source);

        if ($from === null || $this->current($proposal) !== null) {
            return null;
        }

        $allotment = ProposalAllotment::query()->create([
            'department_id' => $proposal->department_id,
            $this->key($proposal) => $proposal->getKey(),
            'ao_user_id' => $from->ao_user_id,
            'ah_user_id' => $from->ah_user_id,
            'allotted_by' => $by?->id,
            'allotted_at' => now(),
            'reason' => null,
        ]);

        $this->timeline->record('proposal.allotted', $proposal, 'Allotment inherited from '.class_basename($source).' '.$source->getKey(), [
            'ao_user_id' => $from->ao_user_id, 'ah_user_id' => $from->ah_user_id, 'inherited_from_allotment_id' => $from->id,
        ], $by);

        return $allotment;
    }

    /**
     * Limit a Pre-DPC or DPC query to what the user is currently allotted (A3).
     * A user who is neither an AO nor an AH sees nothing through this scope.
     *
     * @template TModel of PreDpcProposal|DpcProposal
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function scopeTo(Builder $query, User $user): Builder
    {
        $model = $query->getModel();
        $key = $model instanceof PreDpcProposal ? 'pre_dpc_proposal_id' : 'dpc_proposal_id';
        $table = $model->getTable();

        // Not a Pre-DPC the Department Admin has yet to send (2026-12-15).
        if ($model instanceof PreDpcProposal) {
            $query->whereIn("{$table}.id", PreDpcProposal::query()->sent()->select('id'));
        }

        return $query->whereExists(function ($sub) use ($user, $key, $table, $model): void {
            $sub->selectRaw('1')
                ->from('proposal_allotments')
                ->whereColumn("proposal_allotments.{$key}", "{$table}.id")
                ->whereNull('proposal_allotments.ended_at')
                ->whereNull('proposal_allotments.held_at')
                ->where(function ($who) use ($user, $model): void {
                    $who->where('proposal_allotments.ao_user_id', $user->id);

                    // The Administrative Head reads no Pre-DPC (2026-12-16): only the DPC.
                    if (! $model instanceof PreDpcProposal) {
                        $who->orWhere('proposal_allotments.ah_user_id', $user->id);
                    }
                });
        });
    }

    /**
     * The user ids allotted to the proposal in the given roles — the notification
     * recipients of a workflow step on it.
     *
     * @param  list<string>  $roles
     * @return list<int>
     */
    public function recipientIds(PreDpcProposal|DpcProposal $proposal, array $roles): array
    {
        $current = $this->reachesOfficers($proposal) ? $this->current($proposal) : null;

        if ($current === null) {
            return [];
        }

        $ids = [];

        if (in_array(Role::AuthorizedOfficer->value, $roles, true)) {
            $ids[] = $current->ao_user_id;
        }

        if (in_array(Role::AdministrativeHead->value, $roles, true)) {
            $ids[] = $current->ah_user_id;
        }

        return array_values(array_unique($ids));
    }

    /**
     * The allotted AO and AH of the DPC with this uuid — who hears about it now
     * that an officer is posted to no department (2026-12-08).
     *
     * @return list<int>
     */
    public function officerIdsOfDpc(string $proposalUuid): array
    {
        $proposal = DpcProposal::query()->where('uuid', $proposalUuid)->first();

        return $proposal === null ? [] : $this->recipientIds($proposal, [Role::AuthorizedOfficer->value, Role::AdministrativeHead->value]);
    }

    /**
     * Narrow a workflow notification to the allotted officers (A3, 2026-10-26).
     *
     * When the transition's subject belongs to a Pre-DPC or DPC proposal — the
     * proposal itself, a circulation raised from it, its proceeding — the AO and
     * AH roles leave the department-wide role list and the allotted officers are
     * named instead. A proposal with no allotment notifies no AO or AH (A4). Any
     * other subject, and every other role, is left as it was.
     *
     * @param  list<string>  $roles
     * @param  list<int>  $userIds
     * @return array{0: list<string>, 1: list<int>}
     */
    public function narrowRecipients(Model $subject, array $roles, array $userIds): array
    {
        $proposal = $this->governingProposal($subject);
        $officerRoles = [Role::AuthorizedOfficer->value, Role::AdministrativeHead->value];

        if ($proposal === null || array_intersect($roles, $officerRoles) === []) {
            return [$roles, $userIds];
        }

        // The Administrative Head hears nothing of a Pre-DPC: no Pre-DPC access at
        // all (business decision, 2026-12-16).
        $allotted = $proposal instanceof PreDpcProposal
            ? array_values(array_diff($roles, [Role::AdministrativeHead->value]))
            : $roles;

        return [
            array_values(array_diff($roles, $officerRoles)),
            array_values(array_unique([...$userIds, ...$this->recipientIds($proposal, $allotted)])),
        ];
    }

    private function governingProposal(Model $subject): PreDpcProposal|DpcProposal|null
    {
        if ($subject instanceof PreDpcProposal || $subject instanceof DpcProposal) {
            return $subject;
        }

        if ($subject instanceof DpcCirculation) {
            return $subject->originProposal;
        }

        $id = $subject->getAttribute('dpc_proposal_id');

        return is_numeric($id) ? DpcProposal::query()->find((int) $id) : null;
    }

    /**
     * Who may be allotted as a DPC's AO or AH (2026-10-27): any active account of
     * any department that is not one of the Commission's. The role itself follows
     * from the allotment (DepartmentAssignmentService::projectRoles), so it is not
     * required beforehand; nor is a posting in the proposal's department.
     */
    public function isEligible(User $user, int $departmentId, Role $role): bool
    {
        // grantedRoleNames() reads the database, never the request's narrowed
        // `roles` relation.
        return $user->is_active
            && in_array($role, [Role::AuthorizedOfficer, Role::AdministrativeHead], true)
            && array_intersect($user->grantedRoleNames(), array_map(static fn (Role $r): string => $r->value, Role::commission())) === [];
    }

    private function assertOfficer(User $user, int $departmentId, Role $role): void
    {
        if (! $this->isEligible($user, $departmentId, $role)) {
            throw new AllotmentRefused((string) __(
                $role === Role::AuthorizedOfficer ? 'allotments.errors.not_an_ao' : 'allotments.errors.not_an_ah',
                ['name' => $user->name],
            ));
        }
    }

    /**
     * Whether the proposal is in its allotted officers' hands yet (2026-12-15). A
     * Pre-DPC is the Department Admin's alone until first sent: the allotment made
     * while preparing it names its AO and AH, but shows them nothing and tells them
     * nothing. Sent once, it stays theirs to read — returned, cancelled after a
     * return, or approved. A DPC is raised by its AO, so it always is.
     */
    private function reachesOfficers(PreDpcProposal|DpcProposal $proposal): bool
    {
        return ! $proposal instanceof PreDpcProposal || $proposal->hasBeenSent();
    }

    private function key(PreDpcProposal|DpcProposal $proposal): string
    {
        return $proposal instanceof PreDpcProposal ? 'pre_dpc_proposal_id' : 'dpc_proposal_id';
    }

    private function column(Role $role): ?string
    {
        return match ($role) {
            Role::AuthorizedOfficer => 'ao_user_id',
            Role::AdministrativeHead => 'ah_user_id',
            default => null,
        };
    }

    /**
     * What the Department Admin signs on allotting (MoM of 2026-10-29).
     *
     * @param  array{disk: string, path: string, name: string, sha256: string}  $order
     */
    private function document(PreDpcProposal|DpcProposal $proposal, ProposalAllotment $allotment, User $ao, User $ah, User $by, ?string $reason, array $order): string
    {
        return implode("\n", array_filter([
            'AO / AH ALLOTMENT #'.$allotment->id,
            $proposal instanceof PreDpcProposal ? 'Pre-DPC '.$proposal->pre_dpc_number : 'DPC Proposal '.$proposal->citation(),
            "Department #{$proposal->department_id}",
            "Authorized Officer: {$ao->name} <{$ao->email}>",
            "Administrative Head: {$ah->name} <{$ah->email}>",
            $reason !== null && $reason !== '' ? 'Reason: '.OfficerChangeReason::describe($reason) : null,
            "Assignment order: {$order['name']} (SHA-256 {$order['sha256']})",
            "Allotted by: {$by->name} <{$by->email}>",
            '',
            'Declaration:',
            (string) config('dpc.declarations.allotment.hi'),
            (string) config('dpc.declarations.allotment.en'),
        ], static fn (?string $line): bool => $line !== null));
    }
}
