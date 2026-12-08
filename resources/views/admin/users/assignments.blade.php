@extends('layouts.admin')

@section('title', __('admin.users.assignments.role_assignments'))

@section('content')
    {{-- Role Assignments (change items 1 and 2). The officer's postings over
         time: one live, any number closed, none ever deleted. Read-only since
         2026-12-08: an officer is posted to no department and is not transferred;
         the AO or AH role comes with an allotment. --}}
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h1 class="h4 mb-0">{{ __('admin.users.assignments.role_assignments') }}</h1>
            <div class="text-muted small">{{ $user->name }} — {{ $user->email ?? $user->mobile }}</div>
        </div>
        <a href="{{ route('admin.users.index') }}" class="btn btn-outline-secondary btn-sm">{{ __('admin.users.assignments.back_to_users') }}</a>
    </div>

    <div class="alert alert-secondary small">
        {{ __('admin.users.assignments.hint_history') }}
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white"><strong>{{ __('admin.users.assignments.assignment_history') }}</strong></div>
        <div class="table-responsive">
            <table class="table table-striped mb-0 align-middle">
                <thead>
                    <tr>
                        <th>{{ __('ui.department') }}</th><th>{{ __('ui.role') }}</th><th>{{ __('ui.effective_from') }}</th><th>{{ __('ui.effective_to') }}</th>
                        <th>{{ __('ui.active') }}</th><th>{{ __('admin.users.assignments.remarks') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($assignments as $assignment)
                        <tr class="{{ $assignment->isActive() ? 'table-success' : '' }}">
                            <td>{{ $assignment->department?->name ?? '—' }}</td>
                            <td>{{ $assignment->role->label() }}</td>
                            <td>{{ $assignment->effective_from->format('d-m-Y') }}</td>
                            <td>{{ $assignment->effective_to?->format('d-m-Y') ?? '—' }}</td>
                            <td>
                                @if ($assignment->isActive())
                                    <span class="badge text-bg-success">{{ __('ui.active') }}</span>
                                @else
                                    <span class="badge text-bg-secondary">{{ __('admin.users.assignments.closed') }}</span>
                                @endif
                            </td>
                            <td class="small text-muted">{{ $assignment->remarks ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="text-center text-muted py-4">
                                {{ __('admin.users.assignments.this_account_holds_no_departmental_posting_if_it') }}
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

@endsection
