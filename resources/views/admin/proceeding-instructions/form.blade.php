@extends('layouts.admin')
@section('title', __('admin.proceeding_instructions.title'))
@section('content')
    <h1 class="h4 mb-3">{{ $instruction->exists ? __('admin.proceeding_instructions.edit_heading') : __('admin.proceeding_instructions.new_heading') }}</h1>
    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <form method="POST" action="{{ $instruction->exists ? route('admin.proceeding-instructions.update', $instruction) : route('admin.proceeding-instructions.store') }}">
                @csrf
                @if ($instruction->exists) @method('PUT') @endif
                <div class="row">
                    <div class="col-md-2 mb-3">
                        <label class="form-label" for="sort_order">{{ __('admin.proceeding_instructions.order') }}</label>
                        <input type="number" min="1" max="99" class="form-control @error('sort_order') is-invalid @enderror" id="sort_order" name="sort_order" value="{{ old('sort_order', $instruction->sort_order ?? 1) }}" required>
                        @error('sort_order')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-2 mb-3">
                        <label class="form-label" for="status">{{ __('ui.status') }}</label>
                        <select class="form-select" id="status" name="status" required>
                            @foreach ($statuses as $status)
                                <option value="{{ $status->value }}" @selected(old('status', $instruction->status?->value ?? 'active') === $status->value)>{{ $status->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-12 mb-3">
                        <label class="form-label" for="text_en">{{ __('admin.proceeding_instructions.text_en') }}</label>
                        <textarea class="form-control @error('text_en') is-invalid @enderror" id="text_en" name="text_en" rows="3" required>{{ old('text_en', $instruction->text_en) }}</textarea>
                        @error('text_en')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-12 mb-3">
                        <label class="form-label" for="text_hi">{{ __('admin.proceeding_instructions.text_hi') }}</label>
                        <textarea class="form-control @error('text_hi') is-invalid @enderror" id="text_hi" name="text_hi" rows="3" required>{{ old('text_hi', $instruction->text_hi) }}</textarea>
                        @error('text_hi')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                </div>
                <button class="btn btn-primary">{{ __('ui.save') }}</button>
                <a href="{{ route('admin.proceeding-instructions.index') }}" class="btn btn-outline-secondary">{{ __('ui.cancel') }}</a>
            </form>
        </div>
    </div>
@endsection
