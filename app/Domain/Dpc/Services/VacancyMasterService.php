<?php

declare(strict_types=1);

namespace App\Domain\Dpc\Services;

use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\Dpc\Enums\DpcProposalStatus;
use App\Domain\Dpc\Enums\VacancyEntryEligibility;
use App\Domain\Dpc\Enums\VacancyEntryKind;
use App\Domain\Dpc\Enums\VacancyPositionStatus;
use App\Domain\Dpc\Enums\VacancyReason;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Dpc\Models\VacancyPosition;
use App\Domain\Dpc\Models\VacancyPositionEntry;
use App\Domain\Dpc\Models\VacancyPositionSanctionedStrength;
use App\Domain\Dpc\Models\VacancyPositionWorkingStrength;
use App\Domain\Employee\Services\EmployeeDirectory;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\Master\Models\RecruitmentRule;
use App\Domain\PreDpc\Enums\PreDpcStatus;
use App\Domain\PreDpc\Models\PreDpcProposal;
use App\Domain\Proceeding\Models\DpcProceeding;
use App\Domain\Shared\Services\ActivityTimelineService;
use App\Domain\Shared\Workflow\WorkflowException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The Vacancy Master: the CGPSC Administrator's year-wise vacancy position for one
 * post of one department.
 *
 * ### What it reuses rather than repeats
 *
 *  - The sanctioned strength is entered by the Administrator for each Vacancy Year
 *    (1 January – 31 December) with its sanctioning order and PDF. It is NOT read
 *    from the Department Post Mapping: a sanctioned strength can change from one year
 *    to the next on its own order. The mapping still identifies the post in force on
 *    1 January and leads to its Recruitment Rule.
 *  - The Vacancy Year window, the Recruitment Rule lookup, the rounding and the
 *    promotion / direct quota arithmetic are `VacancyEngine`'s
 *    (`periodForYear`, `recruitmentRuleFor`, `quotaPosition`). There is one
 *    quota calculation in the application.
 *  - Documents follow the record-gap discipline: private disk, hash of the bytes
 *    that arrived, streamed only to an authorised user.
 *
 * ### Since 2026-10-30
 *
 * One record per approved Pre-DPC (its post, year and promotion share), counted as
 * A clear + B deputation + C anticipated — see `breakdown()`. Whether a row counts
 * is decided from its own dates when it is saved; no row waits for verification.
 */
class VacancyMasterService
{
    public function __construct(
        private readonly VacancyEngine $engine,
        private readonly ActivityTimelineService $timeline,
        private readonly EmployeeDirectory $employees,
    ) {}

    // ------------------------------------------------------------------ reading

    /**
     * Every post of the department, as it stood on 1 January of the year, with its
     * current position (if any) and that position's figures.
     *
     * @return list<array{name: string, mapping: DepartmentPost|null, any: DepartmentPost, position: VacancyPosition|null, breakdown: array<string, mixed>|null}>
     */
    public function postsFor(Department $department, int $year): array
    {
        $chains = DepartmentPost::query()
            ->where('department_id', $department->id)
            ->orderBy('name')
            ->orderByDesc('id')
            ->get()
            ->groupBy('name');

        $positions = VacancyPosition::query()
            ->where('department_id', $department->id)
            ->where('vacancy_year', $year)
            ->with('sanctionedStrength', 'workingStrength', 'entries')
            ->get()
            ->groupBy('post_name')
            ->map(fn (Collection $revisions): VacancyPosition => $revisions->sortByDesc('revision')->first());

        $rows = [];

        foreach ($chains as $name => $mappings) {
            $position = $positions->get((string) $name);

            $rows[] = [
                'name' => (string) $name,
                'mapping' => $this->mappingInForce($mappings, $year),
                'any' => $mappings->first(),
                'position' => $position,
                'breakdown' => $position === null ? null : $this->breakdown($position),
            ];
        }

        return $rows;
    }

    /**
     * The Vacancy Year's first and last day.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function period(int $year): array
    {
        return $this->engine->periodForYear($year);
    }

    /**
     * The mapping row in force on 1 January of `$year` among one post's rows.
     *
     * @param  Collection<int, DepartmentPost>  $mappings
     */
    public function mappingInForce(Collection $mappings, int $year): ?DepartmentPost
    {
        [$from] = $this->engine->periodForYear($year);

        return $mappings
            ->filter(fn (DepartmentPost $post): bool => ($post->effective_from === null || $post->effective_from->lte($from))
                && ($post->effective_to === null || $post->effective_to->gte($from)))
            ->sortByDesc(fn (DepartmentPost $post): string => $post->effective_from?->toDateString() ?? '0000-00-00')
            ->first();
    }

    /**
     * The latest revision of a post's position for the year, or null.
     */
    public function current(int $departmentId, string $postName, int $year): ?VacancyPosition
    {
        return VacancyPosition::query()
            ->where('department_id', $departmentId)
            ->where('post_name', $postName)
            ->where('vacancy_year', $year)
            ->orderByDesc('revision')
            ->first();
    }

    /**
     * The finalized position in force — the only one a DPC proposal may rely on.
     */
    public function finalized(int $departmentId, string $postName, int $year): ?VacancyPosition
    {
        return VacancyPosition::query()
            ->where('department_id', $departmentId)
            ->where('post_name', $postName)
            ->where('vacancy_year', $year)
            ->where('status', VacancyPositionStatus::Finalized->value)
            ->orderByDesc('revision')
            ->first();
    }

    /**
     * The finalized position for a DPC proposal's department, Promotion To Post
     * and DPC Year.
     */
    public function finalizedForProposal(DpcProposal $proposal): ?VacancyPosition
    {
        $post = $proposal->promotionToPost;
        $year = $proposal->dpc_year ?: $proposal->proposal_date->year;

        if ($post === null) {
            return null;
        }

        return $this->finalized((int) $proposal->department_id, $post->name, (int) $year);
    }

    /**
     * Every revision of a post's position for the year, newest first.
     *
     * @return Collection<int, VacancyPosition>
     */
    public function revisions(int $departmentId, string $postName, int $year): Collection
    {
        return VacancyPosition::query()
            ->where('department_id', $departmentId)
            ->where('post_name', $postName)
            ->where('vacancy_year', $year)
            ->with('finalizer')
            ->orderByDesc('revision')
            ->get();
    }

    /**
     * The 1 April seniority reference date for a Vacancy Year — rule 1.6, "as on
     * 1 April of the preceding year".
     */
    public function seniorityReferenceDate(int $year): Carbon
    {
        return Carbon::create($year - 1, 4, 1)->startOfDay();
    }

    // ------------------------------------------------------------ calculation

    /**
     * Every figure of the record, how each was reached, and what still stops it from
     * being finalized (decisions of 2026-10-30):
     *
     *     working = the figure entered
     *             + officers of other departments on deputation here     (B1 rows)
     *             + our officers on deputation elsewhere                 (B2 rows)
     *             + officers retiring or promoted to a higher post       (C rows)
     *             (B2 and C added since 2026-11-04: "ye sab bhi working
     *             officer me count hone chahiye")
     *     A  clear              = sanctioned − working
     *     B1 deputation ending  = B1 rows whose deputation ends in the Vacancy Year
     *     B2 deputation out     = our officers away more than one year by 31 December
     *                             with no promotion made against their post
     *     C  anticipated        = retirements and promotions to a higher post in the year
     *     total                 = A + B1 + B2 + C, never above the sanctioned strength
     *     promotion vacancy     = total × the Pre-DPC's promotion share (rule 1.3 rounding)
     *     direct vacancy        = total − promotion vacancy
     *
     * A finalized or superseded record answers from its frozen snapshot, so a later
     * change to a mapping, a rule or the Pre-DPC never alters it.
     *
     * @return array<string, mixed>
     */
    public function breakdown(VacancyPosition $position): array
    {
        if (! $position->isDraft() && is_array($position->breakdown)) {
            return $position->breakdown;
        }

        $position->loadMissing('sanctionedStrength', 'workingStrength', 'entries', 'preDpcProposal');

        [$from, $to] = $this->engine->periodForYear($position->vacancy_year);
        $mapping = $this->mappingFor($position);
        $rule = $this->ruleFor($position, $from);
        $preDpc = $position->preDpcProposal;
        // Entered for this Vacancy Year — never the Post Mapping's figure.
        $sanctionedRecord = $position->sanctionedStrength;
        $sanctioned = $sanctionedRecord?->sanctioned_total;
        // The Pre-DPC's share; the Recruitment Rule's only for a record without one.
        $percentage = $preDpc !== null ? $preDpc->promotion_recruitment_pct : $rule?->promotion_recruitment_pct;
        $working = $position->workingStrength;

        $active = $position->entries->filter(fn (VacancyPositionEntry $entry): bool => $entry->isActive());
        $ofKind = fn (VacancyEntryKind $kind): Collection => $active->filter(fn (VacancyPositionEntry $entry): bool => $entry->kind === $kind);
        $counted = fn (Collection $entries): int => (int) $entries->filter(fn (VacancyPositionEntry $entry): bool => $entry->isCounted())->sum('vacancy_count');

        $incoming = $ofKind(VacancyEntryKind::DeputationIn);
        $outgoing = $ofKind(VacancyEntryKind::Deputation);
        $anticipated = $ofKind(VacancyEntryKind::Anticipated);
        $pending = $active->filter(fn (VacancyPositionEntry $entry): bool => $entry->eligibility === VacancyEntryEligibility::PendingVerification);

        // The working strength entered is every officer working on the post on
        // 1 January, B1, B2 and C included; those rows name some of them and can
        // never be more than it (2026-11-04).
        $workingTotal = $working?->working_total;
        $named = (int) $incoming->sum('vacancy_count') + (int) $outgoing->sum('vacancy_count') + (int) $anticipated->sum('vacancy_count');
        $own = $workingTotal === null ? null : max(0, $workingTotal - $named);
        $clear = $sanctioned === null || $workingTotal === null ? null : max(0, $sanctioned - $workingTotal);
        $deputationIn = $counted($incoming);
        $deputationOut = $counted($outgoing);
        $arising = $counted($anticipated);
        $total = $clear === null ? null : $clear + $deputationIn + $deputationOut + $arising;

        $quota = $total === null
            ? null
            : $this->engine->quotaPosition($total, $percentage === null ? null : (string) $percentage, 0, 0);

        $issues = [];

        if ($preDpc === null) {
            $issues[] = ['key' => 'no_pre_dpc', 'params' => ['year' => $position->vacancy_year]];
        } elseif ($preDpc->status !== PreDpcStatus::Approved) {
            // Started on a Pre-DPC in progress (2026-11-04); finalized after its approval.
            $issues[] = ['key' => 'pre_dpc_not_approved', 'params' => ['number' => $preDpc->pre_dpc_number]];
        }

        if ($mapping === null) {
            $issues[] = ['key' => 'no_mapping', 'params' => ['date' => $from->format('d-m-Y')]];
        }

        if ($sanctionedRecord === null) {
            $issues[] = ['key' => 'sanctioned_not_entered', 'params' => ['year' => $position->vacancy_year]];
        }

        if ($working === null) {
            $issues[] = ['key' => 'working_not_entered', 'params' => []];
        } elseif ($working->working_direct === null || $working->working_promotion === null) {
            // Entered before 2026-12-16, or on the old screen: shown blank, never
            // taken as zero, and asked for before the record is finalized.
            $issues[] = ['key' => 'working_split_not_entered', 'params' => []];
        } elseif ($working->working_direct + $working->working_promotion !== $workingTotal) {
            $issues[] = ['key' => 'working_split_mismatch', 'params' => [
                'direct' => $working->working_direct,
                'promotion' => $working->working_promotion,
                'sum' => $working->working_direct + $working->working_promotion,
                'total' => $workingTotal,
            ]];
        }

        if ($workingTotal !== null && $sanctioned !== null && $workingTotal > $sanctioned) {
            $issues[] = ['key' => 'working_exceeds_sanctioned', 'params' => [
                'working' => $workingTotal,
                'sanctioned' => $sanctioned,
            ]];
        }

        if ($workingTotal !== null && $named > $workingTotal) {
            $issues[] = ['key' => 'named_exceed_working', 'params' => ['named' => $named, 'working' => $workingTotal]];
        }

        if ($percentage === null) {
            $issues[] = ['key' => 'no_percentage', 'params' => []];
        }

        if ($pending->isNotEmpty()) {
            $issues[] = ['key' => 'pending_entries', 'params' => ['count' => $pending->count()]];
        }

        // A C retirement no longer in this year — carried into a revision from a
        // record finalized under the earlier check (safety audit of 2026-12-06) — is
        // shown for the officer to withdraw, never dropped silently.
        $outside = $anticipated->filter(fn (VacancyPositionEntry $entry): bool => $entry->reason === VacancyReason::Retirement
            && ! self::retirementInYear($entry->effective_date, $from, $to));

        if ($outside->isNotEmpty()) {
            $issues[] = ['key' => 'retirement_outside_year', 'params' => ['names' => $outside->pluck('officer_name')->implode(', ')]];
        }

        if ($total !== null && $total > $sanctioned) {
            $issues[] = ['key' => 'total_exceeds_sanctioned', 'params' => ['total' => $total, 'sanctioned' => $sanctioned]];
        }

        return [
            'scheme' => 2,
            'vacancy_year' => $position->vacancy_year,
            'period_from' => $from->toDateString(),
            'period_to' => $to->toDateString(),
            'department_post_id' => $mapping?->id,
            'pre_dpc_proposal_id' => $preDpc?->id,
            'pre_dpc_number' => $preDpc?->pre_dpc_number,
            'sanctioned' => $sanctioned,
            'sanctioned_order' => $sanctionedRecord === null ? null : [
                'order_number' => $sanctionedRecord->order_number,
                'order_date' => $sanctionedRecord->order_date->toDateString(),
                'document_sha256' => $sanctionedRecord->sha256,
            ],
            'recruitment_rule_id' => $rule?->id,
            'recruitment_rule_version' => $rule?->version,
            'promotion_percentage' => $percentage === null ? null : number_format((float) $percentage, 2, '.', ''),
            'rounding' => $this->engine->rounding(),
            'working' => $working === null ? null : [
                'total' => $workingTotal,
                'own' => $own,
                'deputation_in' => (int) $incoming->sum('vacancy_count'),
                'deputation_out' => (int) $outgoing->sum('vacancy_count'),
                'anticipated' => (int) $anticipated->sum('vacancy_count'),
                // Recorded again since 2026-12-16 (Direct + Promotion = total). The
                // vacancy is still split by the Pre-DPC's share, not by these.
                'promotion' => $working->working_promotion,
                'direct' => $working->working_direct,
                'deputation' => (int) $incoming->sum('vacancy_count'),
                'order_number' => $working->order_number,
                'order_date' => $working->order_date?->toDateString(),
                'document_sha256' => $working->sha256,
            ],
            'retirement_age' => $mapping?->retirement_age,
            'opening_vacancy' => $clear,
            'clear_vacancy' => $clear,
            'deputation_in_vacancy' => $deputationIn,
            'deputation_out_vacancy' => $deputationOut,
            'anticipated_vacancy' => $arising,
            'retirement_vacancy' => $counted($anticipated->filter(fn (VacancyPositionEntry $entry): bool => $entry->reason === VacancyReason::Retirement)),
            'total_vacancy' => $total,
            'final_quota' => $quota,
            'final_total' => $total,
            'entries' => $active->map(fn (VacancyPositionEntry $entry): array => [
                'uuid' => $entry->uuid,
                'kind' => $entry->kind->value,
                'reason' => $entry->reason->value,
                'officer_name' => $entry->officer_name,
                'employee_number' => $entry->employee_number,
                'count' => $entry->vacancy_count,
                'effective_date' => $entry->effective_date->toDateString(),
                // A total of promotions to a higher post has no date of its own (2026-12-16).
                'higher_post_total' => $entry->isHigherPostTotal(),
                // So an uploaded list's date of birth can be checked against the
                // one recorded here (2026-11-13).
                'date_of_birth' => $entry->date_of_birth?->toDateString(),
                'deputation_from' => $entry->deputation_from?->toDateString(),
                'deputation_to' => $entry->deputation_to?->toDateString(),
                'promotion_made' => $entry->promotion_made,
                'deputation_only_post' => $entry->deputation_only_post,
                'eligibility' => $entry->eligibility->value,
                'counted' => $entry->isCounted(),
                'order_number' => $entry->order_number,
                'document_sha256' => $entry->sha256,
            ])->values()->all(),
            'issues' => $issues,
            'complete' => $issues === [],
        ];
    }

    /**
     * Whether a breakdown is of a record kept after 2026-10-30 (A + B + C). Older
     * finalized records keep their own figures and are read the old way.
     *
     * @param  array<string, mixed>|null  $breakdown
     */
    public static function isPerPreDpc(?array $breakdown): bool
    {
        return (int) ($breakdown['scheme'] ?? 1) === 2;
    }

    /**
     * A one-word state for the department listing.
     *
     * @param  array<string, mixed>|null  $breakdown
     */
    public function statusKey(?VacancyPosition $position, ?array $breakdown): string
    {
        if ($position === null) {
            return 'not_started';
        }

        if (! $position->isDraft()) {
            return $position->status->value;
        }

        if ($breakdown !== null && $breakdown['sanctioned'] === null) {
            return 'sanctioned_not_entered';
        }

        if ($breakdown !== null && $breakdown['working'] === null) {
            return 'working_not_entered';
        }

        return ($breakdown['complete'] ?? false) ? 'ready' : 'incomplete';
    }

    // ---------------------------------------------------------------- writing

    /**
     * Open the draft for a post and year, or return the draft already open.
     *
     * A record belongs to the Pre-DPC of the department, post and year (2026-10-30):
     * its year and post come from it, and so does the promotion share. Since
     * 2026-11-04 the AO may start it while the Pre-DPC is still in progress; it is
     * finalized only once that Pre-DPC is approved.
     *
     * @throws WorkflowException when no Pre-DPC exists, or a finalized record does (correct it by revision)
     */
    public function openDraft(Department $department, DepartmentPost $post, int $year, User $actor): VacancyPosition
    {
        $this->assertYear($year);

        if ($post->department_id !== $department->id) {
            throw new WorkflowException(__('vacancymaster.errors.post_not_in_department'));
        }

        $preDpc = $this->preDpcFor($department->id, $post->name, $year);

        if ($preDpc === null) {
            throw new WorkflowException(__('vacancymaster.errors.no_approved_pre_dpc', ['post' => $post->name, 'year' => $year]));
        }

        return DB::transaction(function () use ($department, $post, $year, $actor, $preDpc): VacancyPosition {
            $current = $this->current($department->id, $post->name, $year);

            if ($current !== null && $current->isDraft()) {
                if ($current->pre_dpc_proposal_id !== $preDpc->id) {
                    $current->forceFill(['pre_dpc_proposal_id' => $preDpc->id])->save();
                }

                return $current;
            }

            if ($current !== null) {
                throw new WorkflowException(__('vacancymaster.errors.already_finalized'));
            }

            [$from, $to] = $this->engine->periodForYear($year);
            $mapping = $this->mappingInForce($this->chain($department->id, $post->name), $year);

            $position = VacancyPosition::query()->create([
                'department_id' => $department->id,
                'post_name' => $post->name,
                'department_post_id' => $mapping?->id,
                'pre_dpc_proposal_id' => $preDpc->id,
                'vacancy_year' => $year,
                'revision' => 1,
                'status' => VacancyPositionStatus::Draft->value,
                'period_from' => $from->toDateString(),
                'period_to' => $to->toDateString(),
                'created_by' => $actor->id,
            ]);

            $this->record('vacancy_position.draft_opened', $position, __('vacancymaster.timeline.draft_opened', [
                'post' => $position->post_name,
                'year' => $year,
            ]), ['pre_dpc' => $preDpc->pre_dpc_number], $actor);

            return $position;
        });
    }

    /**
     * The sanctioned posts split by the Pre-DPC's recruitment quotas (2026-12-15): the
     * percentages the Pre-DPC's terms sanction, applied to the sanctioned total. Direct
     * Recruitment is rounded down and Promotion takes the rest, so the two always add
     * up to the total. Null while either the total or the Pre-DPC's quota is missing.
     *
     * @return array{direct: int, promotion: int, direct_pct: float, promotion_pct: float}|null
     */
    public function sanctionedSplit(VacancyPosition $position, ?int $total): ?array
    {
        $preDpc = $position->preDpcProposal
            ?? $this->preDpcFor((int) $position->department_id, (string) $position->post_name, (int) $position->vacancy_year);

        if ($total === null || $preDpc === null) {
            return null;
        }

        $directPct = (float) $preDpc->direct_recruitment_pct;
        // Rounded first, so 10 × 30% is 3 and not 2.9999…, then floored.
        $direct = (int) floor(round($total * $directPct / 100, 6));

        return [
            'direct' => $direct,
            'promotion' => $total - $direct,
            'direct_pct' => $directPct,
            'promotion_pct' => (float) $preDpc->promotion_recruitment_pct,
        ];
    }

    /**
     * The Pre-DPC a record is kept for (2026-11-04): the approved, active one, or
     * else the one still in progress (draft, returned or submitted).
     */
    /** A count from a form or a caller: null when not given, never a guessed zero. */
    private static function countOrNull(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }

    public function preDpcFor(int $departmentId, string $postName, int $year): ?PreDpcProposal
    {
        return $this->approvedPreDpc($departmentId, $postName, $year)
            ?? PreDpcProposal::query()
                ->whereIn('status', [PreDpcStatus::Draft->value, PreDpcStatus::Returned->value, PreDpcStatus::Submitted->value])
                ->where('department_id', $departmentId)
                ->where('dpc_year', $year)
                ->whereHas('promotionToPost', fn ($query) => $query->where('name', $postName))
                ->latest('id')
                ->first();
    }

    /**
     * The approved, active Pre-DPC of a department's post for a DPC year — the one a
     * finalized Vacancy Management record is kept for.
     */
    public function approvedPreDpc(int $departmentId, string $postName, int $year): ?PreDpcProposal
    {
        return PreDpcProposal::query()
            ->activeApproved()
            ->where('department_id', $departmentId)
            ->where('dpc_year', $year)
            ->whereHas('promotionToPost', fn ($query) => $query->where('name', $postName))
            ->latest('approved_at')
            ->first();
    }

    /**
     * Record (or correct) the sanctioned strength for the Vacancy Year.
     *
     * Entered year by year with the sanctioning order and its PDF. A second save is a
     * correction: it needs a reason, and the earlier figure stays in the history.
     *
     * @param  array{sanctioned_total: int, order_number: string, order_date: string, remarks?: string|null, correction_reason?: string|null}  $data
     */
    public function saveSanctionedStrength(VacancyPosition $position, array $data, ?UploadedFile $document, User $actor): VacancyPositionSanctionedStrength
    {
        $this->assertSectionEditable($position, self::SECTION_STRENGTH);

        if ($document === null) {
            throw new WorkflowException(__('vacancymaster.errors.document_required'), 'document');
        }

        $total = (int) $data['sanctioned_total'];
        $previous = $position->sanctionedStrength;
        $reason = trim((string) ($data['correction_reason'] ?? ''));

        if ($previous !== null && $reason === '') {
            throw new WorkflowException(__('vacancymaster.errors.correction_reason_required'), 'correction_reason');
        }

        return $this->withStored($document, $position, 'sanctioned-strength', function (array $stored) use ($position, $data, $actor, $total, $previous, $reason): VacancyPositionSanctionedStrength {

            $row = VacancyPositionSanctionedStrength::query()->create([
                'vacancy_position_id' => $position->id,
                'sanctioned_total' => $total,
                'order_number' => trim((string) $data['order_number']),
                'order_date' => Carbon::parse((string) $data['order_date'])->toDateString(),
                ...$stored,
                'remarks' => $this->clean($data['remarks'] ?? null),
                'correction_reason' => $previous === null ? null : $reason,
                'recorded_by' => $actor->id,
                'recorded_at' => now(),
            ]);

            $position->forceFill(['sanctioned_strength_id' => $row->id])->save();
            $position->unsetRelation('sanctionedStrength');
            $this->assertWithinSanctioned($position, 'sanctioned_total');

            $this->record(
                $previous === null ? 'vacancy_position.sanctioned_strength_recorded' : 'vacancy_position.sanctioned_strength_corrected',
                $position,
                __($previous === null ? 'vacancymaster.timeline.sanctioned_recorded' : 'vacancymaster.timeline.sanctioned_corrected', [
                    'post' => $position->post_name,
                    'year' => $position->vacancy_year,
                    'from' => $previous->sanctioned_total ?? '—',
                    'to' => $total,
                ]),
                [
                    'previous' => $previous?->only(['sanctioned_total', 'order_number']),
                    'sanctioned_total' => $total,
                    'order_number' => $row->order_number,
                    'document_sha256' => $row->sha256,
                    'correction_reason' => $row->correction_reason,
                ],
                $actor,
            );

            return $row;
        });
    }

    /**
     * Record (or correct) the sanctioned and working strength together, from one
     * screen with one sanctioning order (2026-10-31).
     *
     * Only what changed is written. The order, its date and PDF are asked for when the
     * sanctioned figure is new or changes; a change to the working figure alone needs
     * no new document. When the sanctioned figure is lowered the working figure is
     * written first, so the ceiling is judged on the new pair, not a half-saved one.
     *
     * @param  array{sanctioned_total: int, working_total: int, working_direct?: int|string|null, working_promotion?: int|string|null, order_number?: string|null, order_date?: string|null, remarks?: string|null, correction_reason?: string|null}  $data
     */
    public function saveStrength(VacancyPosition $position, array $data, ?UploadedFile $document, User $actor): void
    {
        $this->assertSectionEditable($position, self::SECTION_STRENGTH);

        $sanctioned = (int) $data['sanctioned_total'];
        $working = (int) $data['working_total'];
        // Working Officers by Direct Recruitment and by Promotion (2026-12-16).
        $direct = self::countOrNull($data['working_direct'] ?? null);
        $promotion = self::countOrNull($data['working_promotion'] ?? null);
        $previousSanctioned = $position->sanctionedStrength;
        $previousWorking = $position->workingStrength;
        $sanctionedChanged = $previousSanctioned === null || $previousSanctioned->sanctioned_total !== $sanctioned;
        $workingChanged = $previousWorking === null || $previousWorking->working_total !== $working
            || ($direct !== null && $previousWorking->working_direct !== $direct)
            || ($promotion !== null && $previousWorking->working_promotion !== $promotion);

        if (! $sanctionedChanged && ! $workingChanged) {
            throw new WorkflowException(__('vacancymaster.errors.strength_unchanged'), 'sanctioned_total');
        }

        if ($sanctionedChanged) {
            foreach (['order_number', 'order_date'] as $field) {
                if (trim((string) ($data[$field] ?? '')) === '') {
                    throw new WorkflowException(__('vacancymaster.errors.sanctioned_order_required'), $field);
                }
            }
        }

        $saved = null;
        $writeSanctioned = function () use ($position, $data, $document, $actor, $sanctioned, &$saved): void {
            $saved = $this->saveSanctionedStrength($position, [...$data, 'sanctioned_total' => $sanctioned], $document, $actor);
        };
        $writeWorking = function () use ($position, $data, $actor, $working, $direct, $promotion, $sanctionedChanged): void {
            $this->saveWorkingStrength($position, [
                'working_total' => $working,
                'working_direct' => $direct,
                'working_promotion' => $promotion,
                // The figures are certified by the same order when it was given now.
                'order_number' => $sanctionedChanged ? ($data['order_number'] ?? null) : null,
                'order_date' => $sanctionedChanged ? ($data['order_date'] ?? null) : null,
                'remarks' => $data['remarks'] ?? null,
                'correction_reason' => $data['correction_reason'] ?? null,
            ], null, $actor);
            $position->unsetRelation('workingStrength');
        };

        try {
            DB::transaction(function () use ($previousSanctioned, $sanctioned, $sanctionedChanged, $workingChanged, $writeSanctioned, $writeWorking): void {
                $order = $previousSanctioned !== null && $sanctioned < $previousSanctioned->sanctioned_total
                    ? [[$workingChanged, $writeWorking], [$sanctionedChanged, $writeSanctioned]]
                    : [[$sanctionedChanged, $writeSanctioned], [$workingChanged, $writeWorking]];

                foreach ($order as [$changed, $write]) {
                    if ($changed) {
                        $write();
                    }
                }
            });
        } catch (\Throwable $e) {
            // The sanctioned row was rolled back with the rest; its PDF goes too.
            if ($saved instanceof VacancyPositionSanctionedStrength) {
                Storage::disk((string) $saved->disk)->delete($saved->path);
            }

            throw $e;
        }
    }

    /**
     * Record (or correct) the working strength as on 1 January: one figure, our own
     * officers on the post, those away on deputation included. Officers of other
     * departments working here on deputation are named row by row (B1) and added to
     * it. The order and its PDF are optional.
     *
     * @param  array{working_total: int, working_direct?: int|string|null, working_promotion?: int|string|null, order_number?: string|null, order_date?: string|null, remarks?: string|null, correction_reason?: string|null}  $data
     */
    public function saveWorkingStrength(VacancyPosition $position, array $data, ?UploadedFile $document, User $actor): VacancyPositionWorkingStrength
    {
        $this->assertSectionEditable($position, self::SECTION_STRENGTH);

        $total = (int) $data['working_total'];
        $previous = $position->workingStrength;
        $reason = trim((string) ($data['correction_reason'] ?? ''));
        // Officers on deputation in or out, and those retiring, are counted in one of
        // the two by how they were recruited — never separately (2026-12-16).
        $direct = self::countOrNull($data['working_direct'] ?? null);
        $promotion = self::countOrNull($data['working_promotion'] ?? null);

        if (($direct === null) !== ($promotion === null)) {
            throw new WorkflowException(__('vacancymaster.errors.working_split_both'), $direct === null ? 'working_direct' : 'working_promotion');
        }

        if ($direct !== null && $direct + $promotion !== $total) {
            throw new WorkflowException(__('vacancymaster.errors.working_split_mismatch', [
                'direct' => $direct, 'promotion' => $promotion, 'sum' => $direct + $promotion, 'total' => $total,
            ]), 'working_direct');
        }

        // Entering the split for the first time on an older record, the total as it
        // was, corrects nothing: no reason is asked for that alone (2026-12-16).
        $firstSplitOnly = $previous !== null && $direct !== null
            && $previous->working_direct === null && $previous->working_promotion === null
            && $previous->working_total === $total;

        if ($previous !== null && $reason === '' && ! $firstSplitOnly) {
            throw new WorkflowException(__('vacancymaster.errors.correction_reason_required'), 'correction_reason');
        }

        return $this->withStored($document, $position, 'working-strength', function (array $stored) use ($position, $data, $actor, $total, $direct, $promotion, $previous, $reason): VacancyPositionWorkingStrength {
            $row = VacancyPositionWorkingStrength::query()->create([
                'vacancy_position_id' => $position->id,
                'working_total' => $total,
                'working_direct' => $direct,
                'working_promotion' => $promotion,
                'exceeds_sanctioned_acknowledged' => false,
                'order_number' => $this->clean($data['order_number'] ?? null),
                'order_date' => empty($data['order_date']) ? null : Carbon::parse((string) $data['order_date'])->toDateString(),
                ...$stored,
                'remarks' => $this->clean($data['remarks'] ?? null),
                'correction_reason' => $previous === null || $reason === '' ? null : $reason,
                'recorded_by' => $actor->id,
                'recorded_at' => now(),
            ]);

            $position->forceFill(['working_strength_id' => $row->id])->save();
            $this->assertWithinSanctioned($position, 'working_total');

            $this->record(
                $previous === null ? 'vacancy_position.working_strength_recorded' : 'vacancy_position.working_strength_corrected',
                $position,
                __($previous === null ? 'vacancymaster.timeline.working_recorded' : 'vacancymaster.timeline.working_corrected', [
                    'post' => $position->post_name,
                    'year' => $position->vacancy_year,
                    'from' => $previous->working_total ?? '—',
                    'to' => $total,
                ]),
                [
                    'previous' => $previous?->only(['working_total', 'working_direct', 'working_promotion', 'order_number']),
                    'working_total' => $total,
                    'working_direct' => $direct,
                    'working_promotion' => $promotion,
                    'order_number' => $row->order_number,
                    'document_sha256' => $row->sha256,
                    'correction_reason' => $row->correction_reason,
                ],
                $actor,
            );

            return $row;
        });
    }

    /**
     * Add one row of the record: an officer here on deputation (B1), an officer of
     * ours on deputation elsewhere (B2), or a retirement or promotion to a higher
     * post during the year (C). One row is one officer and one post.
     *
     * Whether the row counts is decided here, from its dates and the Vacancy Year,
     * and stated on it. Nothing waits for anyone's verification.
     *
     * @param  array<string, mixed>  $data
     */
    public function addEntry(VacancyPosition $position, array $data, ?UploadedFile $document, User $actor): VacancyPositionEntry
    {
        $this->assertDraft($position);

        if ($position->sanctionedStrength === null || $position->workingStrength === null) {
            throw new WorkflowException(__('vacancymaster.errors.figures_first'));
        }

        $kind = VacancyEntryKind::tryFrom((string) ($data['kind'] ?? ''));

        if ($kind === null || $kind === VacancyEntryKind::Existing) {
            throw new WorkflowException(__('vacancymaster.errors.kind_invalid'), 'kind');
        }

        $this->assertSectionEditable($position, $kind->value);

        // A promotion to a higher post is one total with its supporting PDF since
        // 2026-12-16, not an entry per officer; an older per-officer entry stays as it was.
        if ($kind === VacancyEntryKind::Anticipated && ($data['reason'] ?? null) === VacancyReason::HigherPostPromotion->value) {
            return $this->addHigherPostTotal($position, $data, $document, $actor);
        }

        $name = trim((string) ($data['officer_name'] ?? ''));

        if ($name === '') {
            throw new WorkflowException(__('vacancymaster.errors.officer_name_required'), 'officer_name');
        }

        // The Employee ID decides a duplicate, never the name (2026-11-04): two
        // officers may share a name.
        $this->assertEmployeeNotEntered($position, $data['employee_number'] ?? null);

        [$from, $to] = $this->engine->periodForYear($position->vacancy_year);
        $attributes = match ($kind) {
            VacancyEntryKind::DeputationIn => $this->deputationIn($data, $from, $to),
            VacancyEntryKind::Deputation => $this->deputationOut($data, $to),
            default => $this->anticipated($position, $data, $document, $from, $to),
        };

        return $this->withStored($document, $position, 'entries', function (array $stored) use ($position, $data, $actor, $kind, $name, $attributes): VacancyPositionEntry {
            $entry = VacancyPositionEntry::query()->create([
                'vacancy_position_id' => $position->id,
                'kind' => $kind->value,
                'officer_name' => mb_substr($name, 0, 255),
                'employee_number' => $this->clean($data['employee_number'] ?? null),
                'vacancy_count' => 1,
                'order_number' => $this->clean($data['order_number'] ?? null),
                'order_date' => empty($data['order_date']) ? null : Carbon::parse((string) $data['order_date'])->toDateString(),
                ...$stored,
                'remarks' => $this->clean($data['remarks'] ?? null),
                ...$attributes,
                'status' => VacancyPositionEntry::STATUS_ACTIVE,
                'recorded_by' => $actor->id,
            ]);

            $position->unsetRelation('entries');
            $this->assertWithinSanctioned($position, 'kind');

            $this->record('vacancy_position.entry_added', $position, __('vacancymaster.timeline.entry_added_named', [
                'kind' => $kind->label(),
                'name' => $entry->officer_name,
                'reason' => $entry->reason->label(),
                'eligibility' => $entry->eligibility->label(),
            ]), [
                'entry' => $entry->uuid,
                'kind' => $kind->value,
                'reason' => $entry->reason->value,
                'counted' => $entry->isCounted(),
                'document_sha256' => $entry->sha256,
            ], $actor);

            // Our officers go into the employee database (2026-11-02).
            $this->employees->recordVacancyEntry($entry);

            return $entry;
        });
    }

    /**
     * Resolve a pending entry: eligible on a stated basis, or not eligible.
     *
     * @param  array{decision: string, basis?: string|null, remarks: string, promotion_order_number?: string|null, promotion_order_date?: string|null}  $data
     */
    public function verifyEntry(VacancyPositionEntry $entry, array $data, User $actor): VacancyPositionEntry
    {
        $position = $entry->position;
        $this->assertSectionEditable($position, self::sectionOfKind($entry->kind));

        if (! $entry->isActive() || $entry->eligibility !== VacancyEntryEligibility::PendingVerification) {
            throw new WorkflowException(__('vacancymaster.errors.not_pending'));
        }

        $remarks = trim($data['remarks']);

        if ($remarks === '') {
            throw new WorkflowException(__('vacancymaster.errors.verification_remarks_required'), 'remarks');
        }

        $decision = (string) $data['decision'];
        $basis = $data['basis'] ?? null;
        $updates = [];

        if ($decision === VacancyEntryEligibility::Eligible->value) {
            if (! in_array($basis, $entry->reason->verificationBases(), true)) {
                throw new WorkflowException(__('vacancymaster.errors.basis_required'), 'basis');
            }

            if ($basis === 'promotion_order_issued') {
                $number = trim((string) ($data['promotion_order_number'] ?? $entry->promotion_order_number ?? ''));
                $date = $data['promotion_order_date'] ?? $entry->promotion_order_date?->toDateString();

                if ($number === '' || empty($date)) {
                    throw new WorkflowException(__('vacancymaster.errors.promotion_order_required'), 'promotion_order_number');
                }

                $updates = ['promotion_order_number' => $number, 'promotion_order_date' => Carbon::parse((string) $date)->toDateString()];
            }

            if ($basis === 'higher_dpc_received_validated' && $entry->higherDpcProposal !== null
                && in_array($entry->higherDpcProposal->status, [DpcProposalStatus::Draft, DpcProposalStatus::Returned, DpcProposalStatus::Cancelled], true)) {
                throw new WorkflowException(__('vacancymaster.errors.higher_dpc_not_received', [
                    'code' => $entry->higherDpcProposal->dpc_code,
                    'status' => $entry->higherDpcProposal->status->value,
                ]), 'basis');
            }
        } elseif ($decision !== VacancyEntryEligibility::NotEligible->value) {
            throw new WorkflowException(__('vacancymaster.errors.decision_required'), 'decision');
        }

        return DB::transaction(function () use ($entry, $position, $decision, $basis, $remarks, $updates, $actor): VacancyPositionEntry {
            $entry->forceFill([
                ...$updates,
                'eligibility' => $decision,
                'verification_basis' => $decision === VacancyEntryEligibility::Eligible->value ? $basis : null,
                'verification_remarks' => $remarks,
                'verified_by' => $actor->id,
                'verified_at' => now(),
            ])->save();

            $this->record('vacancy_position.entry_verified', $position, __('vacancymaster.timeline.entry_verified', [
                'reason' => $entry->reason->label(),
                'decision' => VacancyEntryEligibility::from($decision)->label(),
            ]), ['entry' => $entry->uuid, 'decision' => $decision, 'basis' => $basis, 'remarks' => $remarks], $actor);

            return $entry;
        });
    }

    /**
     * Withdraw an entry. It is kept, marked withdrawn, with who and why.
     */
    public function withdrawEntry(VacancyPositionEntry $entry, string $reason, User $actor): void
    {
        $position = $entry->position;
        $this->assertSectionEditable($position, self::sectionOfKind($entry->kind));

        if (! $entry->isActive()) {
            throw new WorkflowException(__('vacancymaster.errors.already_withdrawn'));
        }

        if (trim($reason) === '') {
            throw new WorkflowException(__('vacancymaster.errors.withdrawal_reason_required'), 'withdrawal_reason');
        }

        DB::transaction(function () use ($entry, $position, $reason, $actor): void {
            $entry->forceFill([
                'status' => VacancyPositionEntry::STATUS_WITHDRAWN,
                'withdrawal_reason' => trim($reason),
                'withdrawn_by' => $actor->id,
                'withdrawn_at' => now(),
            ])->save();

            $this->record('vacancy_position.entry_withdrawn', $position, __('vacancymaster.timeline.entry_withdrawn', [
                'reason' => $entry->reason->label(),
                'count' => $entry->vacancy_count,
            ]), ['entry' => $entry->uuid, 'withdrawal_reason' => trim($reason)], $actor);
        });
    }

    /**
     * Finalize: freeze every figure, the mapping, the rule and the breakdown.
     *
     * @throws WorkflowException listing what is still unresolved
     */
    public function finalize(VacancyPosition $position, User $actor): VacancyPosition
    {
        $this->assertDraft($position);

        // A record whose Pre-DPC is not yet approved goes to the AH with it (2026-11-19);
        // one whose Pre-DPC was approved before keeps the AO's finalize.
        $position->loadMissing('preDpcProposal');
        if ($position->preDpcProposal !== null && $position->preDpcProposal->status !== PreDpcStatus::Approved) {
            throw new WorkflowException(__('vacancymaster.combined.finalize_with_pre_dpc', ['number' => $position->preDpcProposal->pre_dpc_number]));
        }

        if ($position->isSectionRevision()) {
            throw new WorkflowException(__('vacancymaster.errors.revision_needs_approval'));
        }

        return $this->freeze($position, $actor, VacancyPositionStatus::Draft);
    }

    /**
     * Freeze every figure, the mapping, the rule and the breakdown, superseding the
     * finalized revision before it: the AO's finalize of a first draft, or the AH's
     * approval of a section revision.
     */
    private function freeze(VacancyPosition $position, User $actor, VacancyPositionStatus $from): VacancyPosition
    {
        $breakdown = $this->breakdown($position->fresh() ?? $position);

        if (! $breakdown['complete']) {
            throw new WorkflowException(__('vacancymaster.errors.cannot_finalize', [
                'issues' => implode(' ', array_map(
                    fn (array $issue): string => __('vacancymaster.issues.'.$issue['key'], $issue['params']),
                    $breakdown['issues'],
                )),
            ]));
        }

        return DB::transaction(function () use ($position, $breakdown, $actor, $from): VacancyPosition {
            $locked = VacancyPosition::query()->whereKey($position->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== $from) {
                throw new WorkflowException(__('vacancymaster.errors.not_draft'));
            }

            VacancyPosition::query()
                ->where('department_id', $locked->department_id)
                ->where('post_name', $locked->post_name)
                ->where('vacancy_year', $locked->vacancy_year)
                ->where('status', VacancyPositionStatus::Finalized->value)
                ->update(['status' => VacancyPositionStatus::Superseded->value, 'updated_at' => now()]);

            $locked->forceFill([
                'status' => VacancyPositionStatus::Finalized->value,
                'department_post_id' => $breakdown['department_post_id'],
                'sanctioned_strength' => $breakdown['sanctioned'],
                'recruitment_rule_id' => $breakdown['recruitment_rule_id'],
                'promotion_percentage' => $breakdown['promotion_percentage'],
                'rounding_rule' => $breakdown['rounding'],
                'opening_vacancy' => $breakdown['opening_vacancy'],
                'promotion_vacancy' => $breakdown['final_quota']['promotion_vacancy'],
                'direct_vacancy' => $breakdown['final_quota']['direct_vacancy'],
                'breakdown' => $breakdown,
                'finalized_by' => $actor->id,
                'finalized_at' => now(),
            ])->save();

            $this->record('vacancy_position.finalized', $locked, __('vacancymaster.timeline.finalized', [
                'post' => $locked->post_name,
                'year' => $locked->vacancy_year,
                'revision' => $locked->revision,
                'promotion' => $locked->promotion_vacancy,
                'direct' => $locked->direct_vacancy,
            ]), ['breakdown' => $breakdown], $actor);

            return $locked;
        });
    }

    /**
     * Correct a finalized position: a new draft revision carrying the working
     * strength and active entries forward. The finalized revision is not touched
     * until the new one is itself finalized, when it becomes superseded.
     */
    public function revise(VacancyPosition $position, string $reason, User $actor): VacancyPosition
    {
        if (trim($reason) === '') {
            throw new WorkflowException(__('vacancymaster.errors.revision_reason_required'), 'revision_reason');
        }

        $current = $this->current($position->department_id, $position->post_name, $position->vacancy_year);

        if ($current === null || $current->id !== $position->id || $position->status !== VacancyPositionStatus::Finalized) {
            throw new WorkflowException(__('vacancymaster.errors.revise_only_latest_finalized'));
        }

        return DB::transaction(function () use ($position, $reason, $actor): VacancyPosition {
            $position->loadMissing('sanctionedStrength', 'workingStrength', 'entries');

            $draft = VacancyPosition::query()->create([
                'department_id' => $position->department_id,
                'post_name' => $position->post_name,
                'department_post_id' => $position->department_post_id,
                'pre_dpc_proposal_id' => $position->pre_dpc_proposal_id,
                'vacancy_year' => $position->vacancy_year,
                'revision' => $position->revision + 1,
                'status' => VacancyPositionStatus::Draft->value,
                'supersedes_id' => $position->id,
                'revision_reason' => trim($reason),
                'period_from' => $position->period_from->toDateString(),
                'period_to' => $position->period_to->toDateString(),
                'created_by' => $actor->id,
            ]);

            if ($position->sanctionedStrength !== null) {
                $copy = $position->sanctionedStrength->replicate(['uuid']);
                $copy->vacancy_position_id = $draft->id;
                $copy->correction_reason = __('vacancymaster.carried_from_revision', ['revision' => $position->revision]);
                $copy->save();
                $draft->forceFill(['sanctioned_strength_id' => $copy->id])->save();
            }

            if ($position->workingStrength !== null) {
                $copy = $position->workingStrength->replicate(['uuid']);
                $copy->vacancy_position_id = $draft->id;
                $copy->correction_reason = __('vacancymaster.carried_from_revision', ['revision' => $position->revision]);
                $copy->save();
                $draft->forceFill(['working_strength_id' => $copy->id])->save();
            }

            foreach ($position->entries->filter(fn (VacancyPositionEntry $entry): bool => $entry->isActive()) as $entry) {
                $copy = $entry->replicate(['uuid']);
                $copy->vacancy_position_id = $draft->id;
                $copy->save();
            }

            $this->record('vacancy_position.revision_opened', $draft, __('vacancymaster.timeline.revision_opened', [
                'revision' => $draft->revision,
                'previous' => $position->revision,
            ]), ['supersedes' => $position->uuid, 'reason' => trim($reason)], $actor);

            return $draft;
        });
    }

    // ------------------------------------------------- section-wise revision

    public const SECTION_STRENGTH = 'strength';

    /** The four sections the AH unlocks one by one (2026-11-13). */
    public const SECTIONS = [self::SECTION_STRENGTH, 'deputation_in', 'deputation', 'anticipated'];

    /** The section an entry of this kind belongs to. */
    public static function sectionOfKind(VacancyEntryKind $kind): string
    {
        return $kind === VacancyEntryKind::Existing ? self::SECTION_STRENGTH : $kind->value;
    }

    /**
     * The AH's Edit on a section (2026-11-13). On a finalized record it opens a
     * revision with only this section unlocked; on a revision already open it
     * unlocks one more. The AO can then edit the unlocked sections only.
     */
    public function unlockSection(VacancyPosition $current, string $section, string $reason, User $actor): VacancyPosition
    {
        if (! in_array($section, self::SECTIONS, true)) {
            throw new WorkflowException(__('vacancymaster.errors.section_invalid'));
        }

        if (trim($reason) === '') {
            throw new WorkflowException(__('vacancymaster.errors.revision_reason_required'), 'revision_reason');
        }

        // Only while the DPC on this record is in the AO's hands (confirmed workflow,
        // 2026-12-16): one with the AH, CGPSC or the committee is taken back first.
        $away = $this->dpcAwayFromAo($current);

        if ($away !== null) {
            throw new WorkflowException(__('vacancymaster.errors.dpc_not_with_ao', ['dpc' => $away->dpc_code ?? $away->id]));
        }

        if ($current->status === VacancyPositionStatus::Finalized) {
            $draft = $this->revise($current, $reason, $actor);
            $draft->forceFill(['unlocked_sections' => [$section]])->save();
        } elseif ($current->isDraft() && $current->isSectionRevision()) {
            $draft = $current;
            $draft->forceFill([
                'unlocked_sections' => array_values(array_unique([...(array) $draft->unlocked_sections, $section])),
                'revision_reason' => trim((string) $draft->revision_reason.' | '.trim($reason), ' |'),
            ])->save();
        } elseif ($current->isPendingApproval()) {
            throw new WorkflowException(__('vacancymaster.errors.pending_approval'));
        } else {
            throw new WorkflowException(__('vacancymaster.errors.unlock_only_finalized'));
        }

        $this->record('vacancy_position.section_unlocked', $draft, __('vacancymaster.timeline.section_unlocked', [
            'section' => __('vacancymaster.sections.'.$section),
            'revision' => $draft->revision,
        ]), ['section' => $section, 'reason' => trim($reason)], $actor);

        return $draft;
    }

    /** The AO's Submit for approval on a section revision. */
    public function submitRevision(VacancyPosition $position, User $actor): VacancyPosition
    {
        $this->assertDraft($position);

        if (! $position->isSectionRevision()) {
            throw new WorkflowException(__('vacancymaster.errors.not_section_revision'));
        }

        $breakdown = $this->breakdown($position->fresh() ?? $position);

        if (! $breakdown['complete']) {
            throw new WorkflowException(__('vacancymaster.errors.cannot_finalize', [
                'issues' => implode(' ', array_map(
                    fn (array $issue): string => __('vacancymaster.issues.'.$issue['key'], $issue['params']),
                    $breakdown['issues'],
                )),
            ]));
        }

        $position->forceFill([
            'status' => VacancyPositionStatus::PendingApproval->value,
            'submitted_by' => $actor->id,
            'submitted_at' => now(),
        ])->save();

        $this->record('vacancy_position.revision_submitted', $position, __('vacancymaster.timeline.revision_submitted', [
            'revision' => $position->revision,
        ]), [], $actor);

        return $position;
    }

    /**
     * The AH's approval: the revision is finalized and the DPC raised on this
     * record (one per Pre-DPC) runs on it — until the CGPSC result, after which a
     * Review DPC is the way to change a result.
     *
     * @return array{position: VacancyPosition, updated: list<string>, kept: list<string>}
     */
    public function approveRevision(VacancyPosition $position, User $actor): array
    {
        if (! $position->isPendingApproval()) {
            throw new WorkflowException(__('vacancymaster.errors.not_pending_approval'));
        }

        // Sent with its Pre-DPC: decided there, by one Approve (2026-11-19).
        if ($position->isPendingWithPreDpc()) {
            throw new WorkflowException(__('vacancymaster.combined.decided_on_pre_dpc'));
        }

        $previous = $position->supersedes_id;
        $finalized = $this->freeze($position, $actor, VacancyPositionStatus::PendingApproval);
        $updated = [];
        $kept = [];

        if ($previous !== null) {
            $proposals = DpcProposal::query()->where('vacancy_position_id', $previous)->get();

            foreach ($proposals as $proposal) {
                if ($this->resultIsOut($proposal)) {
                    $kept[] = (string) ($proposal->dpc_code ?? $proposal->id);

                    continue;
                }

                app(DpcProposalService::class)->adoptVacancyRevision($proposal, $finalized->id, $actor);
                $updated[] = (string) ($proposal->dpc_code ?? $proposal->id);
            }
        }

        $this->record('vacancy_position.revision_approved', $finalized, __('vacancymaster.timeline.revision_approved', [
            'revision' => $finalized->revision,
        ]), ['dpc_updated' => $updated, 'dpc_kept' => $kept], $actor);

        return ['position' => $finalized, 'updated' => $updated, 'kept' => $kept];
    }

    /** The AH's return: back to the AO, with what is wrong. */
    public function returnRevision(VacancyPosition $position, string $remarks, User $actor): VacancyPosition
    {
        if (! $position->isPendingApproval()) {
            throw new WorkflowException(__('vacancymaster.errors.not_pending_approval'));
        }

        if ($position->isPendingWithPreDpc()) {
            throw new WorkflowException(__('vacancymaster.combined.decided_on_pre_dpc'));
        }

        if (trim($remarks) === '') {
            throw new WorkflowException(__('vacancymaster.errors.return_remarks_required'), 'return_remarks');
        }

        $position->forceFill([
            'status' => VacancyPositionStatus::Draft->value,
            'return_remarks' => trim($remarks),
            'returned_at' => now(),
        ])->save();

        $this->record('vacancy_position.revision_returned', $position, __('vacancymaster.timeline.revision_returned', [
            'revision' => $position->revision,
        ]), ['remarks' => trim($remarks)], $actor);

        return $position;
    }

    /**
     * A DPC of this record's department, post and year that is out of the AO's hands
     * — submitted to the AH, or with CGPSC or the committee — and that a change to the
     * record would still reach; null when there is none.
     */
    public function dpcAwayFromAo(VacancyPosition $position): ?DpcProposal
    {
        $posts = $this->chain($position->department_id, $position->post_name)->pluck('id');

        return DpcProposal::query()
            ->where('department_id', $position->department_id)
            ->where('dpc_year', $position->vacancy_year)
            ->whereIn('promotion_to_post_id', $posts)
            ->whereNotIn('status', [DpcProposalStatus::Draft->value, DpcProposalStatus::Returned->value, DpcProposalStatus::Cancelled->value])
            ->orderBy('id')
            ->get()
            ->first(fn (DpcProposal $dpc): bool => ! $this->resultIsOut($dpc));
    }

    /** Cancelled, completed, or past the CGPSC result: a vacancy change no longer reaches it. */
    public function resultIsOut(DpcProposal $proposal): bool
    {
        if ($proposal->status === DpcProposalStatus::Cancelled || $proposal->proceeding_completed_at !== null) {
            return true;
        }

        $proceeding = DpcProceeding::query()->where('dpc_proposal_id', $proposal->id)->latest('id')->first();

        return $proceeding !== null && ($proceeding->closed_at !== null || $proceeding->cancelled_at !== null);
    }

    private function assertSectionEditable(VacancyPosition $position, string $section): void
    {
        $this->assertDraft($position);

        if (! $position->sectionUnlocked($section)) {
            throw new WorkflowException(__('vacancymaster.errors.section_locked', ['section' => __('vacancymaster.sections.'.$section)]));
        }
    }

    // ----------------------------------------------------------------- helpers

    /**
     * @return Collection<int, DepartmentPost>
     */
    private function chain(int $departmentId, string $postName): Collection
    {
        return DepartmentPost::query()
            ->where('department_id', $departmentId)
            ->where('name', $postName)
            ->get();
    }

    /**
     * The retirement age of the post's mapping in force on 1 January of the Vacancy
     * Year, or null when that mapping gives none.
     */
    public function retirementAgeFor(VacancyPosition $position): ?int
    {
        $age = $this->mappingFor($position)?->retirement_age;

        return $age === null ? null : (int) $age;
    }

    private function mappingFor(VacancyPosition $position): ?DepartmentPost
    {
        return $this->mappingInForce($this->chain($position->department_id, $position->post_name), $position->vacancy_year);
    }

    private function ruleFor(VacancyPosition $position, Carbon $on): ?RecruitmentRule
    {
        $ids = $this->chain($position->department_id, $position->post_name)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        return $ids === [] ? null : $this->engine->recruitmentRuleFor($ids, $on);
    }

    /**
     * B1: an officer of another department working here on deputation. In the
     * working strength; the post falls vacant when the deputation ends inside the
     * Vacancy Year. A deputation already over before 1 January is refused — that
     * officer is not working here, and the post is in the clear vacancy. The end date
     * is optional (2026-11-02): without one the deputation continues and is not
     * counted.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function deputationIn(array $data, Carbon $from, Carbon $to): array
    {
        if (empty($data['deputation_from'])) {
            throw new WorkflowException(__('vacancymaster.errors.deputation_came_required'), 'deputation_from');
        }

        $came = Carbon::parse((string) $data['deputation_from'])->startOfDay();
        // A post only for deputation (2026-11-02) goes to the next deputationist: never counted.
        $deputationOnly = (string) ($data['deputation_only_post'] ?? '') === '1';

        if (empty($data['deputation_to'])) {
            return [
                'reason' => VacancyReason::Deputation->value,
                // The column is required; the date the officer came stands in.
                'effective_date' => $came->toDateString(),
                'deputation_from' => $came->toDateString(),
                'deputation_to' => null,
                'deputation_only_post' => $deputationOnly,
                'eligibility' => VacancyEntryEligibility::NotEligible->value,
                'eligibility_note' => __($deputationOnly ? 'vacancymaster.notes.deputation_only_post' : 'vacancymaster.notes.deputation_in_no_end'),
            ];
        }

        $ends = Carbon::parse((string) $data['deputation_to'])->startOfDay();

        if ($ends->lt($came)) {
            throw new WorkflowException(__('vacancymaster.errors.deputation_ends_before_came'), 'deputation_to');
        }

        if ($ends->lt($from)) {
            throw new WorkflowException(__('vacancymaster.errors.deputation_already_ended', ['date' => $from->format('d-m-Y')]), 'deputation_to');
        }

        $counted = ! $deputationOnly && $ends->lte($to);

        return [
            'reason' => VacancyReason::Deputation->value,
            'effective_date' => $ends->toDateString(),
            'deputation_from' => $came->toDateString(),
            'deputation_to' => $ends->toDateString(),
            'deputation_only_post' => $deputationOnly,
            'eligibility' => ($counted ? VacancyEntryEligibility::Eligible : VacancyEntryEligibility::NotEligible)->value,
            'eligibility_note' => $deputationOnly
                ? __('vacancymaster.notes.deputation_only_post')
                : __($counted ? 'vacancymaster.notes.deputation_in_ends' : 'vacancymaster.notes.deputation_in_continues', [
                    'date' => $ends->format('d-m-Y'),
                    'year' => $from->year,
                ]),
        ];
    }

    /**
     * B2 (rule 2.3): an officer of ours on deputation at another department. In the
     * working strength; the post is a vacancy when the deputation is more than one
     * year by 31 December and the department declares no promotion has been made
     * against it. The declaration is asked only then (2026-11-05): within a year
     * the row is not counted whatever it says, so none is asked or kept.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function deputationOut(array $data, Carbon $to): array
    {
        if (empty($data['deputation_from'])) {
            throw new WorkflowException(__('vacancymaster.errors.deputation_went_required'), 'deputation_from');
        }

        $went = Carbon::parse((string) $data['deputation_from'])->startOfDay();
        $yearEnd = $to->copy()->startOfDay();

        if ($went->gt($yearEnd)) {
            throw new WorkflowException(__('vacancymaster.errors.deputation_went_after_year', ['date' => $yearEnd->format('d-m-Y')]), 'deputation_from');
        }

        $overAYear = self::overAYear($went, $yearEnd);

        if ($overAYear && (! isset($data['promotion_made']) || ! in_array((string) $data['promotion_made'], ['0', '1'], true))) {
            throw new WorkflowException(__('vacancymaster.errors.promotion_made_required'), 'promotion_made');
        }

        $promotionMade = $overAYear ? (string) $data['promotion_made'] === '1' : null;
        $counted = $overAYear && $promotionMade === false;

        return [
            'reason' => VacancyReason::Deputation->value,
            'effective_date' => $went->toDateString(),
            'deputation_from' => $went->toDateString(),
            'promotion_made' => $promotionMade,
            'eligibility' => ($counted ? VacancyEntryEligibility::Eligible : VacancyEntryEligibility::NotEligible)->value,
            'eligibility_note' => __(match (true) {
                ! $overAYear => 'vacancymaster.notes.deputation_out_within_a_year',
                $promotionMade === true => 'vacancymaster.notes.deputation_out_promotion_made',
                default => 'vacancymaster.notes.deputation_out_over_a_year',
            }, ['date' => $yearEnd->format('d-m-Y')]),
        ];
    }

    /**
     * The date an officer retires at the post's retirement age: the last calendar day
     * of the officer's birth month in the retirement year — the birth year plus the
     * retirement age — and, for a birthday on the 1st, the last day of the month
     * before (MoM of 12 November 2026, rule 3). February ends on the 28th or, in a
     * leap year, the 29th.
     */
    public static function retirementDate(Carbon $dateOfBirth, int $age): Carbon
    {
        $monthEnd = Carbon::create($dateOfBirth->year + $age, $dateOfBirth->month, 1)->endOfMonth()->startOfDay();

        return $dateOfBirth->day === 1 ? $monthEnd->subMonthNoOverflow()->endOfMonth()->startOfDay() : $monthEnd;
    }

    /**
     * The day a retirement leaves the post vacant: the day after the officer retires
     * (CGPSC correction list, item 5, 2026-12-06). Retiring on 31-12-2026, the post
     * is vacant on 01-01-2027, so it is a vacancy of the 2027 Vacancy Year, not 2026.
     * The Vacancy Year a retirement belongs to is decided by this date, never by the
     * retirement date itself.
     */
    public static function vacantFrom(Carbon $retires): Carbon
    {
        return $retires->copy()->startOfDay()->addDay();
    }

    /**
     * Whether a retirement is C of the Vacancy Year from $from to $to: retiring on
     * or after 1 January — so the officer is in the working strength of that day
     * (2026-11-04) — and vacant, the day after, no later than 31 December (item 5,
     * 2026-12-06). Retiring on 31 December of the year before, the officer is not
     * in the working strength, so the vacancy is already in A (sanctioned −
     * working); a C row too would count it twice (safety audit of 2026-12-06).
     */
    public static function retirementInYear(Carbon $retires, Carbon $from, Carbon $to): bool
    {
        $retires = $retires->copy()->startOfDay();

        return $retires->gte($from->copy()->startOfDay()) && self::vacantFrom($retires)->lte($to);
    }

    /**
     * Whether a deputation that began on this date is more than one year long by
     * the end of the Vacancy Year (rule 2.3): exactly one year is not.
     */
    public static function overAYear(Carbon $went, Carbon $yearEnd): bool
    {
        return $went->copy()->startOfDay()->addYear()->lt($yearEnd->copy()->startOfDay());
    }

    /**
     * C: a retirement, or a promotion to a higher post, inside the Vacancy Year. A
     * promotion carries the higher post, its DPC, the undertaking of rule 1.2 and the
     * order with its PDF. A retirement's date is always calculated — from the
     * officer's date of birth and the retirement age of the post's mapping in force on
     * 1 January of the Vacancy Year — and a date posted is ignored (2026-11-12). Without
     * a date of birth or a retirement age it is refused with the reason, never guessed.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function anticipated(VacancyPosition $position, array $data, ?UploadedFile $document, Carbon $from, Carbon $to): array
    {
        $reason = VacancyReason::tryFrom((string) ($data['reason'] ?? ''));

        if (! in_array($reason, [VacancyReason::Retirement, VacancyReason::HigherPostPromotion], true)) {
            throw new WorkflowException(__('vacancymaster.errors.reason_invalid'), 'reason');
        }

        $dateOfBirth = null;

        if ($reason === VacancyReason::Retirement) {
            $retirementAge = $this->retirementAgeFor($position);

            if ($retirementAge === null) {
                throw new WorkflowException(__('vacancymaster.errors.retirement_age_missing', [
                    'post' => $position->post_name,
                    'year' => $position->vacancy_year,
                ]), 'reason');
            }

            if (empty($data['date_of_birth'])) {
                throw new WorkflowException(__('vacancymaster.errors.date_of_birth_required'), 'date_of_birth');
            }

            $dateOfBirth = Carbon::parse((string) $data['date_of_birth'])->startOfDay();
            $effective = self::retirementDate($dateOfBirth, $retirementAge);
            $vacant = self::vacantFrom($effective);

            if ($effective->lt($from->copy()->startOfDay())) {
                throw new WorkflowException(__('vacancymaster.errors.retired_before_year', [
                    'date' => $effective->format('d-m-Y'),
                    'year' => $from->year,
                ]), 'date_of_birth');
            }

            if (! self::retirementInYear($effective, $from, $to)) {
                throw new WorkflowException(__('vacancymaster.errors.retires_outside_year', [
                    'date' => $effective->format('d-m-Y'),
                    'vacant' => $vacant->format('d-m-Y'),
                    'age' => $retirementAge,
                    'year' => $from->year,
                ]), 'date_of_birth');
            }
        } elseif (empty($data['effective_date'])) {
            throw new WorkflowException(__('vacancymaster.errors.date_required'), 'effective_date');
        } else {
            $effective = Carbon::parse((string) $data['effective_date'])->startOfDay();
        }

        // The Vacancy Year boundaries, both inclusive. A retirement: see
        // retirementInYear() (item 5 and the safety audit, 2026-12-06).
        if (! ($reason === VacancyReason::Retirement ? self::retirementInYear($effective, $from, $to) : $effective->betweenIncluded($from->copy()->startOfDay(), $to))) {
            throw new WorkflowException(__('vacancymaster.errors.anticipated_outside_year', [
                'from' => $from->format('d-m-Y'),
                'to' => $to->format('d-m-Y'),
            ]), 'effective_date');
        }

        $higher = $this->higherPostReference($position, $reason, $data);

        if ($reason === VacancyReason::HigherPostPromotion) {
            if (trim((string) ($data['order_number'] ?? '')) === '') {
                throw new WorkflowException(__('vacancymaster.errors.order_number_required'), 'order_number');
            }

            if (empty($data['order_date'])) {
                throw new WorkflowException(__('vacancymaster.errors.order_date_required'), 'order_date');
            }

            if ($document === null && ($higher['higher_dpc_proposal_id'] ?? null) === null) {
                throw new WorkflowException(__('vacancymaster.errors.document_required'), 'document');
            }
        }

        return [
            'reason' => $reason->value,
            'effective_date' => $effective->toDateString(),
            'date_of_birth' => $dateOfBirth?->toDateString(),
            ...$higher,
            'eligibility' => VacancyEntryEligibility::Eligible->value,
            'eligibility_note' => __($reason === VacancyReason::Retirement ? 'vacancymaster.notes.retirement' : 'vacancymaster.notes.higher_post_counted'),
        ];
    }

    /**
     * C — promotion to a higher post, as one total (business decision, 2026-12-16):
     * "Total Number of Officers Promoted to Higher Post" with a supporting PDF, in
     * place of an entry per officer. It counts in C exactly as that many officer-wise
     * entries did (`vacancy_count`). One total per revision: a second is refused, so
     * the same promotions are never counted twice — withdraw it to correct it.
     *
     * @param  array<string, mixed>  $data
     */
    private function addHigherPostTotal(VacancyPosition $position, array $data, ?UploadedFile $document, User $actor): VacancyPositionEntry
    {
        $count = filter_var($data['higher_post_count'] ?? null, FILTER_VALIDATE_INT);

        if ($count === false || $count < 1) {
            throw new WorkflowException(__('vacancymaster.errors.higher_post_count_required'), 'higher_post_count');
        }

        if ($document === null) {
            throw new WorkflowException(__('vacancymaster.errors.document_required'), 'document');
        }

        $exists = $position->entries()
            ->where('kind', VacancyEntryKind::Anticipated->value)
            ->where('reason', VacancyReason::HigherPostPromotion->value)
            ->whereNull('employee_number')
            ->where('status', VacancyPositionEntry::STATUS_ACTIVE)
            ->exists();

        if ($exists) {
            throw new WorkflowException(__('vacancymaster.errors.higher_post_total_exists'), 'higher_post_count');
        }

        // No date per officer: the total stands for the Vacancy Year, dated its first day.
        [$from] = $this->engine->periodForYear($position->vacancy_year);

        return $this->withStored($document, $position, 'entries', function (array $stored) use ($position, $data, $actor, $count, $from): VacancyPositionEntry {
            $entry = VacancyPositionEntry::query()->create([
                'vacancy_position_id' => $position->id,
                'kind' => VacancyEntryKind::Anticipated->value,
                'reason' => VacancyReason::HigherPostPromotion->value,
                'officer_name' => null,
                'employee_number' => null,
                'vacancy_count' => (int) $count,
                'effective_date' => $from->toDateString(),
                ...$stored,
                'remarks' => $this->clean($data['remarks'] ?? null),
                'eligibility' => VacancyEntryEligibility::Eligible->value,
                'eligibility_note' => __('vacancymaster.notes.higher_post_total'),
                'status' => VacancyPositionEntry::STATUS_ACTIVE,
                'recorded_by' => $actor->id,
            ]);

            $position->unsetRelation('entries');
            $this->assertWithinSanctioned($position, 'higher_post_count');

            $this->record('vacancy_position.entry_added', $position, __('vacancymaster.timeline.entry_added', [
                'count' => $entry->vacancy_count,
                'kind' => VacancyEntryKind::Anticipated->label(),
                'reason' => $entry->reason->label(),
                'eligibility' => $entry->eligibility->label(),
            ]), [
                'entry' => $entry->uuid,
                'kind' => VacancyEntryKind::Anticipated->value,
                'reason' => $entry->reason->value,
                'count' => $entry->vacancy_count,
                'counted' => $entry->isCounted(),
                'document_sha256' => $entry->sha256,
            ], $actor);

            return $entry;
        });
    }

    /**
     * The higher post and DPC cited by a higher-post promotion entry.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function higherPostReference(VacancyPosition $position, VacancyReason $reason, array $data): array
    {
        if ($reason !== VacancyReason::HigherPostPromotion) {
            return [];
        }

        $higher = DepartmentPost::query()->find((int) ($data['higher_post_id'] ?? 0));

        $own = $this->mappingFor($position);

        if ($higher === null || $higher->department_id !== $position->department_id || $higher->name === $position->post_name
            || ($own !== null && ! $this->higherPostsThan($own)->contains('id', $higher->id))) {
            throw new WorkflowException(__('vacancymaster.errors.higher_post_invalid'), 'higher_post_id');
        }

        $reference = trim((string) ($data['higher_dpc_reference'] ?? ''));

        if ($reference === '') {
            throw new WorkflowException(__('vacancymaster.errors.higher_dpc_reference_required'), 'higher_dpc_reference');
        }

        // Rule 1.2: counted only with the department's undertaking.
        if (! filter_var($data['higher_post_undertaking'] ?? false, FILTER_VALIDATE_BOOL)) {
            throw new WorkflowException(__('vacancymaster.errors.higher_undertaking_required'), 'higher_post_undertaking');
        }

        // Linked when the reference is a DPC of this department on this portal, so its
        // status can be read — and then no supporting document is needed (2026-11-02).
        $proposal = self::portalDpc($position->department_id, $reference);

        return [
            'higher_post_id' => $higher->id,
            'higher_dpc_reference' => mb_substr($reference, 0, 60),
            'higher_dpc_proposal_id' => $proposal?->id,
            'promotion_order_number' => $this->clean($data['order_number'] ?? null),
            'promotion_order_date' => empty($data['order_date']) ? null : Carbon::parse((string) $data['order_date'])->toDateString(),
            'higher_post_undertaking_at' => now(),
        ];
    }

    /**
     * The department's DPC on this portal a higher-post row cites by its number.
     */
    public static function portalDpc(int $departmentId, string $reference): ?DpcProposal
    {
        $reference = trim($reference);

        return $reference === '' ? null : DpcProposal::query()->where('department_id', $departmentId)->where('dpc_code', $reference)->first();
    }

    /**
     * The department's posts on a higher pay scale than this one (UAT, 2026-11-02),
     * by entry pay. A post whose scale carries no entry pay cannot be compared, so
     * then every other post is offered rather than none; and another post with no
     * entry pay is offered too.
     *
     * @return Collection<int, DepartmentPost>
     */
    public function higherPostsThan(DepartmentPost $post): Collection
    {
        $own = $post->payScale?->minimum_pay;

        return DepartmentPost::query()
            ->with('payScale')
            ->where('department_id', $post->department_id)
            ->where('name', '!=', $post->name)
            ->whereNotNull('active_flag')
            ->orderBy('name')
            ->get()
            // A post whose own entry pay is not recorded cannot be compared either, so
            // it is offered rather than silently dropped (2026-11-17: the list came
            // up empty for a department whose posts had no pay scale).
            ->filter(fn (DepartmentPost $higher): bool => $own === null || $higher->payScale?->minimum_pay === null || $higher->payScale->minimum_pay > $own)
            ->values();
    }

    /**
     * One officer is one vacancy (2026-11-02): an Employee ID already on a live row
     * of the record — in B1, B2 or C — is refused, whatever the section, so the same
     * officer can never be counted twice. Compared without case or spaces.
     */
    private function assertEmployeeNotEntered(VacancyPosition $position, mixed $employeeNumber): void
    {
        $normalise = fn (?string $number): string => mb_strtoupper((string) preg_replace('/\s+/u', '', (string) $number));
        $number = $normalise(is_string($employeeNumber) ? $employeeNumber : null);

        if ($number === '') {
            return;
        }

        $existing = VacancyPositionEntry::query()
            ->where('vacancy_position_id', $position->id)
            ->where('status', VacancyPositionEntry::STATUS_ACTIVE)
            ->whereNotNull('employee_number')
            ->get()
            ->first(fn (VacancyPositionEntry $entry): bool => $normalise($entry->employee_number) === $number);

        if ($existing !== null) {
            throw new WorkflowException(__('vacancymaster.errors.duplicate_employee', [
                'number' => $existing->employee_number,
                'name' => $existing->officer_name,
                'section' => $existing->kind->label(),
            ]), 'employee_number');
        }
    }

    /**
     * Neither the working strength nor the total vacancy may exceed the sanctioned
     * strength, and the B1, B2 and C rows, who are among the working officers, may
     * not be more than the working strength (2026-11-04). Called inside the write's transaction, after the write, so the
     * figures are the ones that would be kept; throwing rolls the write back.
     */
    private function assertWithinSanctioned(VacancyPosition $position, string $field): void
    {
        $fresh = VacancyPosition::query()->findOrFail($position->id);
        $breakdown = $this->breakdown($fresh);
        $sanctioned = $breakdown['sanctioned'];

        if ($sanctioned === null) {
            return;
        }

        $working = $breakdown['working']['total'] ?? null;

        if ($working !== null && $working > $sanctioned) {
            throw new WorkflowException(__('vacancymaster.errors.working_over_sanctioned', ['working' => $working, 'sanctioned' => $sanctioned]), $field);
        }

        $named = (int) ($breakdown['working']['deputation_in'] ?? 0) + (int) ($breakdown['working']['deputation_out'] ?? 0) + (int) ($breakdown['working']['anticipated'] ?? 0);

        if ($working !== null && $named > $working) {
            throw new WorkflowException(__('vacancymaster.errors.named_over_working', ['named' => $named, 'working' => $working]), $field);
        }

        if ($breakdown['total_vacancy'] !== null && $breakdown['total_vacancy'] > $sanctioned) {
            throw new WorkflowException(__('vacancymaster.errors.total_over_sanctioned', ['total' => $breakdown['total_vacancy'], 'sanctioned' => $sanctioned]), $field);
        }
    }

    /**
     * Store an optional PDF, then run the write in a transaction with it; a refused
     * write removes the file it stored.
     *
     * @template T
     *
     * @param  callable(array<string, mixed>): T  $write
     * @return T
     */
    private function withStored(?UploadedFile $document, VacancyPosition $position, string $folder, callable $write): mixed
    {
        $stored = $document === null ? [] : $this->store($document, $position, $folder);

        try {
            return DB::transaction(fn () => $write($stored));
        } catch (\Throwable $e) {
            if ($stored !== []) {
                Storage::disk($stored['disk'])->delete($stored['path']);
            }

            throw $e;
        }
    }

    /**
     * @return array{disk: string, path: string, original_name: string, size_bytes: int, sha256: string}
     */
    private function store(UploadedFile $file, VacancyPosition $position, string $folder): array
    {
        $disk = (string) config('dpc.documents.disk', 'local');
        $contents = (string) file_get_contents($file->getRealPath());

        $path = Storage::disk($disk)->putFile(sprintf('private/vacancy-master/%d/%s', $position->id, $folder), $file);

        if ($path === false) {
            throw new WorkflowException(__('vacancymaster.errors.store_failed'));
        }

        return [
            'disk' => $disk,
            'path' => $path,
            'original_name' => mb_substr((string) $file->getClientOriginalName(), 0, 255),
            'size_bytes' => $file->getSize() ?: 0,
            'sha256' => hash('sha256', $contents),
        ];
    }

    // ------------------------------------------------ with the Pre-DPC (2026-11-19)

    /**
     * The Vacancy Management record of a Pre-DPC's post and DPC year — the one it
     * goes to the AH with.
     */
    public function recordForPreDpc(PreDpcProposal $preDpc): ?VacancyPosition
    {
        $post = $preDpc->promotionToPost?->name;

        return $post === null || $preDpc->dpc_year === null ? null : $this->current($preDpc->department_id, $post, (int) $preDpc->dpc_year);
    }

    /**
     * What stops the Pre-DPC going to the AH with its Vacancy Management record: none
     * prepared, one incomplete, or one already with the AH. A record already finalized
     * (an amended Pre-DPC) goes with nothing — it was approved before.
     *
     * @return list<string>
     */
    public function submissionBlockers(PreDpcProposal $preDpc): array
    {
        $position = $this->recordForPreDpc($preDpc);

        if ($position === null) {
            return [(string) __('vacancymaster.combined.not_prepared', ['year' => $preDpc->dpc_year ?? '—'])];
        }

        if ($position->status === VacancyPositionStatus::Finalized) {
            return [];
        }

        if ($position->isPendingApproval()) {
            return [(string) __('vacancymaster.combined.already_pending')];
        }

        if ($position->isSectionRevision()) {
            return [(string) __('vacancymaster.combined.revision_open')];
        }

        return array_map(
            fn (array $issue): string => (string) __('vacancymaster.issues.'.$issue['key'], $issue['params']),
            $this->issuesBeforeApproval($position),
        );
    }

    /**
     * The figures the AO signs with the Pre-DPC, and their hash: sanctioned, working,
     * A / B1 / B2 / C, the vacancies available and the promotion quota, and the rows
     * behind them. The same for the same data, whatever the Pre-DPC's status.
     *
     * @return array{figures: array<string, mixed>, sha256: string}
     */
    public function submissionFigures(VacancyPosition $position): array
    {
        $b = $this->breakdown($position->fresh() ?? $position);
        $figures = [
            'vacancy_position_id' => $position->id,
            'post' => $position->post_name,
            'vacancy_year' => $position->vacancy_year,
            'sanctioned' => $b['sanctioned'],
            'working' => $b['working']['total'] ?? null,
            'a_clear' => $b['clear_vacancy'],
            'b1_deputation_in' => $b['deputation_in_vacancy'],
            'b2_deputation_out' => $b['deputation_out_vacancy'],
            'c_anticipated' => $b['anticipated_vacancy'],
            'available' => $b['total_vacancy'],
            'promotion_percentage' => $b['promotion_percentage'],
            'promotion_quota' => $b['final_quota']['promotion_vacancy'] ?? null,
            'direct_quota' => $b['final_quota']['direct_vacancy'] ?? null,
            'sanctioned_order' => $b['sanctioned_order'],
            'working_document' => $b['working']['document_sha256'] ?? null,
            'entries' => array_map(fn (array $entry): array => [
                'uuid' => $entry['uuid'], 'kind' => $entry['kind'], 'count' => $entry['count'], 'counted' => $entry['counted'],
                'eligibility' => $entry['eligibility'], 'document_sha256' => $entry['document_sha256'],
            ], $b['entries']),
        ];

        return ['figures' => $figures, 'sha256' => hash('sha256', (string) json_encode($figures))];
    }

    /**
     * The figures as the signed document prints them.
     *
     * @param  array<string, mixed>  $figures
     */
    public function renderSubmissionFigures(array $figures): string
    {
        return implode("\n", [
            'VACANCY MANAGEMENT — '.$figures['post'].', Vacancy Year '.$figures['vacancy_year'],
            'Sanctioned Posts: '.($figures['sanctioned'] ?? '—'),
            'Working Strength: '.($figures['working'] ?? '—'),
            'Category A (clear vacancy): '.($figures['a_clear'] ?? '—'),
            'Category B1 (deputation ending): '.($figures['b1_deputation_in'] ?? '—'),
            'Category B2 (deputation out): '.($figures['b2_deputation_out'] ?? '—'),
            'Category C (anticipated): '.($figures['c_anticipated'] ?? '—'),
            'Available Vacancies: '.($figures['available'] ?? '—'),
            'Promotion Quota: '.($figures['promotion_quota'] ?? '—').' ('.($figures['promotion_percentage'] ?? '—').'%), Direct: '.($figures['direct_quota'] ?? '—'),
        ]);
    }

    /**
     * The AO's submission of the Pre-DPC carries its record to the AH (2026-11-19):
     * pending approval, with the figures signed and their hash. Called inside the
     * Pre-DPC's transaction, after its lock. Null where the record was finalized before.
     *
     * @param  array{figures: array<string, mixed>, sha256: string}  $signed  what the AO signed
     */
    public function submitWithPreDpc(PreDpcProposal $preDpc, array $signed, User $actor): ?VacancyPosition
    {
        $position = $this->recordForPreDpc($preDpc);

        if ($position === null || $position->status === VacancyPositionStatus::Finalized) {
            return null;
        }

        $locked = VacancyPosition::query()->whereKey($position->id)->lockForUpdate()->firstOrFail();

        if (! $locked->isDraft() || $locked->isSectionRevision() || $this->issuesBeforeApproval($locked) !== []) {
            throw new WorkflowException((string) __('vacancymaster.combined.not_ready'));
        }

        if ($this->submissionFigures($locked)['sha256'] !== $signed['sha256']) {
            throw new WorkflowException((string) __('vacancymaster.combined.changed'));
        }

        $locked->forceFill([
            'status' => VacancyPositionStatus::PendingApproval->value,
            'pre_dpc_proposal_id' => $preDpc->id,
            'submitted_with_pre_dpc_id' => $preDpc->id,
            'submitted_by' => $actor->id,
            'submitted_at' => now(),
            'submission_snapshot' => $signed['figures'],
            'submission_sha256' => $signed['sha256'],
            'return_remarks' => null,
            'returned_at' => null,
        ])->save();

        $this->record('vacancy_position.submitted_with_pre_dpc', $locked, __('vacancymaster.timeline.submitted_with_pre_dpc', [
            'number' => $preDpc->pre_dpc_number,
        ]), ['pre_dpc_proposal_id' => $preDpc->id, 'submission_sha256' => $signed['sha256']], $actor);

        return $locked;
    }

    /** The record that went to the AH with this Pre-DPC and awaits its decision. */
    public function pendingWithPreDpc(PreDpcProposal $preDpc): ?VacancyPosition
    {
        return VacancyPosition::query()
            ->where('submitted_with_pre_dpc_id', $preDpc->id)
            ->where('status', VacancyPositionStatus::PendingApproval->value)
            ->latest('id')
            ->first();
    }

    /**
     * What the AH signs and decides: the figures as the AO signed them, refused when
     * the record no longer gives the same (the AO's signature is not on these).
     *
     * @return array{figures: array<string, mixed>, sha256: string}|null
     */
    public function verifiedSubmission(PreDpcProposal $preDpc): ?array
    {
        $position = $this->pendingWithPreDpc($preDpc);

        if ($position === null) {
            return null;
        }

        $now = $this->submissionFigures($position);

        if ($position->submission_sha256 === null || ! hash_equals($position->submission_sha256, $now['sha256'])) {
            throw new WorkflowException((string) __('vacancymaster.combined.changed_since_signed'));
        }

        return $now;
    }

    /**
     * The AH's approval of the Pre-DPC finalizes its record (2026-11-19). Called inside
     * the Pre-DPC's transaction, once the Pre-DPC is approved.
     */
    public function approveWithPreDpc(PreDpcProposal $preDpc, User $actor): ?VacancyPosition
    {
        $position = $this->pendingWithPreDpc($preDpc);

        if ($position === null) {
            return null;
        }

        $this->verifiedSubmission($preDpc);
        $finalized = $this->freeze($position, $actor, VacancyPositionStatus::PendingApproval);

        $this->record('vacancy_position.approved_with_pre_dpc', $finalized, __('vacancymaster.timeline.approved_with_pre_dpc', [
            'number' => $preDpc->pre_dpc_number,
        ]), ['pre_dpc_proposal_id' => $preDpc->id, 'submission_sha256' => $position->submission_sha256], $actor);

        return $finalized;
    }

    /**
     * A corrected Pre-DPC accepted by the AO (2026-12-16): the year's record is
     * frozen again under it, so the promotion share it divides the chairs by is the
     * corrected order's. A new revision, carrying every figure and entry unchanged,
     * supersedes the finalized one — never rewritten — and is what the DPC is then
     * calculated from. A section revision still open moves onto the corrected order
     * and is frozen under it when the AO approves it.
     */
    public function rebaseOnCorrectedPreDpc(PreDpcProposal $amendment, User $actor): ?VacancyPosition
    {
        $current = $this->recordForPreDpc($amendment);

        if ($current === null || $current->pre_dpc_proposal_id === $amendment->id) {
            return null;
        }

        if ($current->status !== VacancyPositionStatus::Finalized) {
            $current->forceFill(['pre_dpc_proposal_id' => $amendment->id])->save();

            return null;
        }

        $reason = (string) __('vacancymaster.pre_dpc_corrected', ['number' => $amendment->pre_dpc_number, 'version' => $amendment->version]);
        $draft = $this->revise($current, $reason, $actor);
        $draft->forceFill(['pre_dpc_proposal_id' => $amendment->id])->save();
        $finalized = $this->finalize($draft->fresh() ?? $draft, $actor);

        $this->record('vacancy_position.rebased_on_pre_dpc', $finalized, $reason, [
            'pre_dpc_proposal_id' => $amendment->id,
            'supersedes' => $current->uuid,
        ], $actor);

        return $finalized;
    }

    /** The AH's return of the Pre-DPC returns its record, with the same remarks (2026-11-19). */
    public function returnWithPreDpc(PreDpcProposal $preDpc, string $remarks, User $actor): ?VacancyPosition
    {
        $position = $this->pendingWithPreDpc($preDpc);

        if ($position === null) {
            return null;
        }

        $locked = VacancyPosition::query()->whereKey($position->id)->lockForUpdate()->firstOrFail();
        $locked->forceFill([
            'status' => VacancyPositionStatus::Draft->value,
            'return_remarks' => trim($remarks),
            'returned_at' => now(),
        ])->save();

        $this->record('vacancy_position.returned_with_pre_dpc', $locked, __('vacancymaster.timeline.returned_with_pre_dpc', [
            'number' => $preDpc->pre_dpc_number,
        ]), ['pre_dpc_proposal_id' => $preDpc->id, 'remarks' => trim($remarks)], $actor);

        return $locked;
    }

    /**
     * Everything that stops the record, except that its Pre-DPC is not yet approved —
     * the two are decided together.
     *
     * @return list<array{key: string, params: array<string, mixed>}>
     */
    private function issuesBeforeApproval(VacancyPosition $position): array
    {
        return array_values(array_filter(
            $this->breakdown($position->fresh() ?? $position)['issues'],
            fn (array $issue): bool => $issue['key'] !== 'pre_dpc_not_approved',
        ));
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function record(string $event, VacancyPosition $position, string $description, array $properties, User $actor): void
    {
        $this->timeline->record($event, $position, $description, [
            'department_id' => $position->department_id,
            'post_name' => $position->post_name,
            'vacancy_year' => $position->vacancy_year,
            'revision' => $position->revision,
            ...$properties,
        ], $actor);
    }

    private function assertDraft(VacancyPosition $position): void
    {
        if (! $position->isDraft()) {
            throw new WorkflowException(__('vacancymaster.errors.not_draft'));
        }
    }

    /**
     * The years offered in the vacancy year pickers, latest first: up to the coming
     * year, or further where a DPC has been opened for a later year (the DPC Year may
     * be typed as any year, 2026-11-12).
     *
     * @return list<int>
     */
    public static function selectableYears(): array
    {
        $latest = max(
            (int) now()->year + 1,
            (int) DB::table('pre_dpc_proposals')->max('dpc_year'),
            (int) DB::table('dpc_proposals')->max('dpc_year'),
        );

        return range(min($latest, (int) config('dpc.latest_dpc_year', 2100)), (int) config('dpc.vacancy_master.earliest_year', 2019));
    }

    private function assertYear(int $year): void
    {
        $earliest = (int) config('dpc.vacancy_master.earliest_year', 2019);

        $latest = (int) config('dpc.latest_dpc_year', 2100);

        if ($year < $earliest || $year > $latest) {
            throw new WorkflowException(__('vacancymaster.errors.year_out_of_range', [
                'from' => $earliest,
                'to' => $latest,
            ]));
        }
    }

    private function clean(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
