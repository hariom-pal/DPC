@extends('layouts.app')

@section('title', __('ui.dashboard.title').' — '.__('messages.app_name'))

@section('content')
    @include('partials.alerts')

    <div class="page-head d-flex flex-wrap justify-content-between align-items-end gap-3">
        <div>
            <h1>{{ __('ui.dashboard.welcome', ['name' => $user->name]) }}</h1>
            <p>{{ $user->designation?->name ?? __('ui.layouts.app.e_dpc_portal') }}</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            @foreach ($user->getRoleNames() as $role)
                <span class="badge text-bg-primary text-uppercase">{{ str_replace('_', ' ', $role) }}</span>
            @endforeach
        </div>
    </div>

    {{-- One officer, AO on one proposal and AH on another (2026-12-15): switch here
         without logging out, through the same acting-as switch as the header. What
         each role reaches is still decided per proposal by its allotment. --}}
    @if (in_array(\App\Enums\Role::AuthorizedOfficer, $user->grantedRoles(), true) && in_array(\App\Enums\Role::AdministrativeHead, $user->grantedRoles(), true))
        <div class="d-flex flex-wrap align-items-center gap-2 mb-3" id="dashboard-role-switch">
            <span class="small text-muted">{{ __('ui.acting_as', ['role' => $user->activeRole()?->label() ?? '—']) }}</span>
            @foreach ([\App\Enums\Role::AuthorizedOfficer, \App\Enums\Role::AdministrativeHead] as $option)
                <form method="POST" action="{{ route('acting-as') }}" class="m-0" data-no-busy>
                    @csrf
                    <input type="hidden" name="role" value="{{ $option->value }}">
                    <button type="submit" class="btn btn-sm {{ $user->activeRole() === $option ? 'btn-primary' : 'btn-outline-primary' }}" data-login-as="{{ $option->value }}" @disabled($user->activeRole() === $option)>
                        {{ __('ui.login_as', ['role' => $option === \App\Enums\Role::AuthorizedOfficer ? 'AO' : 'AH']) }}
                    </button>
                </form>
            @endforeach
        </div>
    @endif

    {{-- A Pre-DPC sent to this AO, highlighted at the top (2026-12-15), read from the
         send itself; NEW until this AO opens it (2026-12-16, NewItemTracker). --}}
    @php
        $receivedPreDpc = array_values(array_filter($pendingPreDpc, fn (array $entry): bool => $entry['proposal']->status->value === 'submitted'));
    @endphp
    @if ($receivedPreDpc !== [])
        <div class="card border-success border-2 shadow-sm mb-3" id="pre-dpc-received">
            <div class="card-body">
                <h2 class="h6 mb-2 text-success">{{ __('predpc.received.title') }}</h2>
                <ul class="list-group list-group-flush">
                    @foreach ($receivedPreDpc as $entry)
                        <li class="list-group-item px-0 d-flex flex-wrap justify-content-between gap-2" data-received-pre-dpc="{{ $entry['proposal']->uuid }}">
                            <div>
                                @if (app(\App\Domain\Notification\Services\NewItemTracker::class)->isNew(auth()->user(), $entry['proposal']))
                                    <span class="badge text-bg-warning" data-new-badge>{{ __('ui.partials.notification_bell.new') }}</span>
                                @endif
                                <span class="fw-semibold">{{ __('predpc.received.activity') }}</span> —
                                <a href="{{ route('pre-dpc.show', $entry['proposal']) }}" class="fw-semibold">{{ $entry['proposal']->pre_dpc_number }}</a>
                                · {{ $entry['proposal']->promotionToPost?->name ?? '—' }} · {{ $entry['proposal']->dpc_year ?? '—' }}
                            </div>
                            <div class="small text-muted">{{ $entry['proposal']->submitted_at?->format('d-m-Y H:i') }}</div>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    @endif

    {{-- MoM of 16 November 2026, point 8: what is with this user now, with its
         deadline, and this user's DPCs waiting on somebody else. --}}
    {{-- The Pre-DPC and its Vacancy Management record: one task, one eSign (2026-11-19). --}}
    @if ($pendingPreDpc !== [])
        <div class="card border-0 shadow-sm mb-3" id="pending-pre-dpc">
            <div class="card-body">
                <h2 class="h6 mb-1">{{ __('predpc.pending.title') }}</h2>
                <p class="small text-muted mb-2">{{ __('predpc.pending.lead') }}</p>
                <ul class="list-group list-group-flush">
                    @foreach ($pendingPreDpc as $entry)
                        <li class="list-group-item px-0 d-flex flex-wrap justify-content-between gap-2" data-pending-pre-dpc="{{ $entry['proposal']->uuid }}">
                            <div>
                                <a href="{{ route('pre-dpc.show', $entry['proposal']) }}" class="fw-semibold">{{ $entry['proposal']->pre_dpc_number }}</a>
                                · {{ $entry['proposal']->promotionToPost?->name ?? '—' }} · {{ $entry['proposal']->dpc_year ?? '—' }}
                                <div class="small">{{ $entry['task'] }}</div>
                            </div>
                            <div class="small text-end">
                                {{ __('predpc.pending.vacancy') }}:
                                <span class="badge {{ $entry['vacancy'] === null ? 'text-bg-danger' : ($entry['vacancy']->status->value === 'finalized' ? 'text-bg-success' : ($entry['vacancy']->status->value === 'pending_approval' ? 'text-bg-info' : 'text-bg-warning')) }}" data-pending-vacancy="{{ $entry['vacancy']?->status->value ?? 'none' }}">{{ $entry['vacancy']?->status->label() ?? __('predpc.pending.vacancy_none') }}</span>
                            </div>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    @endif

    {{-- The candidates' grievances waiting on this AH or AO, on their own (2026-11-24). --}}
    @if ($grievancesWaiting !== [])
        <div class="card border-0 shadow-sm mb-3 border-start border-warning border-4" id="grievances-waiting">
            <div class="card-body">
                <h2 class="h6 mb-1">{{ __('candidate.grievance.dashboard.title') }}</h2>
                <p class="small text-muted mb-2">{{ __('candidate.grievance.dashboard.lead') }}</p>
                <ul class="list-group list-group-flush">
                    @foreach ($grievancesWaiting as $entry)
                        <li class="list-group-item px-0 d-flex flex-wrap justify-content-between align-items-center gap-2" data-grievances-waiting="{{ $entry['proposal']->uuid }}">
                            <div>
                                <span class="fw-semibold">{{ $entry['proposal']->citation() }}</span>
                                <div class="small">
                                    @if ($entry['ah'])
                                        @if ($entry['to_decide'] > 0)<span class="badge text-bg-warning" data-to-decide>{{ __('candidate.grievance.dashboard.to_decide', ['count' => $entry['to_decide']]) }}</span>@endif
                                        @if ($entry['to_approve'] > 0)<span class="badge text-bg-primary" data-to-approve>{{ __('candidate.grievance.dashboard.to_approve', ['count' => $entry['to_approve']]) }}</span>@endif
                                        @if ($entry['with_ao'] > 0)<span class="badge text-bg-light border">{{ __('candidate.grievance.dashboard.with_ao', ['count' => $entry['with_ao']]) }}</span>@endif
                                    @endif
                                    @if ($entry['ao'] && $entry['to_correct'] > 0)<span class="badge text-bg-warning" data-to-correct>{{ __('candidate.grievance.dashboard.to_correct', ['count' => $entry['to_correct']]) }}</span>@endif
                                </div>
                            </div>
                            <a class="btn btn-sm btn-primary" href="{{ route('dpc-proposals.grievances.index', $entry['proposal']) }}">{{ __('candidate.grievance.dashboard.open') }}</a>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    @endif

    {{-- The CGPSC Chairman: Pending for Allotment / Allotted (MoM of 27 November 2026, point 6). --}}
    @if ($chairmanBoard !== null)
        @include('cgpsc._chairman-board', ['board' => $chairmanBoard])
    @endif

    @include('partials.pending-dpcs', ['entries' => $pendingWith, 'id' => 'pending-with-you', 'title' => __('dpc.stage.pending_with_you'), 'lead' => __('dpc.stage.pending_with_you_lead'), 'mine' => true])
    @include('partials.pending-dpcs', ['entries' => $pendingAt, 'id' => 'pending-at-me', 'title' => __('dpc.stage.pending_at_me'), 'lead' => __('dpc.stage.pending_at_me_lead'), 'mine' => false])

    {{-- What is waiting, by role. Counts only; every card links to the screen
         that governs the work. --}}
    @foreach ($summaries as $group)
        <div class="mb-3 mb-lg-4">
            @include('partials.summary-cards', ['group' => $group])
        </div>
    @endforeach

    <div class="row g-3 g-lg-4">
        {{-- Identity card --}}
        <div class="col-lg-4">
            <div class="gov-card p-4 h-100">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <div class="gov-icon lg">@include('partials.icon', ['name' => 'roles', 'size' => 26])</div>
                    <div>
                        <h2 class="h6 mb-0">{{ $user->name }}</h2>
                        <div class="small text-body-secondary">{{ $user->designation?->name ?? '—' }}</div>
                    </div>
                </div>
                <dl class="row small mb-0">
                    @if ($user->department)
                        <dt class="col-5 text-body-secondary fw-normal">{{ __('ui.department') }}</dt>
                        <dd class="col-7 fw-semibold">{{ $user->department->name }}</dd>
                    @endif
                    <dt class="col-5 text-body-secondary fw-normal">{{ __('ui.mobile') }}</dt>
                    <dd class="col-7 fw-semibold">{{ $user->mobile ?? '—' }}</dd>
                    <dt class="col-5 text-body-secondary fw-normal">{{ __('ui.email') }}</dt>
                    <dd class="col-7 fw-semibold text-break">{{ $user->email ?? '—' }}</dd>
                </dl>
            </div>
        </div>

        {{-- Actions available to this user, by role --}}
        <div class="col-lg-8">
            <div class="gov-card p-4 h-100">
                <h2 class="h6 mb-1">{{ __('ui.dashboard.your_workspace') }}</h2>
                <p class="small text-body-secondary mb-3">{{ __('ui.dashboard.only_the_areas_your_role_permits_are_shown') }}</p>

                @php
                    /*
                     * Tiles are per role, and the wording is per role too: the
                     * same screen is a different job to a Chairman and to a
                     * Member, and a tile that promises an action the reader
                     * cannot take is the problem this list exists to avoid.
                     */
                    $isAO = $user->hasRole(\App\Enums\Role::AuthorizedOfficer->value);
                    $isAH = $user->hasRole(\App\Enums\Role::AdministrativeHead->value);
                    $isChairman = $user->hasRole(\App\Enums\Role::Chairman->value);
                    $isMember = $user->hasRole(\App\Enums\Role::Member->value);

                    $tiles = [];

                    // Department Admin (2026-10-28): the department's posts and its DPCs,
                    // in the order of the menu (2026-11-05): Post Mapping, Create New
                    // Pre-DPC, then the three lists.
                    if ($user->hasRole(\App\Enums\Role::DepartmentAdmin->value)) {
                        $tiles[] = ['workflow', __('ui.layouts.admin.nav.department_posts'), __('allotments.posts_tile'), route('department.posts.index')];
                        $tiles[] = ['paperless', __('allotments.open'), __('allotments.open_lead'), route('department.allotments.pre-dpc.create')];
                        $tiles[] = ['workflow', __('allotments.list.pre-dpc.title'), __('allotments.list.pre-dpc.lead'), route('department.allotments.index', ['view' => 'pre-dpc'])];
                        $tiles[] = ['workflow', __('allotments.list.running.title'), __('allotments.list.running.lead'), route('department.allotments.index')];
                        $tiles[] = ['workflow', __('allotments.list.closed.title'), __('allotments.list.closed.lead'), route('department.allotments.index', ['view' => 'closed'])];
                    }

                    if ($isAO || $isAH) {
                        // The Administrative Head has no Pre-DPC access (2026-12-16).
                        if ($isAO) {
                            $tiles[] = ['paperless', __('ui.dashboard.tiles.pre_dpc.title'),
                                __('ui.dashboard.tiles.pre_dpc.authorized_officer'),
                                route('pre-dpc.index')];
                        }
                        $tiles[] = ['workflow', __('ui.dashboard.tiles.dpc.title'),
                            $isAO
                                ? __('ui.dashboard.tiles.dpc.authorized_officer')
                                : __('ui.dashboard.tiles.dpc.administrative_head'),
                            route('dpc-proposals.index')];
                        $tiles[] = ['circulate', __('ui.dashboard.tiles.circulation.title'),
                            __('ui.dashboard.tiles.circulation.text'), route('dpc-circulations.index')];
                        // M11. The three upload templates. Reached from here
                        // rather than from the upload screens themselves, which
                        // are M4's and frozen — see ImportTemplateController.
                        $tiles[] = ['folder', __('ui.dashboard.tiles.templates.title'),
                            __('ui.dashboard.tiles.templates.text'), route('dpc-import-templates.index')];
                    }

                    /*
                     * Allotment is the Chairman's alone (PPT S28, DpcAllotmentPolicy::allot).
                     * A Member reaches the DPCs allotted to *them* through
                     * Schedules, so the tile would only have led them to a
                     * screen whose one action is hidden from them.
                     */
                    if ($isChairman) {
                        $tiles[] = ['workflow', __('ui.dashboard.tiles.allotments.title'),
                            __('ui.dashboard.tiles.allotments.text'), route('cgpsc.allotments.index')];
                    }

                    if ($isChairman || $isMember) {
                        $tiles[] = ['flow-check', __('ui.dashboard.tiles.schedules.title'),
                            $isMember && ! $isChairman
                                ? __('ui.dashboard.tiles.schedules.member')
                                : __('ui.dashboard.tiles.schedules.chairman'),
                            route('cgpsc.schedules.index')];
                        $tiles[] = ['audit', __('ui.dashboard.tiles.proceedings.title'),
                            $isMember && ! $isChairman
                                ? __('ui.dashboard.tiles.proceedings.member')
                                : __('ui.dashboard.tiles.proceedings.chairman'),
                            route('cgpsc.proceedings.index')];
                        $tiles[] = ['circulate', __('ui.dashboard.tiles.circulations.title'),
                            __('ui.dashboard.tiles.circulations.text'), route('cgpsc.circulations.index')];
                    }

                    /*
                     | The sitting, for anybody seated on a DPC committee (business
                     | instruction, 2026-09-07).
                     |
                     | Keyed on the **seat**, not on a role: a committee member holds
                     | none, which is why every other tile above is invisible to
                     | them and why this screen exists at all. Without this tile they
                     | would sign in successfully and find an empty workspace.
                     */
                    if (app(\App\Domain\Proceeding\Services\CommitteeSittingService::class)->sittingsFor($user)->isNotEmpty()) {
                        $tiles[] = ['audit', __('proceeding.sitting.title'),
                            __('proceeding.sitting.lead'), route('sitting.index')];
                    }

                    if ($user->hasRole(\App\Enums\Role::Admin->value)) {
                        $tiles[] = ['admin', __('ui.dashboard.tiles.administration.title'),
                            __('ui.dashboard.tiles.administration.text'), route('admin.dashboard')];
                    }
                @endphp

                @if ($tiles === [])
                    @include('partials.empty-state', [
                        'title' => __('ui.dashboard.no_workspace.title'),
                        'text' => __('ui.dashboard.no_workspace.text'),
                        'icon' => 'help',
                    ])
                @else
                    <div class="row g-3">
                        @foreach ($tiles as [$icon, $title, $text, $href])
                            <div class="col-sm-6">
                                <a href="{{ $href }}" class="gov-card p-3 h-100">
                                    <div class="d-flex align-items-start gap-3">
                                        <span class="gov-icon flex-shrink-0">
                                            @include('partials.icon', ['name' => $icon, 'size' => 20])
                                        </span>
                                        <span>
                                            <strong class="d-block small">{{ $title }}</strong>
                                            <span class="small text-body-secondary">{{ $text }}</span>
                                        </span>
                                    </div>
                                </a>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>
    </div>
@endsection
