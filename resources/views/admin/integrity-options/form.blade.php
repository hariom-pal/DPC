@extends('layouts.admin')
@section('title', __('admin.integrity_options.form_title'))
@section('content')
    <h1 class="h4 mb-3">
        {{ $reason->exists ? __('admin.integrity_options.edit_heading') : __('admin.integrity_options.new_heading') }}
    </h1>

    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <form method="POST"
                  action="{{ $reason->exists ? route('admin.integrity-options.update', $reason) : route('admin.integrity-options.store') }}">
                @csrf
                @if ($reason->exists) @method('PUT') @endif

                <div class="row">
                    <div class="col-md-3 mb-3">
                        <label class="form-label" for="code">{{ __('ui.code') }}</label>
                        <input type="text" class="form-control @error('code') is-invalid @enderror"
                               id="code" name="code" value="{{ old('code', $reason->code) }}" required>
                        @error('code')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label" for="name_en">{{ __('ui.name_english') }}</label>
                        <input type="text" class="form-control @error('name_en') is-invalid @enderror"
                               id="name_en" name="name_en" value="{{ old('name_en', $reason->name_en) }}" required>
                        @error('name_en')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-3 mb-3">
                        <label class="form-label" for="name_hi">{{ __('ui.hindi') }}</label>
                        <input type="text" class="form-control @error('name_hi') is-invalid @enderror"
                               id="name_hi" name="name_hi" value="{{ old('name_hi', $reason->name_hi) }}" required>
                        @error('name_hi')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-2 mb-3">
                        <label class="form-label" for="status">{{ __('ui.status') }}</label>
                        <select class="form-select" id="status" name="status" required>
                            @foreach ($statuses as $status)
                                <option value="{{ $status->value }}"
                                    @selected(old('status', $reason->status?->value ?? 'draft') === $status->value)>
                                    {{ $status->label() }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <div class="row align-items-start">
                    <div class="col-md-3 mb-3">
                        <label class="form-label" for="sort_order">{{ __('admin.integrity_options.order_label') }}</label>
                        <input type="number" min="0" max="9999"
                               class="form-control @error('sort_order') is-invalid @enderror"
                               id="sort_order" name="sort_order"
                               value="{{ old('sort_order', $reason->sort_order ?? 0) }}" required>
                        <div class="form-text">{{ __('admin.integrity_options.order_help') }}</div>
                        @error('sort_order')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-9 mb-3">
                        <div class="form-check mt-4">
                            <input type="checkbox" class="form-check-input" id="fit" name="fit" value="1"
                                   @checked(old('fit', $reason->fit ?? true))>
                            <label class="form-check-label" for="fit">{{ __('admin.integrity_options.fit_label') }}</label>
                        </div>
                        <div class="form-text">{{ __('admin.integrity_options.fit_help') }}</div>
                        {{-- 2026-11-16: the Final Departmental View Regarding Integrity. --}}
                        <div class="form-check mt-2">
                            <input type="checkbox" class="form-check-input" id="needs_departmental_view" name="needs_departmental_view" value="1"
                                   @checked(old('needs_departmental_view', $reason->needs_departmental_view ?? false))>
                            <label class="form-check-label" for="needs_departmental_view">{{ __('admin.integrity_options.view_label') }}</label>
                        </div>
                        <div class="form-text">{{ __('admin.integrity_options.view_help') }}</div>
                        {{-- 2026-11-30: which of the three it is; it decides when the Department's letter is asked. --}}
                        <label class="form-label mt-3" for="certification">{{ __('admin.integrity_options.certification_label') }}</label>
                        <select class="form-select @error('certification') is-invalid @enderror" id="certification" name="certification">
                            <option value="">—</option>
                            @foreach (['certified', 'not_certified', 'not_mentioned'] as $certification)
                                <option value="{{ $certification }}" @selected(old('certification', $reason->certification ?? null) === $certification)>{{ __('admin.integrity_options.certifications.'.$certification) }}</option>
                            @endforeach
                        </select>
                        <div class="form-text">{{ __('admin.integrity_options.certification_help') }}</div>
                        @error('certification')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                </div>

                <button type="submit" class="btn btn-success">{{ __('ui.save') }}</button>
                <a href="{{ route('admin.integrity-options.index') }}"
                   class="btn btn-outline-secondary">{{ __('ui.cancel') }}</a>
            </form>
        </div>
    </div>
@endsection
