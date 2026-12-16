<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Allotment\Services\ProposalAllotmentService;
use App\Domain\Department\Models\Department;
use App\Domain\Dpc\Enums\VacancyEntryKind;
use App\Domain\Dpc\Enums\VacancyReason;
use App\Domain\Dpc\Models\VacancyPosition;
use App\Domain\Dpc\Models\VacancyPositionEntry;
use App\Domain\Dpc\Models\VacancyPositionSanctionedStrength;
use App\Domain\Dpc\Models\VacancyPositionWorkingStrength;
use App\Domain\Dpc\Requests\SaveSanctionedStrengthRequest;
use App\Domain\Dpc\Requests\SaveStrengthRequest;
use App\Domain\Dpc\Requests\SaveWorkingStrengthRequest;
use App\Domain\Dpc\Requests\StoreVacancyEntryRequest;
use App\Domain\Dpc\Requests\VerifyVacancyEntryRequest;
use App\Domain\Dpc\Services\VacancyMasterService;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\PreDpc\Enums\PreDpcStatus;
use App\Domain\PreDpc\Models\PreDpcProposal;
use App\Domain\Shared\Models\ActivityTimeline;
use App\Domain\Shared\Workflow\WorkflowException;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Vacancy Master, inside Department Management.
 *
 * The department is the one in the URL — there is no department picker — and every
 * post, position, entry and document is checked to belong to it. The whole group is
 * behind `role:admin`; each write also asserts the role here, so the rule does not
 * rest on the route file alone.
 */
class VacancyMasterController extends Controller
{
    public function __construct(private readonly VacancyMasterService $vacancies) {}

    public function index(Request $request, Department $department): View
    {
        $this->assertCanView($request, $department);
        $year = $this->year($request);

        return view('admin.vacancy-master.index', [
            ...$this->context($request, $department),
            'department' => $department,
            'year' => $year,
            'years' => $this->selectableYears(),
            'rows' => collect($this->vacancies->postsFor($department, $year))->map(fn (array $row): array => [
                ...$row,
                'status' => $this->vacancies->statusKey($row['position'], $row['breakdown']),
            ])->all(),
            'seniorityReference' => $this->vacancies->seniorityReferenceDate($year),
        ]);
    }

    /**
     * The four steps of a position, each on its own screen so a user meets one
     * question at a time: what is sanctioned for the year, who is working on 1 January,
     * what falls vacant during the year, and the result.
     */
    public const SECTIONS = ['sanctioned', 'working', 'vacancies', 'summary'];

    public function show(Request $request, Department $department, int $year, DepartmentPost $post): View
    {
        $this->assertCanView($request, $department);
        $this->assertPostInDepartment($department, $post);

        $position = $this->vacancies->current($department->id, $post->name, $year);
        $position?->load(
            'sanctionedStrengthHistory.recorder', 'sanctionedStrength',
            'workingStrengthHistory.recorder', 'workingStrength',
            'entries.recorder', 'entries.verifier', 'entries.higherPost', 'entries.higherDpcProposal',
        );

        return view('admin.vacancy-master.show', [
            ...$this->context($request, $department),
            'section' => $this->section($request, $position),
            'department' => $department,
            'year' => $year,
            'post' => $post,
            'position' => $position,
            'breakdown' => $position === null ? null : $this->vacancies->breakdown($position),
            'revisions' => $revisions = $this->vacancies->revisions($department->id, $post->name, $year),

            // Every recorded step of every revision of this record, newest first:
            // who did what, and when.
            'trail' => ActivityTimeline::query()
                ->where('subject_type', (new VacancyPosition)->getMorphClass())
                ->whereIn('subject_id', $revisions->pluck('id'))
                ->orderByDesc('occurred_at')
                ->orderByDesc('id')
                ->get(),
            // Only posts on a higher pay scale (UAT, 2026-11-02).
            'higherPosts' => $this->vacancies->higherPostsThan($post),
            'kinds' => [VacancyEntryKind::DeputationIn, VacancyEntryKind::Deputation, VacancyEntryKind::Anticipated],
            'reasons' => [VacancyReason::Retirement, VacancyReason::HigherPostPromotion],
            'preDpc' => $position !== null && $position->preDpcProposal !== null ? $position->preDpcProposal : $this->vacancies->approvedPreDpc($department->id, $post->name, $year),
            'seniorityReference' => $this->vacancies->seniorityReferenceDate($year),
        ]);
    }

    /**
     * "Proceed with Vacancy Management for the Post" on an approved Pre-DPC: the
     * record of its department, post and year — opened for the Authorized Officer
     * when there is none yet.
     */
    public function fromPreDpc(Request $request, PreDpcProposal $preDpc): RedirectResponse
    {
        $preDpc->loadMissing('department', 'promotionToPost');
        $department = $preDpc->department;
        $post = $preDpc->promotionToPost;

        abort_if($department === null || $post === null || $preDpc->dpc_year === null, 404);
        $this->assertCanView($request, $department);
        // From a Pre-DPC in progress too (2026-11-04); a cancelled or superseded one is not.
        abort_unless(
            ($preDpc->status === PreDpcStatus::Approved && $preDpc->isActive())
            || in_array($preDpc->status, [PreDpcStatus::Draft, PreDpcStatus::Returned, PreDpcStatus::Submitted], true),
            403,
        );

        $year = (int) $preDpc->dpc_year;
        $show = fn (string $section) => redirect()->route('vacancy-records.show', [$department, $year, $post, 'section' => $section]);

        if ($this->vacancies->current($department->id, $post->name, $year) !== null || ! $this->canManage($request, $department)) {
            return $show('');
        }

        try {
            $this->vacancies->openDraft($department, $post, $year, $request->user());
        } catch (WorkflowException $e) {
            return redirect()->route('pre-dpc.show', $preDpc)->withErrors(['workflow' => $e->getMessage()]);
        }

        return $show('sanctioned')->with('status', __('vacancymaster.flash.draft_opened'));
    }

    public function open(Request $request, Department $department, int $year, DepartmentPost $post): RedirectResponse
    {
        $this->assertCanManage($request, $department);
        $this->assertPostInDepartment($department, $post);

        return $this->attempt($department, $year, $post, function () use ($department, $post, $year, $request): string {
            $this->vacancies->openDraft($department, $post, $year, $request->user());

            return __('vacancymaster.flash.draft_opened');
        }, 'sanctioned', 'sanctioned');
    }

    public function saveSanctionedStrength(SaveSanctionedStrengthRequest $request, Department $department, int $year, DepartmentPost $post): RedirectResponse
    {
        $this->assertCanManage($request, $department);
        $position = $this->draftFor($department, $year, $post);

        return $this->attempt($department, $year, $post, function () use ($position, $request): string {
            $this->vacancies->saveSanctionedStrength($position, $request->safe()->except('document'), $request->file('document'), $request->user());

            return __('vacancymaster.flash.sanctioned_saved');
        }, 'sanctioned', 'working');
    }

    /** Sanctioned and working strength from the one screen of a record kept per Pre-DPC. */
    public function saveStrength(SaveStrengthRequest $request, Department $department, int $year, DepartmentPost $post): RedirectResponse
    {
        $this->assertCanManage($request, $department);
        $position = $this->draftFor($department, $year, $post);

        return $this->attempt($department, $year, $post, function () use ($position, $request): string {
            $this->vacancies->saveStrength($position, $request->safe()->except('document'), $request->file('document'), $request->user());

            return __('vacancymaster.flash.strength_saved');
        }, 'sanctioned', 'vacancies');
    }

    public function saveWorkingStrength(SaveWorkingStrengthRequest $request, Department $department, int $year, DepartmentPost $post): RedirectResponse
    {
        $this->assertCanManage($request, $department);
        $position = $this->draftFor($department, $year, $post);

        return $this->attempt($department, $year, $post, function () use ($position, $request): string {
            $this->vacancies->saveWorkingStrength($position, $request->safe()->except('document'), $request->file('document'), $request->user());

            return __('vacancymaster.flash.working_saved');
        }, 'working', 'vacancies');
    }

    public function storeEntry(StoreVacancyEntryRequest $request, Department $department, int $year, DepartmentPost $post): RedirectResponse
    {
        $this->assertCanManage($request, $department);
        $position = $this->draftFor($department, $year, $post);

        return $this->attempt($department, $year, $post, function () use ($position, $request): string {
            $this->vacancies->addEntry($position, $request->safe()->except('document'), $request->file('document'), $request->user());

            return __('vacancymaster.flash.entry_added');
        }, 'vacancies', 'vacancies', 'default', ['part' => self::partOf((string) $request->input('kind'))]);
    }

    public function verifyEntry(VerifyVacancyEntryRequest $request, Department $department, int $year, DepartmentPost $post, VacancyPositionEntry $entry): RedirectResponse
    {
        $this->assertCanManage($request, $department);
        $this->assertEntryInPost($department, $year, $post, $entry);

        return $this->attempt($department, $year, $post, function () use ($entry, $request): string {
            $this->vacancies->verifyEntry($entry, $request->validated(), $request->user());

            return __('vacancymaster.flash.entry_verified');
        }, 'vacancies', 'vacancies', VerifyVacancyEntryRequest::bagFor($entry), ['part' => self::partOf($entry->kind->value)]);
    }

    public function withdrawEntry(Request $request, Department $department, int $year, DepartmentPost $post, VacancyPositionEntry $entry): RedirectResponse
    {
        $this->assertCanManage($request, $department);
        $this->assertEntryInPost($department, $year, $post, $entry);
        $data = $request->validateWithBag(VerifyVacancyEntryRequest::bagFor($entry), [
            'withdrawal_reason' => ['required', 'string', 'max:2000'],
        ], [], ['withdrawal_reason' => __('vacancymaster.entries.withdrawal_reason')]);

        return $this->attempt($department, $year, $post, function () use ($entry, $data, $request): string {
            $this->vacancies->withdrawEntry($entry, $data['withdrawal_reason'], $request->user());

            return __('vacancymaster.flash.entry_withdrawn');
        }, 'vacancies', 'vacancies', VerifyVacancyEntryRequest::bagFor($entry), ['part' => self::partOf($entry->kind->value)]);
    }

    public function finalize(Request $request, Department $department, int $year, DepartmentPost $post): RedirectResponse
    {
        $this->assertCanManage($request, $department);
        $position = $this->draftFor($department, $year, $post);

        $response = $this->attempt($department, $year, $post, function () use ($position, $request): string {
            $this->vacancies->finalize($position, $request->user());

            return __('vacancymaster.flash.finalized');
        }, 'summary', 'summary');

        // MoM of 12 November 2026: the pop-up says the matter is now with the AH.
        if ($position->fresh()?->isDraft() === false) {
            session()->flash('next_step', __('ui.next_step.after.vacancy_finalized'));
        }

        return $response;
    }

    /**
     * The AO no longer opens a revision of the whole record (2026-11-13): the AH
     * unlocks the section to be corrected. Kept as a route so an old bookmark is
     * refused plainly.
     */
    public function revise(Request $request, Department $department, int $year, DepartmentPost $post): RedirectResponse
    {
        abort(403, __('vacancymaster.section_revision.how_to_revise'));
    }

    public function unlockSection(Request $request, Department $department, int $year, DepartmentPost $post, string $section): RedirectResponse
    {
        $this->assertCanApprove($request, $department);
        $this->assertPostInDepartment($department, $post);
        $data = $request->validate(['revision_reason' => ['required', 'string', 'max:2000']], [], ['revision_reason' => __('vacancymaster.section_revision.reason')]);
        $position = $this->vacancies->current($department->id, $post->name, $year);
        abort_if($position === null, 404);

        return $this->attempt($department, $year, $post, function () use ($position, $section, $data, $request): string {
            $this->vacancies->unlockSection($position, $section, $data['revision_reason'], $request->user());
            session()->flash('next_step', __('vacancymaster.flash.section_unlocked'));

            return __('vacancymaster.flash.section_unlocked');
        }, 'summary', $section === VacancyMasterService::SECTION_STRENGTH ? 'sanctioned' : 'vacancies', 'default', ['part' => self::partOf($section)]);
    }

    public function submitRevision(Request $request, Department $department, int $year, DepartmentPost $post): RedirectResponse
    {
        $this->assertCanManage($request, $department);
        $position = $this->draftFor($department, $year, $post);

        return $this->attempt($department, $year, $post, function () use ($position, $request): string {
            $this->vacancies->submitRevision($position, $request->user());
            session()->flash('next_step', __('vacancymaster.flash.revision_submitted'));

            return __('vacancymaster.flash.revision_submitted');
        }, 'summary', 'summary');
    }

    public function approveRevision(Request $request, Department $department, int $year, DepartmentPost $post): RedirectResponse
    {
        $this->assertCanApprove($request, $department);
        $position = $this->draftFor($department, $year, $post);

        return $this->attempt($department, $year, $post, function () use ($position, $request): string {
            $result = $this->vacancies->approveRevision($position, $request->user());

            return implode(' ', array_filter([
                __('vacancymaster.flash.revision_approved'),
                $result['updated'] === [] ? null : __('vacancymaster.flash.revision_dpc_updated', ['list' => implode(', ', $result['updated'])]),
                $result['kept'] === [] ? null : __('vacancymaster.flash.revision_dpc_kept', ['list' => implode(', ', $result['kept'])]),
            ]));
        }, 'summary', 'summary');
    }

    public function returnRevision(Request $request, Department $department, int $year, DepartmentPost $post): RedirectResponse
    {
        $this->assertCanApprove($request, $department);
        $data = $request->validate(['return_remarks' => ['required', 'string', 'max:2000']], [], ['return_remarks' => __('vacancymaster.section_revision.return_remarks')]);
        $position = $this->draftFor($department, $year, $post);

        return $this->attempt($department, $year, $post, function () use ($position, $data, $request): string {
            $this->vacancies->returnRevision($position, $data['return_remarks'], $request->user());

            return __('vacancymaster.flash.revision_returned');
        }, 'summary', 'summary');
    }

    public function sanctionedStrengthDocument(Department $department, int $year, DepartmentPost $post, VacancyPositionSanctionedStrength $sanctionedStrength): StreamedResponse
    {
        $this->assertCanView(request(), $department);
        $this->assertPostInDepartment($department, $post);
        $this->assertPositionInPost($department, $year, $post, $sanctionedStrength->position);

        return $this->stream((string) $sanctionedStrength->disk, (string) $sanctionedStrength->path, (string) $sanctionedStrength->original_name);
    }

    public function workingStrengthDocument(Department $department, int $year, DepartmentPost $post, VacancyPositionWorkingStrength $workingStrength): StreamedResponse
    {
        $this->assertCanView(request(), $department);
        $this->assertPostInDepartment($department, $post);
        $this->assertPositionInPost($department, $year, $post, $workingStrength->position);

        return $this->stream((string) $workingStrength->disk, (string) $workingStrength->path, (string) $workingStrength->original_name);
    }

    public function entryDocument(Department $department, int $year, DepartmentPost $post, VacancyPositionEntry $entry): StreamedResponse
    {
        $this->assertCanView(request(), $department);
        $this->assertEntryInPost($department, $year, $post, $entry);

        return $this->stream((string) $entry->disk, (string) $entry->path, (string) $entry->original_name);
    }

    // ----------------------------------------------------------------- helpers

    /**
     * Run a write, then go to the next step on success or stay on the same step to
     * show what went wrong.
     */
    /**
     * A refused rule goes back to the step it came from, keyed by the field it is about
     * (or `workflow` when it is about no one field), in `$bag` — each entry's own forms
     * use their own bag, so a message never appears beside another form's field.
     */
    /**
     * @param  array<string, string|null>  $query  kept on the way back, e.g. the part (B1, B2, C) being worked on
     */
    private function attempt(Department $department, int $year, DepartmentPost $post, callable $action, string $here, string $next, string $bag = 'default', array $query = []): RedirectResponse
    {
        $records = $this->context(request(), $department)['records'];
        $target = fn (string $section): string => route($records.'.show', [$department, $year, $post, 'section' => $section, ...array_filter($query)]);

        try {
            $message = $action();
        } catch (WorkflowException $e) {
            return redirect()->to($target($here))->withErrors([$e->field ?? 'workflow' => $e->getMessage()], $bag)->withInput();
        }

        return redirect()->to($target($next))->with('status', $message);
    }

    /** The part of step "Vacancies during the year" a row of this kind is entered on. */
    public static function partOf(string $kind): ?string
    {
        return ['deputation_in' => 'b1', 'deputation' => 'b2', 'anticipated' => 'c'][$kind] ?? null;
    }

    /**
     * The step asked for, or — when none is — the first step that still needs work.
     */
    private function section(Request $request, ?VacancyPosition $position): string
    {
        $asked = (string) $request->query('section', '');

        if (in_array($asked, self::SECTIONS, true)) {
            return $asked;
        }

        if ($position === null || ! $position->isDraft()) {
            return $position === null ? 'sanctioned' : 'summary';
        }

        if ($position->sanctionedStrength === null) {
            return 'sanctioned';
        }

        return $position->workingStrength === null ? 'working' : 'vacancies';
    }

    private function draftFor(Department $department, int $year, DepartmentPost $post): VacancyPosition
    {
        $this->assertPostInDepartment($department, $post);
        $position = $this->vacancies->current($department->id, $post->name, $year);

        abort_if($position === null, 404);

        return $position;
    }

    /**
     * Who may see a department's vacancy records: its own Department Admin, who keeps
     * them (2026-12-08), and an Authorized Officer allotted to one of its proposals,
     * who reads them — an officer is posted to no department since 2026-12-08. Not
     * the Administrator (2026-11-02), and not the Administrative Head, who has no
     * Pre-DPC access at all (business decision, 2026-12-16).
     */
    private function assertCanView(Request $request, Department $department): void
    {
        $user = $request->user();

        abort_unless(
            $user !== null && ($this->canManage($request, $department) || (
                $user->hasRole(Role::AuthorizedOfficer->value)
                && app(ProposalAllotmentService::class)->isAllottedInDepartment($user, $department->id, [Role::AuthorizedOfficer])
            )),
            403,
        );
    }

    /**
     * Who may change them: the department's own Department Admin, who prepares the
     * Pre-DPC with its Vacancy Management (business decision, 2026-12-08; the
     * Authorized Officer until then). The Authorized Officer and the Administrative
     * Head read; the record is finalized when the Authorized Officer accepts the Pre-DPC.
     */
    private function canManage(Request $request, Department $department): bool
    {
        $user = $request->user();

        return $user !== null
            && $user->hasRole(Role::DepartmentAdmin->value)
            && $user->department_id === $department->id;
    }

    private function assertCanManage(Request $request, Department $department): void
    {
        abort_unless($this->canManage($request, $department), 403);
    }

    /**
     * Who unlocks a section and approves or returns a revision: the Authorized
     * Officer allotted to one of the department's proposals (business decision,
     * 2026-12-16 — the Pre-DPC correction runs AO → DA, and a change to what the AO
     * accepted needs the AO's re-approval). The Administrative Head did this from
     * 2026-11-13; their past unlocks and approvals stay on record as they were.
     */
    private function canApprove(Request $request, Department $department): bool
    {
        $user = $request->user();

        return $user !== null
            && $user->hasRole(Role::AuthorizedOfficer->value)
            && app(ProposalAllotmentService::class)->isAllottedInDepartment($user, $department->id, [Role::AuthorizedOfficer]);
    }

    private function assertCanApprove(Request $request, Department $department): void
    {
        abort_unless($this->canApprove($request, $department), 403);
    }

    /**
     * The routes and layout the screens use: the department's area only, since the
     * Administrator's copy was removed (2026-11-02).
     *
     * @return array{records: string, management: string, layout: string, canManage: bool, canApprove: bool}
     */
    private function context(Request $request, Department $department): array
    {
        return [
            'records' => 'vacancy-records',
            'management' => 'vacancy-management',
            'layout' => 'layouts.app',
            'canManage' => $this->canManage($request, $department),
            'canApprove' => $this->canApprove($request, $department),
        ];
    }

    private function assertPostInDepartment(Department $department, DepartmentPost $post): void
    {
        abort_unless($post->department_id === $department->id, 404);
    }

    private function assertPositionInPost(Department $department, int $year, DepartmentPost $post, ?VacancyPosition $position): void
    {
        abort_unless(
            $position !== null
                && $position->department_id === $department->id
                && $position->post_name === $post->name
                && $position->vacancy_year === $year,
            404,
        );
    }

    private function assertEntryInPost(Department $department, int $year, DepartmentPost $post, VacancyPositionEntry $entry): void
    {
        $this->assertPostInDepartment($department, $post);
        $this->assertPositionInPost($department, $year, $post, $entry->position);
    }

    private function stream(string $disk, string $path, string $name): StreamedResponse
    {
        $storage = Storage::disk($disk);

        abort_unless($storage->exists($path), 404);

        return $storage->download($path, $name, ['Content-Type' => 'application/pdf']);
    }

    private function year(Request $request): int
    {
        $year = (int) $request->query('year', (string) now()->year);
        $years = $this->selectableYears();

        return in_array($year, $years, true) ? $year : (int) now()->year;
    }

    /**
     * @return list<int>
     */
    private function selectableYears(): array
    {
        return VacancyMasterService::selectableYears();
    }
}
