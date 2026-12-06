<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#0b4f9e">
    <title>@yield('title', __('messages.app_name'))</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}">
    <link rel="stylesheet" href="{{ asset('vendor/bootstrap/css/bootstrap.min.css') }}">
    <link rel="stylesheet" href="@versioned('css/portal.css')">
    @stack('styles')
</head>
<body class="d-flex flex-column min-vh-100">
<a class="skip-link" href="#main">{{ __('ui.skip_to_main_content') }}</a>

<header class="sticky-header">
    <nav class="app-shell-header navbar navbar-expand-lg navbar-dark shadow-sm" aria-label="{{ __('ui.main_navigation') }}">
        <div class="container">
            <a class="navbar-brand d-flex align-items-center gap-2" href="{{ route('home') }}">
                @include('partials.logo', [
                    'which' => 'cgpsc', 'class' => 'bg-white rounded-circle p-1',
                    'style' => 'height:34px', 'alt' => '',
                ])
                <span class="d-flex flex-column lh-sm">
                    <span class="fw-semibold">{{ __('ui.layouts.app.e_dpc_portal') }}</span>
                    <span class="small fw-normal" style="font-size:.72rem;opacity:.85">
                        {{ __('ui.chhattisgarh_public_service_commission') }}
                    </span>
                </span>
            </a>

            <button class="navbar-toggler" type="button" data-bs-toggle="collapse"
                    data-bs-target="#appNav" aria-controls="appNav" aria-expanded="false"
                    aria-label="{{ __('ui.toggle_navigation') }}">
                <span class="navbar-toggler-icon"></span>
            </button>

            <div class="collapse navbar-collapse" id="appNav">
                <div class="ms-auto d-flex flex-wrap align-items-lg-center gap-2 py-2 py-lg-0">
                    @auth
                        {{-- My Profile, for everyone (2026-11-03). --}}
                        <a class="nav-user d-none d-md-inline me-1 text-white text-decoration-none" href="{{ route('account.show') }}" title="{{ __('profile.account.link') }}">
                            {{ auth()->user()->name }}
                        </a>
                        <a class="btn btn-sm btn-outline-light d-md-none" href="{{ route('account.show') }}">{{ __('profile.account.link') }}</a>
                        {{-- M11. Reaches every authenticated screen from here,
                             including the frozen ones. --}}
                        @include('partials.notification-bell')
                        <a class="btn btn-sm btn-outline-light" href="{{ route('dashboard') }}">{{ __('ui.dashboard_link') }}</a>
                        @if (app(\App\Domain\UserManagement\Services\DepartmentUserAuthority::class)->isDepartmentAdmin(auth()->user()))
                            {{-- The Department Admin's menu, in the order the business set
                                 (2026-11-04): Post Mapping, Create New Pre-DPC, User
                                 Management, then the three lists — one DPC menu since
                                 2026-11-13, so the header stays compact. Post Mapping is
                                 the department's own setup, not a DPC, so it stays its own
                                 button ahead of the menu (2026-11-13). --}}
                            @php
                                $dpcMenu = [
                                    ['create-pre-dpc', route('department.allotments.pre-dpc.create'), __('allotments.open'), request()->routeIs('department.allotments.pre-dpc.create')],
                                    ['users', route('department.users.index'), __('department.users.title'), request()->routeIs('department.users.*')],
                                    ['additional-charge', route('department.assignment-requests.index'), __('assignments.charge_title'), request()->routeIs('department.assignment-requests.*')],
                                    null,
                                    ['pre-dpc', route('department.allotments.index', ['view' => 'pre-dpc']), __('allotments.list.pre-dpc.title'), request()->routeIs('department.allotments.index') && request('view') === 'pre-dpc'],
                                    ['running', route('department.allotments.index'), __('allotments.list.running.title'), request()->routeIs('department.allotments.index') && ! in_array(request('view'), ['pre-dpc', 'closed'], true)],
                                    ['closed', route('department.allotments.index', ['view' => 'closed']), __('allotments.list.closed.title'), request()->routeIs('department.allotments.index') && request('view') === 'closed'],
                                ];
                            @endphp
                            <a class="btn btn-sm {{ request()->routeIs('department.posts.*') ? 'btn-light' : 'btn-outline-light' }}" href="{{ route('department.posts.index') }}" data-menu="post-mapping" @if (request()->routeIs('department.posts.*')) aria-current="page" @endif>{{ __('ui.layouts.admin.nav.department_posts') }}</a>
                            <div class="dropdown" id="dpc-menu">
                                <button class="btn btn-sm btn-outline-light dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">{{ __('ui.layouts.app.dpc_menu') }}</button>
                                <ul class="dropdown-menu dropdown-menu-end">
                                    @foreach ($dpcMenu as $item)
                                        @if ($item === null)
                                            <li><hr class="dropdown-divider"></li>
                                        @else
                                            <li><a class="dropdown-item {{ $item[3] ? 'active' : '' }}" href="{{ $item[1] }}" data-menu="{{ $item[0] }}" @if ($item[3]) aria-current="page" @endif>{{ $item[2] }}</a></li>
                                        @endif
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                        {{-- Department Post Mapping (UAT, 2026-11-02): the AO maps, the AH reads. --}}
                        @if (auth()->user()->hasAnyRole([\App\Enums\Role::AuthorizedOfficer->value, \App\Enums\Role::AdministrativeHead->value]))
                            <a class="btn btn-sm btn-outline-light" href="{{ route('post-mapping.index') }}">{{ __('ui.layouts.admin.nav.department_posts') }}</a>
                        @endif
                        {{-- The AH's candidate grievances (2026-11-22). --}}
                        @if (auth()->user()->hasRole(\App\Enums\Role::AdministrativeHead->value))
                            <a class="btn btn-sm {{ request()->routeIs('grievances.queue') ? 'btn-light' : 'btn-outline-light' }}" href="{{ route('grievances.queue') }}" data-menu="grievances">{{ __('candidate.grievance.review.nav') }}</a>
                        @endif
                        {{-- The AO's grievance corrections (2026-11-24). --}}
                        @if (auth()->user()->hasRole(\App\Enums\Role::AuthorizedOfficer->value))
                            <a class="btn btn-sm {{ request()->routeIs('grievances.corrections') ? 'btn-light' : 'btn-outline-light' }}" href="{{ route('grievances.corrections') }}" data-menu="grievance-corrections">{{ __('candidate.grievance.ao.nav') }}</a>
                        @endif
                        {{-- The Secretary, CGPSC's queue (2026-11-14). --}}
                        @if (auth()->user()->hasRole(\App\Enums\Role::Secretary->value))
                            <a class="btn btn-sm {{ request()->routeIs('secretary.*') ? 'btn-light' : 'btn-outline-light' }}" href="{{ route('secretary.index') }}" data-menu="secretary">{{ __('dpc.secretary.nav') }}</a>
                        @endif
                        {{-- M11. Every role has a reports screen; it scopes itself. --}}
                        <a class="btn btn-sm btn-outline-light d-none d-lg-inline" href="{{ route('reports.index') }}">{{ __('ui.reports') }}</a>

                        {{-- Item 9 (2026-08-26): one account, several roles, and the
                             one it is acting as gates the session.

                             Shown only when there is a choice to make. An account
                             with one role has nothing to switch to, and a control
                             offering its own single option reads as a fault. --}}
                        @php
                            $actingAs = auth()->user()->activeRole();
                            $mayActAs = auth()->user()->grantedRoles();
                        @endphp
                        @if (count($mayActAs) > 1)
                            <div class="dropdown m-0">
                                <button class="btn btn-sm btn-accent dropdown-toggle" type="button"
                                        data-bs-toggle="dropdown" aria-expanded="false">
                                    {{ __('ui.acting_as', ['role' => $actingAs?->label() ?? '—']) }}
                                </button>
                                <ul class="dropdown-menu dropdown-menu-end">
                                    @foreach ($mayActAs as $option)
                                        <li>
                                            <form method="POST" action="{{ route('acting-as') }}" class="m-0" data-no-busy>
                                                @csrf
                                                <input type="hidden" name="role" value="{{ $option->value }}">
                                                <button type="submit"
                                                        class="dropdown-item {{ $option === $actingAs ? 'active' : '' }}"
                                                        @disabled($option === $actingAs)>
                                                    {{ $option->label() }}
                                                </button>
                                            </form>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        {{-- Department switcher (Phase 6, 2026-10-27): only for an officer with
                             more than one current assignment. --}}
                        @php($assignmentsHeld = app(\App\Domain\UserManagement\Services\ActingAssignmentService::class)->current(auth()->user()))
                        @if ($assignmentsHeld->count() > 1)
                            <div class="dropdown" id="department-switcher">
                                <button class="btn btn-sm btn-outline-light dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                    {{ auth()->user()->department?->code ?? __('assignments.switch') }}
                                </button>
                                <ul class="dropdown-menu dropdown-menu-end">
                                    @foreach ($assignmentsHeld as $held)
                                        <li>
                                            <form method="POST" action="{{ route('acting-department') }}" class="m-0" data-no-busy>
                                                @csrf
                                                <input type="hidden" name="assignment_id" value="{{ $held->id }}">
                                                <button type="submit" class="dropdown-item {{ auth()->user()->activeAssignment?->id === $held->id ? 'active' : '' }}">
                                                    {{ $held->department?->name }} — {{ $held->role->label() }}@if ($held->isAdditionalCharge()) ({{ __('assignments.additional_charge') }})@endif
                                                </button>
                                            </form>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        <form method="POST" action="{{ route('logout') }}" class="m-0" data-no-busy>
                            @csrf
                            <button type="submit" class="btn btn-sm btn-outline-light">{{ __('ui.logout') }}</button>
                        </form>
                    @else
                        <a class="btn btn-sm btn-outline-light" href="{{ route('login') }}">{{ __('ui.login') }}</a>
                    @endauth

                    <span class="vr text-white-50 d-none d-lg-inline mx-1"></span>

                    <span class="d-flex gap-1">
                        <a class="btn btn-sm {{ app()->getLocale() === 'en' ? 'btn-light' : 'btn-outline-light' }}"
                           href="{{ route('lang.switch', 'en') }}">EN</a>
                        <a class="btn btn-sm {{ app()->getLocale() === 'hi' ? 'btn-light' : 'btn-outline-light' }}"
                           href="{{ route('lang.switch', 'hi') }}">हिंदी</a>
                    </span>
                </div>
            </div>
        </div>
    </nav>
</header>

<main id="main" class="@yield('main-container', 'container') py-4 flex-grow-1">
    {{-- Architect Directive 3 (M8): "THIS IS A REVIEW DPC" throughout the
         Review workflow. Driven by a view composer rather than by editing
         each screen, because the M4 proposal views are frozen. --}}
    @includeWhen(($isReviewDpc ?? false), 'partials.review-banner')
    @yield('content')
</main>

<footer class="gov-footer-bottom py-3 mt-auto">
    <div class="container d-flex flex-wrap justify-content-between gap-2">
        {!! __('ui.layouts.app.copyright', ['year' => now()->year]) !!}
        {!! __('ui.layouts.app.version', ['number' => e(config('dpc.application.version', '1.0'))]) !!}
    </div>
</footer>

<script src="{{ asset('vendor/bootstrap/js/bootstrap.bundle.min.js') }}"></script>
<script src="@versioned('js/portal.js')" defer></script>
{{-- Searchable dropdowns: every single-choice select, on every shell (2026-10-26;
     opt out with data-searchable="off"). A progressive enhancement over the
     native select, which stays the field that submits. --}}
<script src="@versioned('js/searchable-select.js')" defer></script>
<script src="@versioned('js/multiselect-dropdown.js')" defer></script>
<script src="@versioned('js/table-hscroll.js')" defer></script>
<script src="@versioned('js/date-input.js')" defer></script>
<script src="@versioned('js/forms/whole-number.js')" defer></script>
{{-- A mandatory field left empty says so at once (CGPSC correction list, item 13). --}}
<script src="@versioned('js/required-fields.js')" defer></script>
{{-- An Employee Code is digits only (CGPSC correction list, item 7). --}}
<script src="@versioned('js/employee-code.js')" defer></script>
{{-- The pop-up after an action that names its next step (MoM of 12 November 2026). --}}
@if (session('next_step'))
    @include('partials.next-step-modal', ['message' => session('status'), 'next' => session('next_step')])
@endif
<script src="@versioned('js/next-step.js')" defer></script>
{{-- Saved entries read-only until Edit (MoM of 12 November 2026, point 10). --}}
<script src="@versioned('js/saved-lock.js')" defer></script>
@include('partials.chatbot')
@stack('scripts')
</body>
</html>
