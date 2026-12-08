@extends('layouts.admin')

@section('title', __('ui.user_management'))

@section('content')
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h1 class="h4 mb-0">{{ __('admin.users.index.user_management') }}</h1>
        <a href="{{ route('admin.users.create') }}" class="btn btn-success btn-sm">{{ __('admin.users.index.provision_account') }}</a>
    </div>

    <form method="GET" action="{{ route('admin.users.index') }}" class="d-flex gap-2 mb-2" id="user-search">
        <input type="search" name="q" value="{{ $search }}" class="form-control form-control-sm" style="max-width: 22rem" placeholder="{{ __('admin.users.index.search') }}" aria-label="{{ __('admin.users.index.search') }}">
        <button class="btn btn-outline-primary btn-sm">{{ __('ui.search') }}</button>
    </form>

    <div class="card border-0 shadow-sm">
        <div class="table-responsive">
            <table class="table table-striped mb-0 align-middle">
                <thead>
                    <tr><th>{{ __('ui.name') }}</th><th>{{ __('ui.email') }}</th><th>{{ __('ui.mobile') }}</th><th>{{ __('ui.role') }}</th><th>{{ __('ui.department') }}</th><th>{{ __('ui.status') }}</th><th class="text-end">{{ __('ui.actions') }}</th></tr>
                </thead>
                <tbody>
                    @forelse ($users as $user)
                        @php($role = $user->getRoleNames()->first())
                        <tr>
                            <td>{{ $user->name }}</td>
                            <td>{{ $user->email ?? '—' }}</td>
                            <td>{{ $user->mobile ?? '—' }}</td>
                            <td>@foreach ($user->getRoleNames() as $r)<span class="badge text-bg-secondary">{{ $r }}</span> @endforeach</td>
                            {{-- Read off the live assignment since change item 2: the
                                 officer's department is a dated posting, not a column. --}}
                            <td>
                                {{ $user->department?->name ?? '—' }}
                                @if ($user->activeAssignment !== null)
                                    {!! __('admin.users.index.since', ['date' => e($user->activeAssignment->effective_from->format('d-m-Y'))]) !!}
                                @endif
                            </td>
                            <td>
                                @if ($user->is_active)
                                    <span class="badge text-bg-success">{{ __('ui.active') }}</span>
                                @else
                                    <span class="badge text-bg-warning">{{ __('ui.inactive') }}</span>
                                @endif
                            </td>
                            {{-- Icon buttons (2026-11-21): five worded buttons made the table wider than
                                 the screen, and the sideways scroll got in the way of copying a name or an
                                 e-mail. Each keeps its words as its accessible name and its tooltip. --}}
                            <td class="text-end text-nowrap">
                                <div class="d-inline-flex gap-1">
                                @if ($role === null || in_array($role, [...\App\Enums\Role::provisionableValues(), \App\Enums\Role::DepartmentAdmin->value, \App\Enums\Role::AuthorizedOfficer->value, \App\Enums\Role::AdministrativeHead->value], true))
                                    <a href="{{ route('admin.users.edit', $user) }}" class="btn btn-outline-primary btn-sm" title="{{ __('ui.edit') }}" aria-label="{{ __('ui.edit') }}: {{ $user->name }}" data-user-action="edit">@include('partials.icon', ['name' => 'pencil', 'size' => 16])</a>
                                @endif
                                <a href="{{ route('admin.users.assignments.index', $user) }}" class="btn btn-outline-info btn-sm" title="{{ __('admin.users.index.assignments') }}" aria-label="{{ __('admin.users.index.assignments') }}: {{ $user->name }}" data-user-action="assignments">@include('partials.icon', ['name' => 'building', 'size' => 16])</a>
                                <a href="{{ route('admin.users.identity', $user) }}" class="btn btn-outline-secondary btn-sm" title="{{ __('identity.field_status') }}" aria-label="{{ __('identity.field_status') }}: {{ $user->name }}" data-user-action="identity">@include('partials.icon', ['name' => 'id-card', 'size' => 16])</a>
                                {{-- The Administrator is never deactivated (2026-11-03). --}}
                                @unless ($user->is_active && $user->hasRole(\App\Enums\Role::Admin->value))
                                    {{-- One-line form: a block php here is swallowed by the one-line php above it. --}}
                                    @php($toggle = $user->is_active ? __('ui.screen.deactivate') : __('ui.screen.activate'))
                                    <form method="POST" action="{{ route('admin.users.toggle-active', $user) }}" class="d-inline">
                                        @csrf
                                        <button @class(['btn btn-sm', 'btn-outline-danger' => $user->is_active, 'btn-outline-success' => ! $user->is_active]) title="{{ $toggle }}" aria-label="{{ $toggle }}: {{ $user->name }}" data-user-action="toggle-active">@include('partials.icon', ['name' => 'power', 'size' => 16])</button>
                                    </form>
                                @endunless
                                <form method="POST" action="{{ route('admin.users.reset-password', $user) }}" class="d-inline"
                                      data-confirm="{{ __('admin.users.index.issue_a_new_temporary_password') }}">
                                    @csrf
                                    <button class="btn btn-outline-warning btn-sm" title="{{ __('admin.users.index.reset_password') }}" aria-label="{{ __('admin.users.index.reset_password') }}: {{ $user->name }}" data-user-action="reset-password">@include('partials.icon', ['name' => 'key', 'size' => 16])</button>
                                </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-center text-muted py-4">{{ __('admin.users.index.no_users_yet') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="mt-3">{{ $users->links() }}</div>
@endsection
