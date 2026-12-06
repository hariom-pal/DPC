{{-- One AO / AH in more than one department (CGPSC correction list, item 2, 2026-12-06):
     the Department Admin asks for additional charge here, with the order; the CGPSC
     Admin approves. The rules are AssignmentRequestService's. --}}
@extends('layouts.app')
@section('title', __('assignments.charge_title'))
@section('content')
    <div class="mb-3">
        <h1 class="h4 mb-1">{{ __('assignments.charge_title') }}</h1>
        <p class="text-muted small mb-0">{{ __('assignments.charge_lead') }}</p>
    </div>

    @include('partials.alerts')
    @error('request')<div class="alert alert-danger">{{ $message }}</div>@enderror

    <div class="card border-0 shadow-sm mb-3">
        <div class="card-body">
            <h2 class="h6 mb-3">{{ __('assignments.charge_new') }}</h2>
            <form method="POST" action="{{ route('department.assignment-requests.store') }}" enctype="multipart/form-data" class="row g-2" id="additional-charge-form">
                @csrf
                <div class="col-md-6">
                    <label class="form-label small" for="ac-officer">{{ __('assignments.charge_officer') }} <span class="text-danger">*</span></label>
                    <input class="form-control form-control-sm @error('officer') is-invalid @enderror" id="ac-officer" name="officer" value="{{ old('officer') }}" maxlength="255" required>
                    @error('officer')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label class="form-label small" for="ac-role">{{ __('assignments.field.role') }} <span class="text-danger">*</span></label>
                    <select class="form-select form-select-sm @error('role') is-invalid @enderror" id="ac-role" name="role" required data-searchable="off">
                        <option value="">—</option>
                        @foreach ($roles as $role)
                            <option value="{{ $role->value }}" @selected(old('role') === $role->value)>{{ $role->label() }}</option>
                        @endforeach
                    </select>
                    @error('role')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-4">
                    <label class="form-label small" for="ac-order-number">{{ __('assignments.field.order_number') }} <span class="text-danger">*</span></label>
                    <input class="form-control form-control-sm @error('order_number') is-invalid @enderror" id="ac-order-number" name="order_number" value="{{ old('order_number') }}" maxlength="100" required>
                    @error('order_number')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-4">
                    <label class="form-label small" for="ac-order-date">{{ __('assignments.field.order_date') }} <span class="text-danger">*</span></label>
                    <input type="date" class="form-control form-control-sm @error('order_date') is-invalid @enderror" id="ac-order-date" name="order_date" value="{{ old('order_date') }}" max="{{ today()->toDateString() }}" required>
                    @error('order_date')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-4">
                    <label class="form-label small" for="ac-order">{{ __('assignments.field.order') }} <span class="text-danger">*</span></label>
                    <input type="file" class="form-control form-control-sm @error('order') is-invalid @enderror" id="ac-order" name="order" accept="application/pdf,.pdf" required>
                    @error('order')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-4">
                    <label class="form-label small" for="ac-from">{{ __('assignments.field.effective_from') }} <span class="text-danger">*</span></label>
                    <input type="date" class="form-control form-control-sm @error('effective_from') is-invalid @enderror" id="ac-from" name="effective_from" value="{{ old('effective_from') }}" required>
                    @error('effective_from')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-4">
                    <label class="form-label small" for="ac-to">{{ __('assignments.field.effective_to') }}</label>
                    <input type="date" class="form-control form-control-sm @error('effective_to') is-invalid @enderror" id="ac-to" name="effective_to" value="{{ old('effective_to') }}">
                    @error('effective_to')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-4">
                    <label class="form-label small" for="ac-reason">{{ __('assignments.field.reason') }}</label>
                    <input class="form-control form-control-sm" id="ac-reason" name="reason" value="{{ old('reason') }}" maxlength="1000">
                </div>
                <div class="col-12 text-end">
                    <button type="submit" class="btn btn-primary btn-sm" id="additional-charge-submit">{{ __('assignments.submit') }}</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card border-0 shadow-sm mb-3">
        <div class="card-header bg-white"><h2 class="h6 mb-0">{{ __('assignments.charges_title') }}</h2></div>
        <div class="table-responsive">
            <table class="table mb-0 small align-middle" id="additional-charges">
                <thead><tr><th>{{ __('assignments.field.officer_name') }}</th><th>{{ __('ui.role') }}</th><th>{{ __('assignments.field.effective_from') }}</th><th class="text-end">{{ __('ui.actions') }}</th></tr></thead>
                <tbody>
                    @forelse ($charges as $charge)
                        <tr data-charge="{{ $charge->id }}">
                            <td>{{ $charge->user?->name }}<div class="text-muted">{{ $charge->user?->email }}</div></td>
                            <td>{{ $charge->role?->label() }}</td>
                            <td>{{ $charge->effective_from?->format('d-m-Y') }} – {{ $charge->effective_to?->format('d-m-Y') ?? __('assignments.until_further_orders') }}</td>
                            <td class="text-end">
                                <form method="POST" action="{{ route('department.additional-charges.end', $charge) }}" class="d-flex gap-1 justify-content-end">
                                    @csrf
                                    <label class="visually-hidden" for="end-reason-{{ $charge->id }}">{{ __('assignments.end_reason') }}</label>
                                    <input class="form-control form-control-sm" id="end-reason-{{ $charge->id }}" name="reason" maxlength="1000" placeholder="{{ __('assignments.end_reason') }}" required style="max-width: 16rem">
                                    <button type="submit" class="btn btn-outline-danger btn-sm text-nowrap">{{ __('assignments.end') }}</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="text-muted">{{ __('assignments.none') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white"><h2 class="h6 mb-0">{{ __('assignments.requests_title') }}</h2></div>
        <div class="table-responsive">
            <table class="table mb-0 small align-middle" id="additional-charge-requests">
                <thead><tr><th>{{ __('assignments.field.officer_name') }}</th><th>{{ __('assignments.field.from') }}</th><th>{{ __('ui.role') }}</th><th>{{ __('assignments.field.order_number') }}</th><th>{{ __('assignments.field.effective_from') }}</th><th>{{ __('ui.status') }}</th><th class="text-end">{{ __('ui.actions') }}</th></tr></thead>
                <tbody>
                    @forelse ($requests as $item)
                        <tr data-request="{{ $item->uuid }}">
                            <td>{{ $item->user?->name }}<div class="text-muted">{{ $item->user?->email }}</div></td>
                            <td>{{ $item->fromDepartment?->name ?? '—' }}</td>
                            <td>{{ $item->role->label() }}</td>
                            <td>{{ $item->order_number }} · {{ $item->order_date->format('d-m-Y') }}
                                @if ($item->document_path)<div><a href="{{ route('department.assignment-requests.document', $item) }}">{{ __('assignments.field.order') }}</a></div>@endif
                            </td>
                            <td>{{ $item->effective_from->format('d-m-Y') }}@if ($item->effective_to) – {{ $item->effective_to->format('d-m-Y') }}@endif</td>
                            <td>{{ __('assignments.status.'.$item->status) }}
                                @if ($item->decision_reason)<div class="text-muted">{{ $item->decision_reason }}</div>@endif
                            </td>
                            <td class="text-end">
                                @if ($item->status === \App\Domain\UserManagement\Models\AssignmentRequest::STATUS_SUBMITTED)
                                    <form method="POST" action="{{ route('department.assignment-requests.cancel', $item) }}">
                                        @csrf
                                        <button type="submit" class="btn btn-outline-secondary btn-sm">{{ __('assignments.cancel') }}</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-muted">{{ __('assignments.none') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <div class="mt-3">{{ $requests->links() }}</div>
@endsection
