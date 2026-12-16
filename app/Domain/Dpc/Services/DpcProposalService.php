<?php

declare(strict_types=1);

namespace App\Domain\Dpc\Services;

use App\Domain\Allotment\Services\ProposalAllotmentService;
use App\Domain\Authentication\Models\User;
use App\Domain\Authentication\Services\SecurityLog;
use App\Domain\CandidateVerification\Services\VerificationCycleService;
use App\Domain\Dpc\Enums\DpcProposalStatus;
use App\Domain\Dpc\Models\DpcAdministrativeAcceptance;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Dpc\Models\DpcWorkingOfficer;
use App\Domain\Employee\Services\EmployeeDirectory;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\Master\Models\PromotionCrRule;
use App\Domain\Master\Models\RecruitmentRule;
use App\Domain\Master\Services\PromotionCrRules;
use App\Domain\Notification\Models\UserNewItem;
use App\Domain\Notification\Services\NewItemTracker;
use App\Domain\PreDpc\Models\PreDpcPromotionSource;
use App\Domain\PreDpc\Models\PreDpcProposal;
use App\Domain\PreDpc\Services\PreDpcCorrectionService;
use App\Domain\Proceeding\Models\DpcProceeding;
use App\Domain\Review\Models\DpcReviewLink;
use App\Domain\Shared\Services\ActivityTimelineService;
use App\Domain\Shared\Services\IdentifierSequenceService;
use App\Domain\Shared\Workflow\WorkflowEngine;
use App\Domain\Shared\Workflow\WorkflowException;
use App\Domain\Signature\Exceptions\SignatureVerificationFailed;
use App\Domain\Signature\Services\SignatureAttemptLog;
use App\Domain\Signature\Services\SignatureService;
use App\Domain\UserManagement\Services\PromotionCandidateProvisioner;
use App\Enums\Feature;
use App\Enums\MasterStatus;
use App\Enums\Role;
use App\Support\EnumLabel;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * DPC Proposal workflow (PPT S12–S25) — M4 Phase 1–5 scope: post selection
 * (S14), committee (S15), working officers + vacancy breakdown (S16),
 * seniority list (S17), evaluation/tabulation chart (S18), and the shared
 * workflow (submit/approve/return/cancel). A single `approve`
 * transition covers AH review of every section (architect decision,
 * 2026-08-13) — one signature, one transition, one timeline entry, one
 * audit event, produced by the existing WorkflowEngine / SignatureService
 * exactly as in M3, with no duplication.
 *
 * Each transition re-fetches the row with `lockForUpdate()` inside its
 * transaction before reading status, closing the narrow double-submit /
 * double-approve race that exists at the Service layer in M3's equivalent
 * (flagged in the M4 design review as a hardening to carry forward).
 *
 * **The committee (S15) is no longer here.** It moved to
 * {@see DpcCommitteeService} on 2026-08-26, when the register of that date gave
 * it three further operations with three different actors — the CGPSC Chairman
 * designates who conducts the DPC, the CGPSC Administrator may substitute a member
 * at any stage, and the system seats the Chairman on every committee. A section
 * with its own actors and its own lifecycle does not belong beside the vacancy
 * table.
 */
class DpcProposalService
{
    public function __construct(
        private readonly WorkflowEngine $engine,
        private readonly SignatureService $signatures,
        private readonly IdentifierSequenceService $identifiers,
        private readonly DpcRevisionService $revisions,
        private readonly PromotionCandidateProvisioner $candidateAccounts,
        private readonly ActivityTimelineService $timeline,
        private readonly DpcProposalCompletenessService $completeness,
        private readonly EvaluationCandidateService $candidates,
        private readonly VacancyEngine $vacancyEngine,
        private readonly VacancyCalculationRecorder $vacancyCalculations,
        private readonly PromotionCrRules $promotionRules,
        private readonly ProposalAllotmentService $allotments,
        private readonly EmployeeDirectory $employees,
    ) {}

    /**
     * The Class Master promotion rule for the feeder's class into the post's class in
     * force in the DPC year (business decision, 2026-10-21). Without one no DPC is
     * raised: its CR could be neither checked nor calculated.
     */
    private function promotionRuleFor(PreDpcProposal $preDpc, PreDpcPromotionSource $source): PromotionCrRule
    {
        $year = (int) ($preDpc->dpc_year ?? now()->format('Y'));
        $from = PromotionCrRules::classCode(DepartmentPost::query()->find($source->promotion_from_post_id)?->class_level);
        $to = PromotionCrRules::classCode(DepartmentPost::query()->find($preDpc->promotion_to_post_id)?->class_level);
        // The band of this feeder's minimum experience picks the rule (2026-11-18).
        $rule = $from === null || $to === null ? null : $this->promotionRules->ruleFor($to, $from, $year, $source->experienceInMonths());

        if ($rule === null) {
            throw new WorkflowException(__('dpc.calculation_rules.no_rule_to_raise', ['from' => $from ?? '—', 'to' => $to ?? '—', 'year' => $year]));
        }

        // A rule of one line has no count of its own (2026-12-08): the Pre-DPC states it.
        if ($rule->isOneLine() && $source->cr_years === null) {
            throw new WorkflowException(__('dpc.calculation_rules.no_cr_years_to_raise'));
        }

        // Nor, recorded since, a qualifying total: the Pre-DPC states that too.
        if ($rule->qualifying_total === null && $source->qualifying_total === null) {
            throw new WorkflowException(__('dpc.calculation_rules.no_qualifying_total_to_raise'));
        }

        return $rule;
    }

    /**
     * Raise a DPC from an active approved Pre-DPC (change items 11, 12, 18).
     *
     * **Most of the old form is gone**, because the register says the AO should not
     * enter it again: Department, DPC Year, Promotion To Post, Recruitment Rule,
     * Class and Pay Scale all come from the Pre-DPC, and the
     * Proposal Date is generated. What the officer still chooses is the Type of DPC,
     * whether a legal stay is in force, and — since multiple feeders were restored on
     * 2026-08-25 — **which Promotion From Post this DPC is for**.
     *
     * **Why the feeder is chosen rather than inherited.** An order may sanction
     * promotion into Deputy Director from Assistant Director, Senior Lecturer *and*
     * Research Officer. A DPC is conducted on one seniority list, of one feeder post,
     * so the order alone cannot say which. It is offered from the order's own sources
     * and refused if it names anything else — the officer chooses among what the
     * Government Order sanctioned, never outside it.
     *
     * **The DPC Number is issued here, not at approval** (item 18). A proposal that
     * has been returned twice is still `DPC-2026-HED-0001`, and it has to be
     * citable before its first approval for that to be true.
     *
     * **The values are copied, not referenced.** `pre_dpc_proposal_id` records
     * *which* order sanctioned this promotion; the copies record what that order
     * said at the time. An amendment to the Pre-DPC next year must not restate the
     * terms a concluded promotion ran under.
     *
     * @param  array<string, mixed>  $data
     */
    public function createFromPreDpc(PreDpcProposal $preDpc, User $actor, array $data): DpcProposal
    {
        return DB::transaction(function () use ($preDpc, $actor, $data): DpcProposal {
            $department = $preDpc->department()->firstOrFail();
            $source = $this->sourceFor($preDpc, $data);
            $promotionRule = $this->promotionRuleFor($preDpc, $source);

            $proposal = new DpcProposal([
                'department_id' => $department->id,
                'pre_dpc_proposal_id' => $preDpc->id,
                'dpc_year' => $preDpc->dpc_year,
                'dpc_type_id' => $data['dpc_type_id'],
                'promotion_to_post_id' => $preDpc->promotion_to_post_id,
                'promotion_from_post_id' => $source->promotion_from_post_id,
                'pay_scale_id' => $preDpc->pay_scale_id,
                'class_level' => $preDpc->class_level?->value,

                // No Promotion Duration (CGPSC, 2026-12-06): the qualifying service is
                // the Recruitment Rule's experience for this feeder, read at calculation.
                'recruitment_rule_id' => $this->ruleInForce($preDpc),
                // The Class Master rule in force now is the one this DPC is held to.
                'promotion_cr_rule_id' => $promotionRule->id,
                // How many CRs, as the Department Admin stated it for this feeder (2026-12-08).
                'cr_years' => $source->cr_years,
                'qualifying_total' => $source->qualifying_total,
                'legal_stay' => $data['legal_stay'] ?? false,

                /*
                 | Item 12: the Proposal Date is always generated.
                 |
                 | It is the date the department raised the proposal, which is
                 | today by definition — a typed date could only ever be wrong,
                 | and a back-dated one changes which DPC Year serial the number
                 | falls in.
                 */
                'proposal_date' => Carbon::today(),

                'status' => DpcProposalStatus::Draft->value,
                'revision_number' => 1,
                'dpc_code' => $this->identifiers->next(
                    $department,
                    IdentifierSequenceService::SERIES_DPC,
                    (int) ($preDpc->dpc_year ?? now()->format('Y')),
                ),
                'prepared_by' => $actor->id,
            ]);

            $proposal->save();

            $this->revisions->open($proposal, $actor);

            // A DPC goes to the officers its Pre-DPC is allotted to (A2); the
            // Department Admin may reassign it on its own afterwards.
            $this->allotments->inherit($proposal, $preDpc, $actor);

            return $proposal;
        });
    }

    /**
     * The two things the officer may still change on a draft.
     *
     * Everything else is the Pre-DPC's and is not editable here — see
     * {@see createFromPreDpc()}. If the sanctioned terms are wrong, the Pre-DPC is
     * amended and a new DPC raised from it; editing them on the proposal would
     * produce a promotion whose terms no order sanctioned.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateDraft(DpcProposal $proposal, array $data): DpcProposal
    {
        $this->assertEditable($proposal);

        $proposal->fill([
            'dpc_type_id' => $data['dpc_type_id'],
            'legal_stay' => $data['legal_stay'] ?? false,
        ])->save();

        return $proposal;
    }

    /**
     * Which of the order's Promotion From Posts this DPC is for.
     *
     * Defaults to the only one when an order names a single feeder, so a department
     * whose promotions are single-source never sees the question. When there are
     * several the choice is required, and it is validated against the order rather
     * than trusted: a posted id the Government Order does not sanction would be a DPC
     * for a promotion nobody authorised.
     *
     * @param  array<string, mixed>  $data
     */
    private function sourceFor(PreDpcProposal $preDpc, array $data): PreDpcPromotionSource
    {
        $sources = $preDpc->promotionSources;

        if ($sources->isEmpty()) {
            throw new WorkflowException((string) __('messages.errors.pre_dpc_no_promotion_from_post'));
        }

        $chosen = isset($data['promotion_from_post_id']) ? (int) $data['promotion_from_post_id'] : null;

        if ($chosen === null) {
            if ($sources->count() > 1) {
                throw new WorkflowException((string) __('messages.errors.pre_dpc_choose_promotion_from_post'));
            }

            return $sources->first();
        }

        $source = $sources->firstWhere('promotion_from_post_id', $chosen);

        if ($source === null) {
            throw new WorkflowException((string) __('messages.errors.promotion_from_post_not_sanctioned'));
        }

        return $source;
    }

    /**
     * The recruitment-rule version in force for the Promotion To Post.
     *
     * Recorded on the proposal so a concluded DPC can still say which rule it ran
     * under: rules are versioned and never overwritten, so "the current rule" a
     * year later is a different row. Null when the post has no rule yet, which is
     * possible for a Pre-DPC approved in the same request — and is not worth
     * refusing over, because the engine reads the rule at calculation time.
     */
    private function ruleInForce(PreDpcProposal $preDpc): ?int
    {
        return $this->currentRuleFor($preDpc->promotion_to_post_id);
    }

    /**
     * Whether the rule recorded on this proposal is still the current one
     * (suggestion 9).
     *
     * **Reported, never applied.** The recorded rule stays as it is: a DPC must run
     * under the terms that sanctioned it, and a rule that changed underneath a
     * draft must not silently rewrite a proposal an officer has already filled in.
     * But a draft can sit for weeks while an amended Pre-DPC supersedes the order
     * behind it, and nothing told the Authorized Officer — they found out when the
     * Administrative Head asked.
     *
     * Whether a superseded rule should *block* submission is a business question
     * and is not decided here.
     */
    public function recruitmentRuleSuperseded(DpcProposal $proposal): bool
    {
        // Only `recruitment_rule_id` is nullable — a proposal always names the post
        // it promotes into, so there is nothing to guard there.
        if ($proposal->recruitment_rule_id === null) {
            return false;
        }

        $current = $this->currentRuleFor($proposal->promotion_to_post_id);

        // A post whose rule has been withdrawn entirely is not "superseded" — there
        // is nothing newer to point at, and saying so would send the officer to
        // look for a rule that does not exist.
        return $current !== null && $current !== $proposal->recruitment_rule_id;
    }

    private function currentRuleFor(int $postId): ?int
    {
        $id = RecruitmentRule::query()
            ->where('post_id', $postId)
            ->where('status', MasterStatus::Active->value)
            ->orderByDesc('version')
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Vacancy breakdown (PPT S16). Strictly row-based: one row per (vacancy type,
     * reservation category) pair (architect directive — never separate columns per
     * type). `sanctioned_post_count` lives on the proposal itself; it is captured
     * on this same screen.
     *
     * **The rows are derived, not passed in** (business directive, 2026-09-02) —
     * see the note inside.
     */
    public function saveVacancies(DpcProposal $proposal, ?User $actor = null): DpcProposal
    {
        $this->assertEditable($proposal);

        return $this->writeVacancies($proposal, $actor);
    }

    /**
     * A section revision of the proposal's vacancy record was approved by the AH
     * (2026-11-13): the DPC — one per Pre-DPC, so the record is this DPC's — now
     * runs on the new revision, submitted or not, until the CGPSC result. Pinned to
     * it and its vacancy snapshot rewritten from it.
     */
    public function adoptVacancyRevision(DpcProposal $proposal, int $vacancyPositionId, User $actor): void
    {
        $proposal->forceFill(['vacancy_position_id' => $vacancyPositionId])->save();

        if ($proposal->usesVacancyMaster()) {
            $this->writeVacancies($proposal->refresh(), $actor);
        }
    }

    /**
     * Why this DPC cannot move onto the corrected Pre-DPC, or null when it can
     * (confirmed workflow, 2026-12-16): the corrected order must still name the
     * DPC's Promotion From Post, with a CR rule to run it under.
     */
    public function amendmentRefusal(DpcProposal $proposal, PreDpcProposal $amendment): ?string
    {
        $source = $amendment->promotionSources()->where('promotion_from_post_id', $proposal->promotion_from_post_id)->first();

        if ($source === null) {
            return (string) __('predpc.correction.errors.feeder_dropped', ['dpc' => $proposal->dpc_code ?? $proposal->id]);
        }

        try {
            $this->promotionRuleFor($amendment, $source);
        } catch (WorkflowException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * The AO accepted a corrected Pre-DPC (confirmed workflow, 2026-12-16): the DPC
     * raised from the order it replaces — still in the AO's hands — keeps its number,
     * revision and everything the AO entered, runs on the corrected order from now
     * on, and is calculated again from it. Its terms are read from the order as at
     * raising ({@see createFromPreDpc()}), never typed. It goes to the AH again
     * before anything is approved on it.
     */
    public function adoptAmendedPreDpc(DpcProposal $proposal, PreDpcProposal $amendment, User $actor, ?int $vacancyPositionId = null): void
    {
        $refusal = $this->amendmentRefusal($proposal, $amendment);

        if ($refusal !== null) {
            throw new WorkflowException($refusal);
        }

        $this->assertEditable($proposal);

        $source = $amendment->promotionSources()->where('promotion_from_post_id', $proposal->promotion_from_post_id)->firstOrFail();
        $previous = $proposal->pre_dpc_proposal_id;

        $proposal->forceFill([
            'pre_dpc_proposal_id' => $amendment->id,
            'pay_scale_id' => $amendment->pay_scale_id,
            'class_level' => $amendment->class_level?->value,
            'promotion_cr_rule_id' => $this->promotionRuleFor($amendment, $source)->id,
            'cr_years' => $source->cr_years,
            'qualifying_total' => $source->qualifying_total,
        ])->save();

        // The year's record frozen again under the corrected order, as a section
        // revision approved by the AO is adopted (adoptVacancyRevision).
        if ($vacancyPositionId !== null) {
            $proposal->forceFill(['vacancy_position_id' => $vacancyPositionId])->save();
        }

        $this->timeline->record('dpc_proposal.pre_dpc_corrected', $proposal, sprintf(
            'Moved onto the corrected Pre-DPC %s (version %d) and calculated again',
            $amendment->pre_dpc_number,
            $amendment->version,
        ), ['previous_pre_dpc_id' => $previous, 'pre_dpc_id' => $amendment->id, 'vacancy_position_id' => $vacancyPositionId], $actor);

        $this->writeVacancies($proposal->refresh(), $actor);
    }

    private function writeVacancies(DpcProposal $proposal, ?User $actor): DpcProposal
    {
        DB::transaction(function () use ($proposal): void {
            /*
             | The sanctioned strength is **read, not received** (change register of
             | 2026-08-27, item 1).
             |
             | It used to be an argument, typed on this screen. The register is
             | explicit that the AO should not enter vacancy figures, and a
             | sanctioned strength is not the officer's number to give: it is what a
             | Government Order says, and the Department Post Mapping is where this
             | portal keeps that.
             |
             | It is still *written to the proposal*, as a snapshot. A concluded DPC
             | ran against the strength recorded at the time, and reading it live
             | would let a mapping superseded next year change what a signed
             | proposal says it was calculated from.
             */
            $breakdown = $this->vacancyEngine->calculate($proposal);

            $proposal->forceFill([
                'sanctioned_post_count' => $breakdown->sanctionedStrength,
            ])->save();

            /*
             | **The rows are no longer an argument either** (business directive,
             | 2026-09-02). They are derived from the Currently Working chart by
             | `VacancyEngine::classification()`, so the breakdown cannot disagree
             | with the total the same engine calculated — the disagreement the old
             | balance check existed to catch is now unrepresentable.
             |
             | Rewritten wholesale on every save rather than diffed: the chart is
             | itself replaced wholesale, and a partial update would leave rows
             | describing officers the save has just removed.
             */
            $proposal->vacancies()->delete();

            foreach ($this->vacancyEngine->classification($proposal) as $vacancy) {
                $proposal->vacancies()->create($vacancy);
            }
        });

        /*
         | The append-only audit row (change register of 2026-08-27, item 10).
         |
         | Recorded **only when the calculation resolves**: the recorder itself
         | refuses a partial row, and a proposal whose post mapping carries no
         | sanctioned strength — or whose post has no recruitment rule yet — can
         | still have its chart saved. The screen shows the incomplete breakdown
         | without persisting it, which is the recorder's own stated contract.
         */
        if ($this->vacancyEngine->calculate($proposal->refresh())->isComplete()) {
            $this->vacancyCalculations->record($proposal, $actor);
        }

        $this->recordSectionUpdate($proposal, 'vacancies_updated', 'Vacancy breakdown derived from the chart', $proposal->vacancies()->count(), $actor);

        return $proposal->fresh(['vacancies']) ?? $proposal;
    }

    /**
     * Working officers on the target post (PPT S16) — M4 Phase 3. Each row
     * is a proposal-time snapshot: plain columns, no live employee/HRMS
     * reference, so this proposal's record can never change because
     * upstream data changes later (architect directive).
     *
     * This is the shared entry point manual entry uses today and the
     * planned Excel import (M4 Phase 6) will call directly with its parsed
     * rows — the same array shape, the same persistence logic, no
     * duplication (architect directive).
     *
     * @param  array<int, array<string, mixed>>  $officers
     */
    public function saveWorkingOfficers(DpcProposal $proposal, array $officers, ?User $actor = null): DpcProposal
    {
        $this->assertEditable($proposal);

        // On a Vacancy Management proposal the list is reconciled against the
        // finalized record (ProposalVacancyPosition::reconcile); the vacancy is still
        // calculated from the record alone.
        DB::transaction(function () use ($proposal, $officers): void {
            $proposal->workingOfficers()->delete();

            foreach ($officers as $officer) {
                $proposal->workingOfficers()->create([
                    'sn' => $officer['sn'],
                    'status' => $officer['status'] ?? DpcWorkingOfficer::STATUS_WORKING,
                    'source' => $officer['source'] ?? null,
                    'recruitment_type' => $officer['recruitment_type'] ?? null,
                    'employee_number' => $officer['employee_number'] ?? null,
                    'name' => $officer['name'] ?? null,
                    'dob' => $officer['dob'] ?? null,
                    'qualification' => $officer['qualification'] ?? null,
                    'promotion_to_post' => $this->postName($officer, 'to'),
                    'promotion_from_post' => $this->postName($officer, 'from'),
                    'date_of_joining_service' => $officer['date_of_joining_service'] ?? null,
                    'date_of_posting_on_promotion_to_post' => $officer['date_of_posting_on_promotion_to_post'] ?? null,
                    'date_of_posting_on_promotion_from_post' => $officer['date_of_posting_on_promotion_from_post'] ?? null,
                    'reservation_category_id' => $officer['reservation_category_id'],

                    // The roster point this chair is, beside the category of the
                    // officer sitting on it (business instruction, 2026-09-07).
                    'seat_reservation_category_id' => $officer['seat_reservation_category_id'] ?? null,
                    'mobile' => $officer['mobile'] ?? null,
                    'email' => $officer['email'] ?? null,
                    'roster_position' => $officer['roster_position'] ?? null,
                    'date_of_retirement' => $officer['date_of_retirement'] ?? null,
                    'deputation_from' => $officer['deputation_from'] ?? null,
                    'deputation_to' => $officer['deputation_to'] ?? null,
                    'out_on_deputation' => $officer['out_on_deputation'] ?? null,
                ]);
            }
        });

        $this->recordSectionUpdate($proposal, 'working_officers_updated', 'Working officers updated', count($officers), $actor);

        // The employee database keeps each officer for future reference (2026-11-02).
        $this->employees->recordWorkingOfficers($proposal);

        return $proposal->fresh(['workingOfficers']) ?? $proposal;
    }

    /**
     * What provisioning did on the last call to {@see saveSeniorityEntries()}.
     *
     * Held rather than returned because the method's return value is the proposal
     * and has been since M4. The accounts are a *consequence* of saving the list,
     * and the officer has to be told about them — temporary passwords are shown
     * once and never recoverable, so a caller that drops this silently creates
     * accounts nobody can sign in to. That is exactly what happened between
     * item 17 shipping and 2026-08-25.
     *
     * @var array{created: array<string, string>, reused: list<string>, skipped: list<string>, conflicts: list<string>}|null
     */
    private ?array $lastCandidateProvisioning = null;

    /**
     * @return array{created: array<string, string>, reused: list<string>, skipped: list<string>, conflicts: list<string>}|null
     */
    public function lastCandidateProvisioning(): ?array
    {
        return $this->lastCandidateProvisioning;
    }

    /**
     * Seniority List (PPT S17) — M4 Phase 4. Same discipline as
     * `saveWorkingOfficers()`: a proposal-time snapshot, no live employee
     * reference, and the shared entry point manual entry uses today and
     * the planned Excel import (M4 Phase 6) will call directly with its
     * parsed rows.
     *
     * @param  array<int, array<string, mixed>>  $entries
     */
    public function saveSeniorityEntries(
        DpcProposal $proposal,
        array $entries,
        ?User $actor = null,
        ?CarbonInterface $listAsOn = null,
    ): DpcProposal {
        $this->assertEditable($proposal);

        DB::transaction(function () use ($proposal, $entries, $listAsOn): void {
            // Rule 1.6 — the date the department stated the list was drawn up as on.
            // Validated by the caller against the DPC year; recorded with the list
            // so the submission gate can tell a list saved for another DPC year.
            if ($listAsOn !== null) {
                $proposal->forceFill(['seniority_list_as_on' => $listAsOn->toDateString()])->save();
            }

            $proposal->seniorityEntries()->delete();

            foreach ($entries as $entry) {
                $proposal->seniorityEntries()->create([
                    'seniority_number' => $entry['seniority_number'],
                    'employee_number' => $entry['employee_number'] ?? null,
                    'name' => $entry['name'],
                    'dob' => $entry['dob'],
                    'qualification' => $entry['qualification'] ?? null,
                    'promotion_to_post' => $this->postName($entry, 'to'),
                    'promotion_from_post' => $this->postName($entry, 'from'),
                    // Optional on the simplified Seniority List (2026-10-17).
                    'reservation_category_id' => $entry['reservation_category_id'] ?? null,
                    'seat_reservation_category_id' => $entry['seat_reservation_category_id'] ?? null,
                    'mobile' => $entry['mobile'] ?? null,
                    'date_of_joining_service' => $entry['date_of_joining_service'] ?? null,
                    'date_of_posting_on_promotion_to_post' => $entry['date_of_posting_on_promotion_to_post'] ?? null,
                    'date_of_posting_on_promotion_from_post' => $entry['date_of_posting_on_promotion_from_post'] ?? null,
                ]);
            }
        });

        // **The Seniority List is the source of truth for who is evaluated**
        // (business directive, 2026-08-22), so saving it rebuilds the evaluation
        // candidate list from these very rows. Evaluation data already entered
        // survives for officers who are still on the list — see
        // EvaluationCandidateService::keyOf() for how an officer is recognised
        // across two versions of it.
        //
        // Outside the transaction above, deliberately: the projection opens its
        // own, and a nested transaction here would make a failed projection roll
        // back a seniority list the department had legitimately saved.
        $this->candidates->project($proposal->fresh() ?? $proposal);

        $this->recordSectionUpdate($proposal, 'seniority_list_updated', 'Seniority list updated', count($entries), $actor);

        /*
         | Change item 17: every officer on the Seniority List gets a login.
         |
         | Done here rather than at submission, because the register says the
         | officers *appearing in the Seniority List* must have access and this is
         | the moment they appear. Idempotent, so re-uploading the chart creates
         | nothing for officers who already have an account.
         |
         | Outside the transaction above deliberately. Provisioning accounts is a
         | consequence of saving the list, not part of it: an officer whose account
         | cannot be created — a duplicate employee number in the master, say — must
         | not cost the department the chart it just filed. What happens instead is
         | that the accounts are reported and the list is saved.
         */
        $this->lastCandidateProvisioning = $this->candidateAccounts->provision($proposal);

        // After provisioning, so each officer is linked to the account just made.
        $this->employees->recordSeniorityList($proposal);

        return $proposal->fresh(['seniorityEntries']) ?? $proposal;
    }

    /**
     * Evaluation / Tabulation Chart (PPT S18) — M4 Phase 5, **reworked by the
     * business directive of 2026-08-22.**
     *
     * **This no longer writes employee identity.** The chart's officers and all
     * ten of their identity fields are projected from the approved Seniority List
     * when that list is saved; this method updates only what evaluation is
     * actually about — CR grades, loyalty, immovable property, tribal-area
     * service and the note. Identity fields in `$rows` are **ignored**, and an
     * `employee_number` that disagrees with the Seniority List is **refused**.
     *
     * Before this, S16, S17 and S18 each carried the same ten fields and nothing
     * reconciled them: an officer could hold one date of birth on the seniority
     * list and another on the chart, and because the chart is what the engine
     * scores, the least-verified copy was the one that decided the promotion.
     *
     * **The officer set is immutable here.** A payload that adds, drops or
     * renames an officer throws rather than being reconciled — enforced at this
     * layer as well as in the Form Request, because the Excel import calls
     * straight into here and never sees a request.
     *
     * Loyalty, Immovable Property and CR are still written per year (decision
     * Q4), and nothing here derives a mark, a total, an eligibility verdict or a
     * zone size — the chart is stored exactly as entered and the M5 Eligibility
     * Engine computes from it (architect directive).
     *
     * @param  array<int, array<string, mixed>>  $rows
     *
     * @throws WorkflowException when the officers do not match the Seniority List
     */
    public function saveEvaluationRows(DpcProposal $proposal, array $rows, ?User $actor = null): DpcProposal
    {
        $this->assertEditable($proposal);

        $this->candidates->applyEvaluationData($proposal, $rows);

        $this->recordSectionUpdate($proposal, 'evaluation_chart_updated', 'Evaluation chart updated', count($rows), $actor);

        return $proposal->fresh(['evaluationRows.crGrades', 'evaluationRows.loyaltyFlags', 'evaluationRows.propertyFlags']) ?? $proposal;
    }

    /**
     * One Activity Timeline entry per officer-section save (architect
     * Decision 4, 2026-08-13) — the committee section has done this since
     * Phase 2; working officers, seniority, and the evaluation chart now use
     * the identical pattern. For a system whose output is contested in
     * CAT/HC, "who last changed the evaluation chart, and when" has to be
     * answerable without reconstructing it from field-level audit rows.
     *
     * The actor is optional because ActivityTimelineService falls back to the
     * authenticated user; passing it explicitly keeps attribution correct for
     * callers that are not a plain HTTP request.
     */
    private function recordSectionUpdate(DpcProposal $proposal, string $event, string $description, int $rowCount, ?User $actor): void
    {
        $this->timeline->record(
            "dpc_proposal.{$event}",
            $proposal,
            "{$description} ({$rowCount} rows)",
            ['row_count' => $rowCount],
            $actor,
        );
    }

    /**
     * Final workflow validation (M4 Phase 7): the PPT's S14→S18 sequence must
     * actually be finished before the Administrative Head is asked to review
     * and sign it. Enforced here rather than only in the controller, so the
     * gate holds for any future caller.
     */
    public function submit(DpcProposal $proposal, User $actor, Request $request): void
    {
        // Not while a correction the AO sent to the Department Admin is open
        // (confirmed workflow, 2026-12-16): the DPC goes to the AH once the AO has
        // accepted the corrected data.
        $blocked = $this->correctionBlocker($proposal);

        if ($blocked !== null) {
            throw new WorkflowException($blocked);
        }

        $missing = $this->completeness->missingSections($proposal);

        /*
         | A Vacancy Management proposal stores, at submission, the promotion
         | vacancy the scoring engine fills — derived from the finalized record and
         | recorded in the vacancy-calculation audit like a chart's. Written before
         | the status changes, while the proposal is still the AO's.
         */
        if ($missing === [] && $proposal->usesVacancyMaster()) {
            $this->saveVacancies($proposal, $actor);
        }

        if ($missing !== []) {
            throw new WorkflowException((string) __('messages.errors.proposal_sections_incomplete', ['sections' => implode('; ', $missing)]));
        }

        $this->assertSignatureAvailable();

        // The AO eSigns the submission (MoM of 2026-10-29), as the AH eSigns the
        // approval: a failed or mismatched eSign submits nothing.
        try {
            DB::transaction(function () use ($proposal, $actor, $request): void {
                $this->submitSigned($proposal, $actor, $request);
            });
        } catch (SignatureVerificationFailed $e) {
            app(SecurityLog::class)->record('esign.'.$e->reason, $actor, context: ['subject' => 'dpc_proposal', 'id' => $proposal->id, 'action' => 'submit']);
            app(SignatureAttemptLog::class)->record($actor, $proposal, 'submit', $e->reason, $e->assertedName);

            throw new WorkflowException($e->getMessage());
        }

        $proposal->refresh();
    }

    private function submitSigned(DpcProposal $proposal, User $actor, Request $request): void
    {
        $locked = $this->lock($proposal);
        $from = $locked->status->value;
        $def = $this->engine->assertAllowed('dpc_proposal', 'submit', $from, $actor);

        if (! $this->allotments->isAllotted($actor, $locked, Role::AuthorizedOfficer)) {
            throw new WorkflowException((string) __('esign.errors.not_current_officer'));
        }

        $signature = $this->signatures->signVerified(
            $actor,
            $locked,
            $this->renderDocument($locked),
            "dpc-proposal-{$locked->id}-submission.txt",
            ['action' => 'submit'],
        );

        $locked->forceFill([
            'status' => DpcProposalStatus::Submitted->value,
            'submitted_at' => now(),
            'prepared_by' => $actor->id,

            // The finalized Vacancy Master position this submission was
            // reconciled against, if one exists — so a later revision of the
            // position does not change what the proposal was checked with.
            'vacancy_position_id' => app(VacancyMasterService::class)->finalizedForProposal($locked)?->id,
        ])->save();

        // Item 18: the revision records that it was submitted, by whom and
        // when. The proposal's own `submitted_at` is the *latest* submission;
        // the revision row is the one that will not be overwritten by the next.
        $this->revisions->recordSubmission($locked, $actor);

        $this->engine->record($locked, 'dpc_proposal', 'submit', $from, $def, $actor, $request, null, $signature->id, $locked->department_id);
    }

    /**
     * Why the DPC cannot go to the AH while a correction is open, or null: its
     * Pre-DPC sent back to the Department Admin, or a section of its Vacancy
     * Management record unlocked and not yet approved again by the AO (2026-12-16).
     */
    public function correctionBlocker(DpcProposal $proposal): ?string
    {
        $preDpc = $proposal->preDpcProposal;

        if ($preDpc === null) {
            return null;
        }

        $blocked = app(PreDpcCorrectionService::class)->blocksDpc($proposal);

        if ($blocked !== null) {
            return $blocked;
        }

        $record = app(VacancyMasterService::class)->recordForPreDpc($preDpc);

        return $record !== null && $record->isSectionRevision() && ($record->isDraft() || $record->isPendingApproval())
            ? (string) __('predpc.correction.errors.vacancy_revision_open')
            : null;
    }

    public function approve(DpcProposal $proposal, User $actor, Request $request): void
    {
        $this->assertSignatureAvailable();

        // Rule 4.4: every current document carries the Administrative Head's verification.
        $awaiting = app(EmployeeDetailsService::class)->documentsAwaitingHead($proposal);

        if ($awaiting > 0) {
            throw new WorkflowException(__('dpc.employee_details.verification.ah_pending', ['count' => $awaiting]));
        }

        // Rule 2.1: every PH claim is decided by the Administrative Head.
        $claims = app(EmployeeDetailsService::class)->phClaimsAwaitingHead($proposal);

        if ($claims > 0) {
            throw new WorkflowException(__('dpc.employee_details.ph.claims_pending', ['count' => $claims]));
        }

        // The candidates' verification needs its days set before anything is signed (2026-11-19).
        app(VerificationCycleService::class)->assertCanOpen($proposal);

        // The committee, composed by the AH, before the AH's eSign (MoM of 27 November 2026, point 4).
        if (($gap = app(DpcProposalCompletenessService::class)->committeeGap($proposal)) !== null) {
            throw new WorkflowException((string) __('dpc.committee.required_before_approval', ['detail' => $gap]));
        }

        // The Administrative Acceptance, uploaded for this sending, before the eSign (2026-11-30).
        $acceptance = app(AdministrativeAcceptanceService::class)->current($proposal);
        if ($acceptance === null) {
            throw new WorkflowException((string) __('dpc.administrative_acceptance.required'));
        }

        try {
            DB::transaction(function () use ($proposal, $actor, $request, $acceptance): void {
                $this->approveSigned($proposal, $actor, $request, $acceptance);
            });
        } catch (SignatureVerificationFailed $e) {
            // After the rollback, so the event survives it (2026-10-27).
            app(SecurityLog::class)->record('esign.'.$e->reason, $actor, context: ['subject' => 'dpc_proposal', 'id' => $proposal->id, 'action' => 'approve']);
            app(SignatureAttemptLog::class)->record($actor, $proposal, 'approve', $e->reason, $e->assertedName);

            throw new WorkflowException($e->getMessage());
        }

        $proposal->refresh();
    }

    /**
     * The AH's approval, inside the caller's transaction: re-checks the current
     * allotment under the lock and signs with a verified eSign (2026-10-27).
     */
    private function approveSigned(DpcProposal $proposal, User $actor, Request $request, ?DpcAdministrativeAcceptance $acceptance = null): void
    {
        $locked = $this->lock($proposal);
        $from = $locked->status->value;
        // The candidates verify their records before the Secretary sees the DPC — once
        // per DPC (2026-11-19); otherwise, and on a later approval, straight to the Secretary.
        $verification = app(VerificationCycleService::class);
        $opensVerification = $verification->opensOn($locked);
        $event = $opensVerification ? 'approve_to_verification' : 'approve';
        $def = $this->engine->assertAllowed('dpc_proposal', $event, $from, $actor);

        if (! $this->allotments->isAllotted($actor, $locked, Role::AdministrativeHead)) {
            throw new WorkflowException((string) __('esign.errors.not_current_officer'));
        }

        $signature = $this->signatures->signVerified(
            $actor,
            $locked,
            // The Administrative Acceptance it is sent with, by its digest (2026-11-30).
            $this->renderDocument($locked).($acceptance === null ? '' : "\nAdministrative Acceptance: {$acceptance->original_name} SHA-256 {$acceptance->sha256}"),
            "dpc-proposal-{$locked->id}.txt",
            ['action' => 'approve'],
        );
        $acceptance?->forceFill(['signature_id' => $signature->id])->save();

        // The DPC Number is **not** minted here any more (change item 18): it
        // was issued when the proposal was created, and it is the same string
        // through every return and resubmission. Minting at approval would
        // have meant a returned proposal had no number to be discussed by.
        //
        // The AH's approval sends the DPC to the Secretary, CGPSC, not yet to the
        // Chairman (2026-11-14): it is forwarded when the Secretary approves it.
        $locked->forceFill([
            'status' => ($opensVerification ? DpcProposalStatus::CandidateVerification : DpcProposalStatus::PendingSecretary)->value,
            'approved_by' => $actor->id,
            'approved_at' => now(),
            'signature_id' => $signature->id,
            'secretary_approved_by' => null,
            'secretary_approved_at' => null,
            'secretary_signature_id' => null,
            'forwarded_at' => null,
        ])->save();

        $this->revisions->recordApproval($locked);

        if ($opensVerification) {
            $verification->open($locked, $actor);
        }

        $this->engine->record(
            $locked, 'dpc_proposal', $event, $from, $def, $actor, $request, null, $signature->id, $locked->department_id,
            // The Secretary hears of it once the verification lets it through.
            notifyUserIds: $opensVerification ? [] : $this->activeUserIdsWithRole(Role::Secretary),
        );
    }

    /**
     * The Secretary, CGPSC approves a DPC the AH approved (2026-11-14), with an
     * eSign, and it is forwarded to the Chairman.
     */
    public function secretaryApprove(DpcProposal $proposal, User $actor, Request $request): void
    {
        $this->assertSignatureAvailable();

        try {
            DB::transaction(function () use ($proposal, $actor, $request): void {
                $locked = $this->lock($proposal);
                $from = $locked->status->value;
                $def = $this->engine->assertAllowed('dpc_proposal', 'secretary_approve', $from, $actor);

                $signature = $this->signatures->signVerified(
                    $actor,
                    $locked,
                    $this->renderDocument($locked),
                    "dpc-proposal-{$locked->id}-secretary.txt",
                    ['action' => 'secretary_approve'],
                );

                $locked->forceFill([
                    'status' => DpcProposalStatus::Approved->value,
                    'secretary_approved_by' => $actor->id,
                    'secretary_approved_at' => now(),
                    'secretary_signature_id' => $signature->id,
                    'forwarded_at' => now(),
                ])->save();

                $this->revisions->recordApproval($locked);

                $this->engine->record(
                    $locked, 'dpc_proposal', 'secretary_approve', $from, $def, $actor, $request, null, $signature->id, $locked->department_id,
                    notifyUserIds: $this->activeUserIdsWithRole(Role::Chairman),
                );
            });
        } catch (SignatureVerificationFailed $e) {
            app(SecurityLog::class)->record('esign.'.$e->reason, $actor, context: ['subject' => 'dpc_proposal', 'id' => $proposal->id, 'action' => 'secretary_approve']);
            app(SignatureAttemptLog::class)->record($actor, $proposal, 'secretary_approve', $e->reason, $e->assertedName);

            throw new WorkflowException($e->getMessage());
        }

        $proposal->refresh();
    }

    /**
     * The Secretary, CGPSC returns a DPC to the AO (2026-11-14): with the reason and
     * a supporting document, both kept on the revision returned. It comes back as
     * Returned — a new revision — and goes through the AH and the Secretary again.
     */
    public function secretaryReturn(DpcProposal $proposal, User $actor, string $remarks, UploadedFile $document, Request $request): void
    {
        DB::transaction(function () use ($proposal, $actor, $remarks, $document, $request): void {
            $locked = $this->lock($proposal);
            $from = $locked->status->value;
            $def = $this->engine->assertAllowed('dpc_proposal', 'secretary_return', $from, $actor);

            $disk = (string) config('dpc.documents.disk', 'local');
            $path = Storage::disk($disk)->putFile(sprintf('private/dpc-return-documents/%d', $locked->id), $document);

            if (! is_string($path)) {
                throw new WorkflowException((string) __('dpc.secretary.errors.document_not_stored'));
            }

            $locked->forceFill([
                'status' => DpcProposalStatus::Returned->value,
                'returned_at' => now(),
                'return_remarks' => $remarks,
            ])->save();

            $this->revisions->recordReturn($locked, $actor, $remarks, 'secretary', $path, $document->getClientOriginalName());

            $this->engine->record($locked, 'dpc_proposal', 'secretary_return', $from, $def, $actor, $request, $remarks, null, $locked->department_id);
        });

        $proposal->refresh();
    }

    /**
     * Active holders of a Commission role, reached by id — the role holds no
     * department, so a department query cannot find them.
     *
     * @return list<int>
     */
    private function activeUserIdsWithRole(Role $role): array
    {
        return User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn ($query) => $query->where('name', $role->value))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    public function return(DpcProposal $proposal, User $actor, string $remarks, Request $request): void
    {
        DB::transaction(function () use ($proposal, $actor, $remarks, $request): void {
            $locked = $this->lock($proposal);
            $from = $locked->status->value;
            $def = $this->engine->assertAllowed('dpc_proposal', 'return', $from, $actor);

            $locked->forceFill([
                'status' => DpcProposalStatus::Returned->value,
                'returned_at' => now(),
                'return_remarks' => $remarks,
            ])->save();

            /*
             | Item 18: this closes the revision that was returned and opens the
             | next one, bumping `revision_number` — and leaves `dpc_code` alone.
             |
             | DPC-2026-HED-0001 Revision 1 returned becomes DPC-2026-HED-0001
             | Revision 2. The number is the promotion exercise; the revision is
             | which attempt at it is being read.
             */
            $this->revisions->recordReturn($locked, $actor, $remarks);

            $transition = $this->engine->record($locked, 'dpc_proposal', 'return', $from, $def, $actor, $request, $remarks, null, $locked->department_id);

            // NEW for the allotted AO until the AO opens it (2026-12-16).
            foreach (app(ProposalAllotmentService::class)->recipientIds($locked, [Role::AuthorizedOfficer->value]) as $aoId) {
                app(NewItemTracker::class)->flag((int) $aoId, $locked, UserNewItem::DPC_RETURNED, 't'.$transition->id, (string) ($locked->dpc_code ?? $locked->citation()), route('dpc-proposals.show', $locked));
            }
        });

        $proposal->refresh();
    }

    /**
     * The AO takes the DPC back to correct it (MoM of 12 November 2026): from the AH,
     * or from CGPSC until the result is approved. It returns to the AO as Returned —
     * a new revision — and goes to the AH again, who approves it again; CGPSC must
     * then calculate again, since an earlier calculation is stale and can never be
     * approved.
     */
    public function recall(DpcProposal $proposal, User $actor, string $remarks, Request $request): void
    {
        DB::transaction(function () use ($proposal, $actor, $remarks, $request): void {
            $locked = $this->lock($proposal);
            $refusal = $this->recallRefusal($locked, $actor);

            if ($refusal !== null) {
                throw new WorkflowException($refusal);
            }

            $from = $locked->status->value;
            $def = $this->engine->assertAllowed('dpc_proposal', 'recall', $from, $actor);
            $text = (string) __('dpc.recall.remarks', ['remarks' => $remarks]);

            $locked->forceFill([
                'status' => DpcProposalStatus::Returned->value,
                'returned_at' => now(),
                'return_remarks' => $text,
            ])->save();

            $this->revisions->recordReturn($locked, $actor, $text);
            $this->engine->record($locked, 'dpc_proposal', 'recall', $from, $def, $actor, $request, $text, null, $locked->department_id);
        });

        $proposal->refresh();
    }

    /** Why the AO may not take this DPC back now, or null when they may. */
    public function recallRefusal(DpcProposal $proposal, ?User $actor): ?string
    {
        $proceeding = DpcProceeding::query()->where('dpc_proposal_id', $proposal->id)->latest('id')->first();

        return match (true) {
            ! in_array($proposal->status, [DpcProposalStatus::Submitted, DpcProposalStatus::Approved], true) => (string) __('dpc.recall.errors.status'),
            $proposal->proceeding_completed_at !== null => (string) __('dpc.completion.errors.already'),
            ! $this->allotments->isAllotted($actor, $proposal, Role::AuthorizedOfficer) => (string) __('dpc.completion.errors.not_ao'),
            $proceeding !== null && ($proceeding->closed_at !== null || $proceeding->cancelled_at !== null) => (string) __('dpc.recall.errors.result_approved'),
            default => null,
        };
    }

    public function cancel(DpcProposal $proposal, User $actor, Request $request): void
    {
        DB::transaction(function () use ($proposal, $actor, $request): void {
            $locked = $this->lock($proposal);
            $from = $locked->status->value;
            $def = $this->engine->assertAllowed('dpc_proposal', 'cancel', $from, $actor);

            $locked->forceFill(['status' => DpcProposalStatus::Cancelled->value, 'cancelled_at' => now()])->save();

            // A cancelled Review never took effect: its link goes, so the original can
            // be reviewed again (an original may carry only one link). The Review
            // proposal keeps `original_dpc_proposal_id` and its timeline.
            DpcReviewLink::query()
                ->where('review_dpc_proposal_id', $locked->id)
                ->whereNull('superseded_at')
                ->delete();

            $this->revisions->recordCancellation($locked);

            $this->engine->record($locked, 'dpc_proposal', 'cancel', $from, $def, $actor, $request, null, null, $locked->department_id);
        });

        $proposal->refresh();
    }

    private function lock(DpcProposal $proposal): DpcProposal
    {
        return DpcProposal::query()->whereKey($proposal->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Enforced at the Service layer, not just the Policy/HTTP layer
     * (architect directive: sections must become immutable once a
     * proposal is no longer DRAFT/RETURNED) — so a future caller that
     * bypasses the controller (e.g. the planned Excel import job) can't
     * accidentally mutate a submitted proposal.
     */
    private function assertEditable(DpcProposal $proposal): void
    {
        if (! $proposal->status->isEditable()) {
            throw new WorkflowException((string) __('messages.errors.section_can_no_longer_edited'));
        }
    }

    /**
     * AH approval is a legally significant signature, so production must
     * never sign with the mock provider (architect ruling, 2026-08-13).
     *
     * Keyed on the feature flag rather than on a provider name: the flag is
     * the single switch that decides which provider is bound, so checking
     * anything else could drift out of step with what actually signs. Outside
     * production the mock is the intended provider and approval proceeds
     * normally, which is what keeps UAT demonstrable end to end while CSC's
     * API is still outstanding.
     */
    private function assertSignatureAvailable(): void
    {
        if (app()->environment('production') && Feature::CscDigiSign->disabled()) {
            throw new WorkflowException((string) __('messages.errors.signing_unavailable_dpc'));
        }
    }

    /**
     * The document the Administrative Head actually signs (M4 Phase 7).
     *
     * A single approval covers every section (architect decision), so the
     * signed artefact has to *contain* every section — otherwise the AH's
     * signature attests to a header while the committee, officers, seniority
     * list, and evaluation chart it approved live only in mutable database
     * rows. This renders the whole proposal as it stood at the moment of
     * signing, which is what makes the signature evidentially useful if the
     * promotion is later contested.
     *
     * Mark and Remark are absent by design — they are M5 outputs and are not
     * part of what the department proposes.
     */
    private function renderDocument(DpcProposal $proposal): string
    {
        $proposal->loadMissing(
            'department', 'promotionToPost', 'promotionFromPost', 'dpcType',
            'committeeMembers', 'vacancies.vacancyType', 'vacancies.reservationCategory',
            'workingOfficers.reservationCategory', 'seniorityEntries.reservationCategory',
            'evaluationRows.reservationCategory', 'evaluationRows.crGrades',
            'evaluationRows.loyaltyFlags', 'evaluationRows.propertyFlags',
        );

        $date = static fn (?Carbon $value): string => $value?->format('d-m-Y') ?? '—';
        $lines = [];

        $lines[] = 'DETAILED DPC PROPOSAL (विस्तृत डी.पी.सी. प्रस्ताव)';
        $lines[] = str_repeat('=', 70);
        $lines[] = 'Department: '.($proposal->department->name ?? "#{$proposal->department_id}");
        $lines[] = "Proposal Reference: #{$proposal->id}";
        $lines[] = 'Generated At: '.now()->format('d-m-Y H:i:s');
        $lines[] = '';

        $lines[] = '1. SELECTION OF POSTS (S14)';
        $lines[] = "   Type of DPC: {$proposal->dpcType->name_en}";
        $lines[] = "   Post To:   {$proposal->promotionToPost->name} (Class {$proposal->promotionToPost->class_level->value})";
        $lines[] = "   Post From: {$proposal->promotionFromPost->name} (Class {$proposal->promotionFromPost->class_level->value})";
        $lines[] = '   Proposal Date: '.$date($proposal->proposal_date);
        $lines[] = '   Legal Stay in Effect: '.($proposal->legal_stay ? 'Yes' : 'No');
        $lines[] = '';

        $lines[] = '2. DPC COMMITTEE (S15)';
        foreach ($proposal->committeeMembers as $index => $member) {
            $lines[] = sprintf(
                '   %d. %s | %s | %s | %s | %s',
                $index + 1,
                $member->name,
                $member->designation ?? '—',
                $member->mobile ?? '—',
                $member->email ?? '—',
                EnumLabel::english($member->capacity),
            );
        }
        $lines[] = '';

        $lines[] = '3. WORKING OFFICERS & VACANCIES (S16)';
        $lines[] = '   Sanctioned Post Count: '.($proposal->sanctioned_post_count ?? '—');
        foreach ($proposal->vacancies as $vacancy) {
            $lines[] = "   Vacancy — {$vacancy->vacancyType->name_en} / {$vacancy->reservationCategory->code}: {$vacancy->count}";
        }
        foreach ($proposal->workingOfficers as $officer) {
            $lines[] = sprintf(
                '   %d. %s | DOB %s | %s | Roster %s',
                $officer->sn,
                $officer->name,
                $date($officer->dob),
                $officer->reservationCategory->code,
                $officer->roster_position ?? '—',
            );
        }
        $lines[] = '';

        $lines[] = '4. FINAL SENIORITY LIST (S17)';
        foreach ($proposal->seniorityEntries as $entry) {
            $lines[] = sprintf(
                '   %d. %s | DOB %s | %s | Joined %s | Posted on feeder %s | %s',
                $entry->seniority_number,
                $entry->name,
                $date($entry->dob),
                $entry->qualification ?? '—',
                $date($entry->date_of_joining_service),
                $date($entry->date_of_posting_on_promotion_from_post),
                $entry->reservationCategory->code ?? '—',
            );
        }
        $lines[] = '';

        $lines[] = '5. EVALUATION / TABULATION CHART (S18)';
        $lines[] = '   (Mark and Remark are computed by the Commission and are not part of this proposal.)';
        foreach ($proposal->evaluationRows as $row) {
            $cr = $row->crGrades->map(fn ($grade): string => $grade->year.':'.($grade->grade ?? '—'))->implode(' ');
            $loyalty = $row->loyaltyFlags->map(fn ($flag): string => $flag->year.':'.($flag->flag === null ? '—' : ($flag->flag ? 'Y' : 'N')))->implode(' ');
            $property = $row->propertyFlags->map(fn ($flag): string => $flag->year.':'.($flag->flag === null ? '—' : ($flag->flag ? 'Y' : 'N')))->implode(' ');

            $lines[] = sprintf('   %d. %s | DOB %s | %s | DOP %s', $row->sn, $row->name, $date($row->dob), $row->reservationCategory->code ?? '—', $date($row->date_of_posting_on_promotion_from_post));
            $lines[] = "      CR: {$cr}";
            $lines[] = "      Integrity: {$loyalty}";
            $lines[] = "      Immovable Property: {$property}";
            $lines[] = '      Note: '.($row->note ?? '—').' | Tribal-area service (yrs): '.($row->tribal_area_service_years ?? '—');
        }
        $lines[] = '';

        $lines[] = str_repeat('=', 70);
        $lines[] = 'Approved and digitally signed by the Administrative Head, and forwarded to';
        $lines[] = 'the Chhattisgarh Public Service Commission (S19).';

        return implode("\n", $lines);
    }

    /**
     * The post name to snapshot on an officer row (DPC-MODULE-FIX-001).
     *
     * **A Post is a master entity and is never typed.** The screens send
     * `promotion_to_post_id` / `promotion_from_post_id` — an id chosen from the
     * Department Post master — and this resolves it to that master row's name.
     *
     * **The snapshot still stores the name, and that is deliberate rather than a
     * compromise.** Every officer table in this application is a point-in-time
     * snapshot with no live foreign key (the ten-field standard), so that a
     * concluded proposal cannot change because a master was edited afterwards. A
     * foreign key here would undo exactly the property the snapshot exists to
     * provide, and would need a schema change to get there. Resolving the id at
     * write time gives both: the officer cannot invent a post, and the record
     * still says what the post was called when the DPC ran.
     *
     * Falls back to the posted name when no id is given, because the three CSV
     * importers carry post **names** — a department filling in a spreadsheet has
     * no access to our primary keys. That is the same reasoning that makes
     * `reservation_category` a code on a sheet and an id on a form.
     *
     * @param  array<string, mixed>  $row
     */
    private function postName(array $row, string $side): ?string
    {
        $id = $row["promotion_{$side}_post_id"] ?? null;

        if (is_numeric($id)) {
            $name = DepartmentPost::query()->whereKey((int) $id)->value('name');

            if ($name !== null) {
                return (string) $name;
            }
        }

        $typed = $row["promotion_{$side}_post"] ?? null;

        return is_string($typed) && $typed !== '' ? $typed : null;
    }
}
