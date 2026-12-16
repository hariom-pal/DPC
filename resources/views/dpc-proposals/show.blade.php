@extends('layouts.app')

@section('title', __('ui.screen.dpc_proposal', ['code' => $proposal->dpc_code ?? __('ui.screen.proposal')]))

{{-- The allotted AO / AH of this proposal, not any officer holding the role (2026-10-26). --}}
@php($isAO = app(\App\Domain\Allotment\Services\ProposalAllotmentService::class)->isAllotted(auth()->user(), $proposal, \App\Enums\Role::AuthorizedOfficer))
@php($isAH = app(\App\Domain\Allotment\Services\ProposalAllotmentService::class)->isAllotted(auth()->user(), $proposal, \App\Enums\Role::AdministrativeHead))

@section('content')
    <div class="row justify-content-center">
        <div class="col-lg-9">
            @include('partials.alerts')
            @include('partials.esign-issue', ['proposal' => $proposal])
            @include('dpc-proposals.sections._candidate-accounts')

            {{-- Suggestion 9. Stated, not enforced: the proposal keeps the rule that
                 sanctioned it, and whether a superseded rule should block submission
                 is a business question. --}}
            @if ($ruleSuperseded)
                <div class="alert alert-warning d-flex gap-2 align-items-start">
                    @include('partials.icon', ['name' => 'bell', 'size' => 20])
                    <div>
                        <strong class="d-block mb-1">{{ __('dpc.show.rule_superseded_heading') }}</strong>
                        {{ __('dpc.show.rule_superseded') }}
                    </div>
                </div>
            @endif

            {{-- A correction the AO sent to the Department Admin holds the DPC back from
                 the AH (confirmed workflow, 2026-12-16). Shown to the AO only. --}}
            @if ($correctionBlocker !== null && auth()->user()?->can('update', $proposal))
                <div class="alert alert-warning" id="dpc-correction-blocker">
                    {{ $correctionBlocker }}
                    @if ($proposal->preDpcProposal !== null)
                        <a href="{{ route('pre-dpc.show', $proposal->preDpcProposal) }}" class="alert-link ms-1">{{ $proposal->preDpcProposal->pre_dpc_number }}</a>
                    @endif
                </div>
            @endif

            <div class="d-flex justify-content-between align-items-center mb-3">
                <h1 class="h4 mb-0">{{ $proposal->citation() }}</h1>
                <span class="d-flex gap-1">
                    <x-dpc-phase :proposal="$proposal" class="fs-6" />
                    <span class="badge {{ $proposal->status->badgeClass() }} fs-6">{{ $proposal->status->label() }}</span>
                </span>
            </div>

            {{-- What comes next, and for whom (MoM of 12 November 2026, point 1). --}}
            @include('partials.next-step', ['nextStep' => app(\App\Domain\Dpc\Services\DpcNextStep::class)->for($proposal, auth()->user())])

            {{-- The AO marks the DPC Proceeding Complete, and may take it back to correct it
                 until the result (MoM of 12 November 2026). --}}
            @include('dpc-proposals._completion')
            @include('dpc-proposals._recall')

            @if ($proposal->status->value === 'returned' && $proposal->return_remarks)
                <div class="alert alert-warning"><strong>{{ __('ui.returned') }}</strong> {{ $proposal->return_remarks }}</div>
            @endif

            {{-- Why the five sections below are read-only, stated once and in
                 full (UAT, 2026-08-23). The per-section badges say *that* a
                 section is locked; this says *why*, and names what unlocks it.
                 Without it a correct refusal read as a broken upload — which is
                 how the Seniority List upload came to be reported as a defect. --}}
            @if ($proposal->status->lockReason() !== null)
                <div class="alert alert-secondary d-flex gap-2 align-items-start">
                    <span class="badge text-bg-secondary flex-shrink-0">{{ __('ui.locked') }}</span>
                    <div>
                        {{ $proposal->status->lockReason() }}
                        @if ($proposal->status->value === 'submitted' && $isAO)
                            <div class="small text-muted mt-1">
{!! __('dpc.show.submitted_note', [
                                    'at' => $proposal->submitted_at
                                        ? __('ui.on_datetime', ['at' => $proposal->submitted_at->format('d-m-Y H:i')])
                                        : '',
                                ]) !!}
                            </div>
                        @endif
                    </div>
                </div>
            @endif

            {{-- The proposal in tabs (2026-12-15), so the page does not scroll for ever: what
                 to do now, the six sections, the calculation and order, and the history. All
                 four are rendered at once and only shown in turn; public/js/dpc-tabs.js opens
                 the tab holding the next step, an error or the linked element. --}}
            @php($readiness = $proposal->status->isEditable() ? collect($checklist) : collect())
            @php($nextSection = $readiness->first(fn (array $section): bool => ! $section['complete']))
            <ul class="nav nav-tabs mb-3" id="dpc-tabs" role="tablist" aria-label="{{ __('dpc.show.tabs.label') }}">
                <li class="nav-item" role="presentation">
                    <button class="nav-link active" id="dpc-tab-overview-btn" data-bs-toggle="tab" data-bs-target="#dpc-tab-overview" type="button" role="tab" aria-controls="dpc-tab-overview" aria-selected="true">{{ __('dpc.show.tabs.overview') }}</button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" id="dpc-tab-sections-btn" data-bs-toggle="tab" data-bs-target="#dpc-tab-sections" type="button" role="tab" aria-controls="dpc-tab-sections" aria-selected="false">{{ __('dpc.show.tabs.sections') }}
                        @if ($readiness->isNotEmpty())
                            <span class="badge {{ $nextSection === null ? 'text-bg-success' : 'text-bg-warning' }} ms-1" data-sections-done>{{ $readiness->where('complete', true)->count() }}/{{ $readiness->count() }}</span>
                        @endif
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" id="dpc-tab-calculation-btn" data-bs-toggle="tab" data-bs-target="#dpc-tab-calculation" type="button" role="tab" aria-controls="dpc-tab-calculation" aria-selected="false">{{ __('dpc.show.tabs.calculation') }}</button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" id="dpc-tab-history-btn" data-bs-toggle="tab" data-bs-target="#dpc-tab-history" type="button" role="tab" aria-controls="dpc-tab-history" aria-selected="false">{{ __('dpc.show.tabs.history') }}</button>
                </li>
            </ul>

            <div class="tab-content" id="dpc-tab-content">
            <div class="tab-pane fade show active" id="dpc-tab-overview" role="tabpanel" aria-labelledby="dpc-tab-overview-btn" tabindex="0">
            @if ($readiness->isNotEmpty())
                {{-- Final workflow validation (M4 Phase 7): the S14 to S18 sequence must be
                     finished before the AH is asked to review and sign. One row of steps
                     (2026-12-15); a step's detail is on hover, the next one's in full. --}}
                <div class="card border-0 shadow-sm mb-3" id="dpc-readiness">
                    <div class="card-body">
                        <h2 class="h6">{{ __('dpc.show.readiness_for_submission') }}</h2>
                        <ol class="list-unstyled d-flex flex-wrap gap-2 mb-2" id="dpc-readiness-steps">
                            @foreach ($readiness as $section)
                                <li id="checklist-{{ $section['key'] }}" class="dpc-step" data-complete="{{ $section['complete'] ? '1' : '0' }}">
                                    @if (! $section['complete'] && $isAO)
                                        <a href="{{ route($section['route'], $proposal) }}" class="badge rounded-pill text-bg-warning text-decoration-none dpc-step-pill" title="{{ $section['label'] }} ({{ $section['screen'] }}): {{ $section['detail'] }}">! {{ $section['label'] }}</a>
                                    @else
                                        <span class="badge rounded-pill {{ $section['complete'] ? 'text-bg-success' : 'text-bg-warning' }} dpc-step-pill" title="{{ $section['label'] }} ({{ $section['screen'] }}): {{ $section['detail'] }}">{{ $section['complete'] ? '✓' : '!' }} {{ $section['label'] }}</span>
                                    @endif
                                </li>
                            @endforeach
                        </ol>
                        @if ($nextSection !== null)
                            <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap small" id="dpc-readiness-next">
                                <div><strong>{{ __('dpc.show.readiness_next', ['section' => $nextSection['label']]) }}</strong> <span class="text-muted">({{ $nextSection['screen'] }})</span> <span class="text-muted">{{ $nextSection['detail'] }}</span></div>
                                @if ($isAO)
                                    <a href="{{ route($nextSection['route'], $proposal) }}" class="btn btn-outline-primary btn-sm">{{ __('dpc.show.complete') }}</a>
                                @endif
                            </div>
                        @else
                            <div class="small text-success" id="dpc-readiness-next">{{ __('dpc.show.readiness_all_done') }}</div>
                        @endif
                    </div>
                </div>
            @endif

            @if ($proposal->status->value === 'submitted' && $isAH)
                <div class="alert alert-info py-2">
{{ __('dpc.show.awaiting_your_approval') }}
                    <a href="{{ route('dpc-proposals.review', [$proposal, 1]) }}" class="alert-link">{{ __('dpc.show.start_the_section_by_section_review') }}</a>
                </div>
                {{-- Rule 4.4: every document verified before approving, category-wise (2026-11-16). --}}
                <div class="alert {{ app(\App\Domain\Dpc\Services\EmployeeDetailsService::class)->documentsAwaitingHead($proposal) > 0 ? 'alert-warning' : 'alert-success' }} py-2" id="ah-document-verification">
                    <a href="{{ route('dpc-proposals.document-verification', $proposal) }}" class="alert-link">{{ __('dpc.document_verification.open', ['pending' => app(\App\Domain\Dpc\Services\EmployeeDetailsService::class)->documentsAwaitingHead($proposal)]) }}</a>
                </div>
            @endif

            @include('dpc-proposals._next-process')
            @include('dpc-proposals._committee-return')
            {{-- 2026-11-25: the signed result documents, for the department once final. --}}
            @include('proceedings.sitting._result-documents')
            @include('dpc-proposals.sections._candidate-verification')

            {{-- MoM of 16 November 2026, point 9: the AH and every authority after. --}}
            @can('viewRecords', $proposal)
                <div class="mb-3" id="tabulation-link"><a href="{{ route('dpc-proposals.tabulation-chart', $proposal) }}" class="btn btn-outline-primary btn-sm">{{ __('dpc.tabulation.open') }}</a></div>
            @endcan

            <div class="card border-0 shadow-sm mb-3">
                <div class="card-body d-flex flex-wrap gap-2">
                    {{-- Not while a committee return is open: that goes back to the committee (MoM point 3). --}}
                    @if ($proposal->status->isEditable() && $isAO && $proposal->committee_returned_at === null)
                        <a href="{{ route('dpc-proposals.edit', $proposal) }}" class="btn btn-outline-primary btn-sm">{{ __('ui.edit') }}</a>
                        {{-- eSigned by the AO (MoM of 2026-10-29). --}}
                        {{-- Disabled, with the reason, while a correction is open (2026-12-16);
                             the submission refuses it again on the server. --}}
                        @if ($correctionBlocker !== null)
                            <button type="button" class="btn btn-success btn-sm" disabled aria-describedby="dpc-submit-blocked-reason" id="dpc-submit-disabled">{{ __('esign.button.submit') }}</button>
                            <span class="small text-danger align-self-center w-100" id="dpc-submit-blocked-reason">{{ $correctionBlocker }}</span>
                        @else
                            <a href="{{ route('esign.show', ['kind' => 'dpc-submit', 'uuid' => $proposal->uuid]) }}" class="btn btn-success btn-sm" data-esign id="dpc-submit">{{ __('esign.button.submit') }}</a>
                        @endif
                        <form method="POST" action="{{ route('dpc-proposals.cancel', $proposal) }}" data-confirm="{{ __('ui.cancel_this_proposal') }}">@csrf<button class="btn btn-outline-danger btn-sm">{{ __('ui.cancel') }}</button></form>
                    @endif

                    @if ($proposal->status->value === 'submitted' && $isAH)
                        {{-- The Administrative Acceptance first, then the eSign (2026-11-30). --}}
                        @include('dpc-proposals._administrative-acceptance', ['buttonClass' => 'btn btn-success btn-sm'])
                    @endif

                    {{-- The Secretary, CGPSC decides on the review screens (2026-11-14). --}}
                    @can('secretaryApprove', $proposal)
                        <a href="{{ route('dpc-proposals.review', [$proposal, 1]) }}" class="btn btn-primary btn-sm" id="secretary-review">{{ __('dpc.secretary.open') }}</a>
                    @endcan

                    @if ($proposal->status->isTerminal())
                        <span class="text-muted small align-self-center">{{ __('dpc.show.no_further_actions_available_in_this_state') }}</span>
                    @endif
                </div>

                @if ($proposal->status->value === 'submitted' && $isAH)
                    <div class="card-body border-top">
                        <form method="POST" action="{{ route('dpc-proposals.return', $proposal) }}" class="row g-2">
                            @csrf
                            <div class="col-md-9">
                                <input type="text" class="form-control form-control-sm @error('return_remarks') is-invalid @enderror" name="return_remarks" placeholder="{{ __('ui.remarks_required_to_return') }}">
                                @error('return_remarks')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-md-3"><button class="btn btn-outline-warning btn-sm w-100">{{ __('ui.return_for_correction') }}</button></div>
                        </form>
                    </div>
                @endif
            </div>

            </div>

            <div class="tab-pane fade" id="dpc-tab-sections" role="tabpanel" aria-labelledby="dpc-tab-sections-btn" tabindex="0">
            @include('dpc-proposals.sections.post-selection')
            @include('dpc-proposals.sections.committee')
            @include('dpc-proposals.sections.working-officers')
            @include('dpc-proposals.sections.seniority')
            @include('dpc-proposals.sections.evaluation')
            @include('dpc-proposals.sections.verification')

            </div>

            <div class="tab-pane fade" id="dpc-tab-calculation" role="tabpanel" aria-labelledby="dpc-tab-calculation-btn" tabindex="0">
            {{-- Rule 4.3: the promotion order, once the CGPSC has approved the result. --}}
            <div class="card border-0 shadow-sm mb-3" id="section-promotion-order">
                <div class="card-body d-flex justify-content-between align-items-center gap-2 flex-wrap">
                    <div>
                        <h2 class="h6 mb-1">{{ __('dpc.promotion_orders.title') }}</h2>
                        <div class="small text-muted">{{ __('dpc.promotion_orders.section_lead') }}</div>
                    </div>
                    <a class="btn btn-outline-primary btn-sm" href="{{ route('dpc-proposals.promotion-orders.index', $proposal) }}">{{ __('dpc.promotion_orders.open') }}</a>
                </div>
            </div>

            {{-- M5: CALCULATE. The only addition this milestone makes to an M4
                 screen — presentation only, changing no M4 logic. A calculation
                 writes separate immutable evidence and never touches the
                 proposal, so it stays available after submission, which is when
                 the Commission actually needs it. --}}
            {{-- The DPC Committee's alone (2026-11-16): the department and the Secretary do not see it. --}}
            @can('viewCalculation', $proposal)
            <div class="card border-0 shadow-sm mb-3">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div>
                            <h2 class="h6 mb-0">{{ __('dpc.show.eligibility_calculation') }}</h2>
                            <p class="text-muted small mb-0">
                                {{ __('dpc.show.scores_the_evaluation_chart_and_produces_the_mai') }}
                            </p>
                        </div>
                        <div class="d-flex gap-2">
                            <a href="{{ route('dpc-proposals.calculations.index', $proposal) }}" class="btn btn-outline-secondary btn-sm">{{ __('ui.history') }}</a>
                            {{-- The DPC Chairman alone, once every member has agreed (2026-11-18). --}}
                            @if ($proposal->evaluationRows->isNotEmpty() && auth()->user()?->can('calculate', $proposal))
                                <form method="POST" action="{{ route('dpc-proposals.calculate', $proposal) }}">
                                    @csrf<button class="btn btn-primary btn-sm">{{ __('ui.calculate') }}</button>
                                </form>
                            @endif
                        </div>
                    </div>

                    @error('calculate')<div class="alert alert-danger py-2 mt-2 mb-0">{{ $message }}</div>@enderror

                    @if ($proposal->evaluationRows->isEmpty())
                        <p class="text-muted small mb-0 mt-2">
                            {{ __('dpc.show.the_evaluation_chart_is_empty_so_there_is_nothin') }}
                        </p>
                    @endif
                </div>
            </div>
            @endcan
            </div>

            <div class="tab-pane fade" id="dpc-tab-history" role="tabpanel" aria-labelledby="dpc-tab-history-btn" tabindex="0">
            {{-- Transition history --}}
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    {{-- Revision history (change item 18). The DPC Number is the same
                         on every row; what changes is which attempt is being read, and
                         why the previous one came back. Rows are appended and never
                         edited — `DpcProposalRevision` refuses an update to any
                         revision but the current one. --}}
                    <h2 class="h6">{{ __('dpc.show.revision_history') }}</h2>
                    <div class="table-responsive mb-4">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>{{ __('dpc.show.rev') }}</th><th>{{ __('dpc.show.submitted') }}</th><th>{{ __('ui.by') }}</th>
                                    <th>{{ __('dpc.show.returned') }}</th><th>{{ __('ui.by') }}</th><th>{{ __('ui.reason') }}</th><th>{{ __('ui.status') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($proposal->revisions as $revision)
                                    <tr class="{{ $revision->revision_number === $proposal->revision_number ? 'table-active' : '' }}">
                                        <td>{{ $revision->revision_number }}</td>
                                        <td>{{ $revision->submitted_at?->format('d-m-Y H:i') ?? '—' }}</td>
                                        <td>{{ $revision->submitter?->name ?? '—' }}</td>
                                        <td>{{ $revision->returned_at?->format('d-m-Y H:i') ?? '—' }}</td>
                                        <td>{{ $revision->returner?->name ?? '—' }}</td>
                                        <td class="small">
                                            @if ($revision->returnedBySecretary())<span class="badge text-bg-warning" data-returned-by-secretary>{{ __('dpc.secretary.returned_by_secretary') }}</span>@endif
                                            {{ $revision->return_reason ?? '—' }}
                                            @if ($revision->return_document_path)
                                                <div><a href="{{ route('dpc-proposals.revisions.return-document', [$proposal, $revision]) }}" target="_blank" rel="noopener">{{ __('dpc.secretary.document') }}: {{ $revision->return_document_name }}</a></div>
                                            @endif
                                        </td>
                                        <td><span class="badge {{ $revision->status->badgeClass() }}">{{ $revision->status->label() }}</span></td>
                                    </tr>
                                @empty
                                    <tr><td colspan="7" class="text-center text-muted py-3">{{ __('dpc.show.no_revisions_recorded') }}</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    <h2 class="h6">{{ __('ui.workflow_history') }}</h2>
                    <ul class="list-group list-group-flush">
                        @forelse ($transitions as $t)
                            <li class="list-group-item px-0">
                                <span class="badge text-bg-light">{{ $t->event }}</span>
                                {{ $t->from_state }} → {{ $t->to_state }}
                                {!! __('ui.by_actor_on_span', ['actor' => e($t->actor?->name), 'at' => e($t->occurred_at->format('d-m-Y H:i'))]) !!}
                                @if ($t->signature_id){!! __('ui.signed_hash_badge', ['id' => $t->signature_id]) !!}@endif
                                @if ($t->remarks)<div class="small text-muted">{{ $t->remarks }}</div>@endif
                            </li>
                        @empty
                            <li class="list-group-item px-0 text-muted">{{ __('ui.no_transitions_yet') }}</li>
                        @endforelse
                    </ul>
                </div>
            </div>

            </div>
            </div>

            <a href="{{ route('dpc-proposals.index') }}" class="btn btn-link mt-2">{{ __('ui.back_to_list') }}</a>
        </div>
    </div>
@endsection

@push('scripts')
    <script src="@versioned('js/dpc-tabs.js')" defer></script>
@endpush
