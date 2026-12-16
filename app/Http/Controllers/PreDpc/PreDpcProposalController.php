<?php

declare(strict_types=1);

namespace App\Http\Controllers\PreDpc;

use App\Domain\Allotment\Services\ProposalAllotmentService;
use App\Domain\Authentication\Models\User;
use App\Domain\Dpc\Services\VacancyMasterService;
use App\Domain\Identity\Services\SupportingDocumentStore;
use App\Domain\Master\Enums\ExperienceUnit;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\Master\Models\Qualification;
use App\Domain\Master\Services\PostAttributeResolver;
use App\Domain\Master\Services\PostAttributes;
use App\Domain\Notification\Services\NewItemTracker;
use App\Domain\PreDpc\Enums\PreDpcStatus;
use App\Domain\PreDpc\Models\PreDpcProposal;
use App\Domain\PreDpc\Models\PreDpcSectionAgreement;
use App\Domain\PreDpc\Models\PreDpcSeniorityList;
use App\Domain\PreDpc\Requests\ReturnPreDpcProposalRequest;
use App\Domain\PreDpc\Requests\SavePreDpcProposalRequest;
use App\Domain\PreDpc\Services\PreDpcAgreementService;
use App\Domain\PreDpc\Services\PreDpcCorrectionService;
use App\Domain\PreDpc\Services\PreDpcProposalService;
use App\Domain\Shared\Workflow\WorkflowException;
use App\Domain\Shared\Workflow\WorkflowTransition;
use App\Domain\UserManagement\Services\DepartmentUserAuthority;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PreDpcProposalController extends Controller
{
    public function __construct(
        private readonly PreDpcProposalService $service,
        private readonly PostAttributeResolver $postAttributes,
        private readonly ProposalAllotmentService $allotments,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', PreDpcProposal::class);

        return view('pre-dpc.index', [
            // Only what this officer is allotted (A3, 2026-10-26).
            // Any department's (2026-10-27): the allotment is the scope.
            'proposals' => $this->allotments->scopeTo(PreDpcProposal::query(), $request->user())
                ->with(['promotionToPost', 'promotionSources.promotionFromPost'])
                // Newest exercise first, then newest version within it: the list
                // is read to find "the current 2026 proposal for this pair".
                ->orderByDesc('dpc_year')
                ->orderByDesc('id')
                ->paginate(20),
        ]);
    }

    public function edit(Request $request, PreDpcProposal $preDpc): View|RedirectResponse
    {
        $this->authorize('view', $preDpc);

        // Order matters, and it is not arbitrary. A proposal that is merely past
        // editing gets a redirect and an explanation; only an actor who may not
        // author at all gets a 403. Authorising `update` first would turn the
        // first case into the second and lose the message.
        if (! $preDpc->status->isEditable()) {
            return redirect()->route('pre-dpc.show', $preDpc)->with('status', __('messages.flash.only_draft_returned_proposals_can'));
        }

        $this->authorize('update', $preDpc);

        return view('pre-dpc.form', $this->formData($request, $preDpc));
    }

    public function update(SavePreDpcProposalRequest $request, PreDpcProposal $preDpc): RedirectResponse
    {
        $this->authorize('update', $preDpc);

        $data = $request->safe()->except(['rules_document', 'rules_document_title', 'seniority_to', 'declaration']);
        // The seniority list a feeder row carries is a file, not a term of the order.
        if (isset($data['promotion_sources']) && is_array($data['promotion_sources'])) {
            $data['promotion_sources'] = array_map(fn ($row) => is_array($row) ? array_diff_key($row, ['seniority_list' => true]) : $row, $data['promotion_sources']);
        }
        try {
            $this->service->updateDraft($preDpc, $data);
        } catch (WorkflowException $e) {
            return back()->withInput()->withErrors([$e->field ?? 'workflow' => $e->getMessage()]);
        }

        // Who declared the proposal prepared to the Bharti Niyam, and when (2026-10-30).
        $preDpc->forceFill(['prepared_declaration_at' => now(), 'prepared_declaration_by' => $request->user()?->id])->save();

        // The Bharti Niyam PDF (2026-10-30), replacing any earlier one.
        if ($request->hasFile('rules_document')) {
            $stored = app(SupportingDocumentStore::class)->store($request->file('rules_document'), 'pre-dpc-rules');
            $preDpc->forceFill([
                'rules_document_disk' => $stored['document_disk'], 'rules_document_path' => $stored['document_path'],
                'rules_document_name' => $stored['document_name'], 'rules_document_sha256' => $stored['document_sha256'],
            ])->save();
        }

        // Its title (MoM of 27 November 2026, point 3).
        $title = trim((string) $request->validated('rules_document_title', ''));
        $preDpc->forceFill(['rules_document_title' => $title === '' ? null : $title])->save();

        // The seniority lists uploaded on the form (MoM of 27 November 2026, point 1):
        // the post promoted to, and each feeder row's own post.
        $preDpc->refresh();
        if ($request->hasFile('seniority_to') && $preDpc->promotion_to_post_id !== null) {
            $this->storeSeniorityList($preDpc, PreDpcSeniorityList::TO, (int) $preDpc->promotion_to_post_id, $request->file('seniority_to'), $request->user());
        }
        foreach ((array) $request->input('promotion_sources', []) as $index => $row) {
            $postId = (int) ($row['promotion_from_post_id'] ?? 0);
            if ($postId > 0 && $request->hasFile("promotion_sources.{$index}.seniority_list")) {
                $this->storeSeniorityList($preDpc, PreDpcSeniorityList::FROM, $postId, $request->file("promotion_sources.{$index}.seniority_list"), $request->user());
            }
        }

        // The Department Admin's way on (2026-12-14): its Vacancy Management first, up
        // to the summary, then the AO and AH (2026-10-28), then the send.
        if (($vacancy = $this->vacancyStep($request, $preDpc)) !== null) {
            return $vacancy;
        }

        if (! $this->allotments->isAllottedInAnyRole($request->user(), $preDpc) && $this->allotments->current($preDpc) === null) {
            return redirect()->route('department.allotments.pre-dpc.edit', $preDpc)->with('status', __('allotments.saved_assign_next'));
        }

        return redirect()->route('pre-dpc.show', $preDpc)->with('status', __('messages.flash.draft_updated'));
    }

    /**
     * The Bharti Niyam PDF, to whoever may read the Pre-DPC.
     */
    public function rulesDocument(PreDpcProposal $preDpc): StreamedResponse
    {
        $this->authorize('view', $preDpc);

        return app(SupportingDocumentStore::class)->download($preDpc->rules_document_disk, $preDpc->rules_document_path, $preDpc->rules_document_name);
    }

    /**
     * Upload the seniority list of one post (MoM of 27 November 2026, point 1): the post
     * promoted to, or one post promoted from. Replaces any earlier list of that post.
     */
    public function uploadSeniorityList(Request $request, PreDpcProposal $preDpc): RedirectResponse
    {
        $this->authorize('update', $preDpc);

        $data = $request->validate([
            'kind' => ['required', Rule::in([PreDpcSeniorityList::TO, PreDpcSeniorityList::FROM])],
            'department_post_id' => ['required', 'integer'],
            'seniority_list' => ['required', 'file', 'mimes:pdf', 'mimetypes:application/pdf', 'extensions:pdf', 'max:10240'],
        ], ['seniority_list.required' => __('predpc.seniority.file_required')]);

        // Only a post this Pre-DPC requires a list of.
        $required = collect($preDpc->requiredSeniorityLists())
            ->first(fn (array $r): bool => $r['kind'] === $data['kind'] && (int) $r['post']->id === (int) $data['department_post_id']);
        abort_if($required === null, 422);

        $this->storeSeniorityList($preDpc, (string) $data['kind'], (int) $data['department_post_id'], $request->file('seniority_list'), $request->user());

        return redirect()->to(route('pre-dpc.show', $preDpc).'#seniority-lists')->with('status', __('predpc.seniority.uploaded', ['post' => $required['post']->name]));
    }

    /**
     * Where a saved Pre-DPC's Department Admin goes next while its Vacancy Management
     * record is not ready to go with it (2026-12-14): the record, opened for them if
     * it is not yet, at its summary — the record screen falls back to the first step
     * still to do. Null when the record is ready, or is not this viewer's to keep.
     */
    private function vacancyStep(Request $request, PreDpcProposal $preDpc): ?RedirectResponse
    {
        $user = $request->user();
        $preDpc->loadMissing('department', 'promotionToPost');
        $department = $preDpc->department;
        $post = $preDpc->promotionToPost;

        if ($user === null || $department === null || $post === null || $preDpc->dpc_year === null
            || ! $this->service->vacancyGoesWithSubmission()
            || ! in_array($preDpc->status, [PreDpcStatus::Draft, PreDpcStatus::Returned], true)
            || ! app(DepartmentUserAuthority::class)->isDepartmentAdmin($user)
            || (int) $user->department_id !== (int) $preDpc->department_id) {
            return null;
        }

        $vacancies = app(VacancyMasterService::class);
        if ($vacancies->submissionBlockers($preDpc) === []) {
            return null;
        }

        $year = (int) $preDpc->dpc_year;
        if ($vacancies->current($department->id, $post->name, $year) === null) {
            try {
                $vacancies->openDraft($department, $post, $year, $user);
            } catch (WorkflowException) {
                return null;
            }
        }

        return redirect()->route('vacancy-records.show', [$department, $year, $post, 'section' => 'summary'])
            ->with('status', __('predpc.flow.saved_vacancy_next'));
    }

    /** Store one post's seniority list, replacing any earlier one of that post. */
    private function storeSeniorityList(PreDpcProposal $preDpc, string $kind, int $postId, UploadedFile $file, ?User $user): void
    {
        $stored = app(SupportingDocumentStore::class)->store($file, 'pre-dpc-seniority');
        PreDpcSeniorityList::query()->updateOrCreate(
            ['pre_dpc_proposal_id' => $preDpc->id, 'kind' => $kind, 'department_post_id' => $postId],
            ['disk' => $stored['document_disk'], 'path' => $stored['document_path'], 'original_name' => $stored['document_name'], 'sha256' => $stored['document_sha256'], 'uploaded_by' => $user?->id],
        );
    }

    /** One seniority list (MoM of 27 November 2026, point 1), to whoever may read the Pre-DPC. */
    public function seniorityList(PreDpcProposal $preDpc, PreDpcSeniorityList $list): StreamedResponse
    {
        $this->authorize('view', $preDpc);
        abort_unless((int) $list->pre_dpc_proposal_id === (int) $preDpc->id, 404);

        return app(SupportingDocumentStore::class)->download($list->disk, $list->path, $list->original_name);
    }

    /**
     * "Submit and send it to AO" (2026-12-15): the Pre-DPC and its Vacancy
     * Management go to the AO from this tab only, through the same single eSign.
     */
    public function send(PreDpcProposal $preDpc): View
    {
        $this->authorize('submit', $preDpc);
        $preDpc->load('promotionToPost');

        return view('pre-dpc.send', [
            'proposal' => $preDpc,
            'blockers' => $this->service->submitBlockers($preDpc),
        ]);
    }

    /**
     * The AO's Accept Pre-DPC tab (business decision, 2026-12-16): an Agree on the
     * Pre-DPC Details and on the Vacancy Management, each separately; Accept with
     * eSign once both are agreed on this send; Send Back with a reason, no Agree.
     */
    public function accept(Request $request, PreDpcProposal $preDpc): View
    {
        abort_unless($request->user()?->can('approve', $preDpc) || $request->user()?->can('return', $preDpc), 403);
        app(NewItemTracker::class)->markSeen($request->user(), $preDpc);
        $preDpc->load('promotionToPost');
        $agreements = app(PreDpcAgreementService::class);

        return view('pre-dpc.accept', [
            'proposal' => $preDpc,
            'agreed' => $agreements->agreements($preDpc, $request->user()),
            'missing' => $agreements->missing($preDpc, $request->user()),
            'blockers' => $this->service->submitBlockers($preDpc),
        ]);
    }

    public function agree(Request $request, PreDpcProposal $preDpc): RedirectResponse
    {
        $this->authorize('agree', $preDpc);
        $section = (string) $request->validate([
            'section' => ['required', 'string', Rule::in(PreDpcSectionAgreement::SECTIONS)],
        ])['section'];

        app(PreDpcAgreementService::class)->agree($preDpc, $request->user(), $section);

        return redirect()->route('pre-dpc.accept', $preDpc)
            ->with('status', __('predpc.accept.agreed_flash', ['section' => __('predpc.accept.sections.'.$section)]));
    }

    public function show(Request $request, PreDpcProposal $preDpc): View
    {
        $this->authorize('view', $preDpc);
        // Opened: no longer NEW for this user (2026-12-16).
        app(NewItemTracker::class)->markSeen($request->user(), $preDpc);
        $preDpc->load(
            'promotionToPost.payScale',
            'promotionSources.promotionFromPost.payScale',
            'promotionSources.qualifications',
            'payScale', 'approver', 'signature', 'parentVersion',
        );

        return view('pre-dpc.show', [
            'proposal' => $preDpc,
            // Shown while it can still be fixed before signing (2026-11-03).
            'blockers' => in_array($preDpc->status, [PreDpcStatus::Draft, PreDpcStatus::Returned, PreDpcStatus::Submitted], true)
                ? $this->service->submitBlockers($preDpc)
                : [],
            'transitions' => WorkflowTransition::query()
                ->where('workflow', 'pre_dpc')
                ->where('subject_type', $preDpc->getMorphClass())
                ->where('subject_id', $preDpc->id)
                ->with('actor')
                ->orderBy('occurred_at')
                ->orderBy('uuid')
                ->get(),
            // The AO's correction request on it, open or the latest (2026-12-16).
            'correction' => app(PreDpcCorrectionService::class)->openFor($preDpc),
            'correctionRefusal' => $preDpc->status === PreDpcStatus::Approved && $preDpc->isActive()
                ? app(PreDpcCorrectionService::class)->requestRefusal($preDpc, $request->user())
                : null,
        ]);
    }

    /**
     * The allotted AO sends the accepted Pre-DPC back to the Department Admin for
     * correction, with the reason (confirmed workflow, 2026-12-16).
     */
    public function requestCorrection(Request $request, PreDpcProposal $preDpc): RedirectResponse
    {
        $this->authorize('view', $preDpc);
        $data = $request->validateWithBag('correction', ['correction_reason' => ['required', 'string', 'max:2000']], [], ['correction_reason' => __('predpc.correction.reason')]);

        try {
            app(PreDpcCorrectionService::class)->request($preDpc, $request->user(), $data['correction_reason']);
        } catch (WorkflowException $e) {
            return redirect()->route('pre-dpc.show', $preDpc)->withErrors(['workflow' => $e->getMessage()]);
        }

        return redirect()->route('pre-dpc.show', $preDpc)->with('status', __('predpc.correction.requested_flash'));
    }

    public function withdrawCorrection(Request $request, PreDpcProposal $preDpc): RedirectResponse
    {
        $this->authorize('view', $preDpc);

        try {
            app(PreDpcCorrectionService::class)->withdraw($preDpc, $request->user());
        } catch (WorkflowException $e) {
            return redirect()->route('pre-dpc.show', $preDpc)->withErrors(['workflow' => $e->getMessage()]);
        }

        return redirect()->route('pre-dpc.show', $preDpc)->with('status', __('predpc.correction.withdrawn_flash'));
    }

    public function submit(Request $request, PreDpcProposal $preDpc): RedirectResponse
    {
        return $this->runTransition($request, $preDpc, fn () => $this->service->submit($preDpc, $request->user(), $request), (string) __('messages.flash.proposal_submitted_approval'));
    }

    public function approve(Request $request, PreDpcProposal $preDpc): RedirectResponse
    {
        return $this->runTransition($request, $preDpc, fn () => $this->service->approve($preDpc, $request->user(), $request), (string) __('messages.flash.proposal_approved_signed'));
    }

    public function return(ReturnPreDpcProposalRequest $request, PreDpcProposal $preDpc): RedirectResponse
    {
        return $this->runTransition($request, $preDpc, fn () => $this->service->return($preDpc, $request->user(), (string) $request->validated('return_remarks'), $request), (string) __('messages.flash.proposal_returned_officer'));
    }

    public function cancel(Request $request, PreDpcProposal $preDpc): RedirectResponse
    {
        return $this->runTransition($request, $preDpc, fn () => $this->service->cancel($preDpc, $request->user(), $request), (string) __('messages.flash.proposal_cancelled'));
    }

    /**
     * Discard a draft (business instruction, 2026-09-06).
     *
     * Redirects to the list rather than back, because "back" is the page for a
     * proposal that no longer appears anywhere.
     */
    public function destroy(Request $request, PreDpcProposal $preDpc): RedirectResponse
    {
        $this->authorize('delete', $preDpc);

        $number = $preDpc->pre_dpc_number;

        try {
            $this->service->delete($preDpc, $request->user(), $request);
        } catch (WorkflowException $e) {
            return back()->withErrors(['status' => $e->getMessage()]);
        }

        // Back to the Department Admin's own Pre-DPC list: only the Department Admin
        // deletes a draft, and pre-dpc.index is the AO's list, which the Department
        // Admin may not open — UAT's delete "worked" and then showed an error page.
        return redirect()
            ->route('department.allotments.index', ['view' => 'pre-dpc'])
            ->with('status', __('predpc.show.draft_deleted', ['number' => $number ?? '—']));
    }

    public function amend(Request $request, PreDpcProposal $preDpc): RedirectResponse
    {
        $this->authorize('amend', $preDpc);

        $draft = $this->service->amend($preDpc, $request->user());

        return redirect()->route('pre-dpc.edit', $draft)->with('status', __('messages.flash.new_draft_version', ['version' => $draft->version]));
    }

    /**
     * Submit, approve, return and cancel.
     *
     * Authorised here only to the **department boundary**. The role and the
     * legal state of each transition are enforced by `WorkflowEngine::assertAllowed()`,
     * which refuses with a message naming the transition and the state it was
     * attempted from — more use to a user than a bare 403, and the reason this
     * is deliberately not `authorize('submit', ...)`.
     */
    private function runTransition(Request $request, PreDpcProposal $preDpc, callable $action, string $success): RedirectResponse
    {
        $this->authorize('view', $preDpc);

        try {
            $action();
        } catch (WorkflowException $e) {
            return redirect()->route('pre-dpc.show', $preDpc)->withErrors(['workflow' => $e->getMessage()]);
        }

        return redirect()->route('pre-dpc.show', $preDpc)->with('status', $success);
    }

    private function departmentId(Request $request): ?int
    {
        return $request->user()->department_id;
    }

    /**
     * @return list<int>
     */
    private function allottedDepartments(Request $request): array
    {
        // The officer's own department as before, and every department whose
        // Pre-DPC they are the AO of.
        $own = $this->departmentId($request);

        return collect($own === null ? [] : [$own])->merge($this->allotments->scopeTo(PreDpcProposal::query(), $request->user())
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('proposal_allotments')
                ->whereColumn('proposal_allotments.pre_dpc_proposal_id', 'pre_dpc_proposals.id')
                ->whereNull('proposal_allotments.ended_at')
                ->where('proposal_allotments.ao_user_id', $request->user()->id))
            ->distinct()
            ->pluck('department_id'))
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Pay Scale and Class for the posts asked about
     * (change item 5).
     *
     * **The form does not compute these; it asks for them.** The one derivation
     * lives in `PostAttributeResolver` and is what the service stores, so the boxes
     * the officer sees fill in cannot disagree with what is saved. A JSON endpoint
     * rather than a page of embedded post data because the Department Post master
     * grows and the mapping attached to a post can be superseded between opening the
     * form and submitting it.
     *
     * **Several posts in one call, and per post rather than per pair.** A promotion
     * may draw on several feeders and each has its own scale, class and qualifying
     * service; asking about them one at a time would cost a round trip per row and
     * let the rows on screen drift out of step with each other.
     *
     * Scoped to the signed-in officer's own department by the resolver, which
     * returns nothing for a post belonging to anyone else — so this cannot be used
     * to read another department's establishment.
     */
    public function derivedAttributes(Request $request): JsonResponse
    {
        $this->authorize('derive', PreDpcProposal::class);

        $ids = array_map('intval', (array) $request->input('post_ids', []));

        // A single `post_id` is accepted too, so one row changing does not have to
        // send the whole list.
        if ($request->filled('post_id')) {
            $ids[] = $request->integer('post_id');
        }

        // Posts of the departments whose Pre-DPC this officer is allotted to as AO
        // (2026-10-27) — never another department's establishment.
        $posts = collect();
        foreach ($this->allottedDepartments($request) as $departmentId) {
            $posts = $posts->merge($this->postAttributes->resolveMany($departmentId, array_values(array_filter($ids))));
        }

        return response()->json([
            'posts' => $posts->map(fn (PostAttributes $attributes): array => $attributes->toArray())->values()->all(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formData(Request $request, PreDpcProposal $proposal): array
    {
        // The proposal's department, whichever the officer belongs to (2026-10-27).
        $departmentId = $proposal->exists ? (int) $proposal->department_id : $this->departmentId($request);

        return [
            'proposal' => $proposal,
            // The Department Admin may correct the post on a draft never sent, while
            // nothing is saved against it yet (2026-12-15).
            'toPostChangeable' => $proposal->exists && $this->service->promotionToPostChangeable($proposal),
            /*
             | Only the mapping **in force** may be named on a new Pre-DPC.
             |
             | `inForce()` rather than a status check: a superseded mapping is
             | inactive too, so the status filter alone would have worked by
             | accident. The scope says what is meant — a mapping the Government
             | has replaced cannot sanction a promotion today, even though it must
             | remain on record for the DPCs it did sanction.
             */
            'posts' => DepartmentPost::query()
                ->inForce()
                ->where('department_id', $departmentId)
                ->orderBy('name')
                ->get(),
            'qualifications' => Qualification::query()->selectable()->inDropdownOrder()->get(),
            'experienceUnits' => ExperienceUnit::cases(),

            // Pay Scale and Class are shown, never chosen
            // (item 5) — so the form is given the values for the posts already
            // selected and asks the endpoint above for the rest as rows change.
            'derived' => $this->postAttributes->resolveMany(
                $departmentId ?? 0,
                array_values(array_filter(array_merge(
                    [$proposal->promotion_to_post_id],
                    $proposal->promotionSources->pluck('promotion_from_post_id')->all(),
                ))),
            ),
        ];
    }
}
