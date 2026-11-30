@extends('layouts.admin')
@section('title', __('admin.proceeding_instructions.title'))
@section('content')
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h1 class="h4 mb-1">{{ __('admin.proceeding_instructions.title') }}</h1>
            <p class="text-muted small mb-0">{{ __('admin.proceeding_instructions.intro') }}</p>
        </div>
        <a href="{{ route('admin.proceeding-instructions.create') }}" class="btn btn-success btn-sm">{{ __('ui.new') }}</a>
    </div>
    <div class="card border-0 shadow-sm">
        <div class="table-responsive">
            <table class="table table-striped mb-0 align-middle">
                <thead>
                    <tr>
                        <th class="text-end">{{ __('admin.proceeding_instructions.order') }}</th>
                        <th>{{ __('admin.proceeding_instructions.text_en') }}</th>
                        <th>{{ __('admin.proceeding_instructions.text_hi') }}</th>
                        <th>{{ __('ui.status') }}</th>
                        <th class="text-end">{{ __('ui.actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($instructions as $instruction)
                        <tr data-instruction="{{ $instruction->id }}">
                            <td class="text-end">{{ $instruction->sort_order }}</td>
                            <td class="text-break" style="white-space: pre-line">{{ $instruction->text_en }}</td>
                            <td class="text-break" style="white-space: pre-line">{{ $instruction->text_hi }}</td>
                            <td><x-status-badge :status="$instruction->status" /></td>
                            <td class="text-end text-nowrap">
                                <a href="{{ route('admin.proceeding-instructions.edit', $instruction) }}" class="btn btn-outline-primary btn-sm">{{ __('ui.edit') }}</a>
                                <form method="POST" action="{{ route('admin.proceeding-instructions.destroy', $instruction) }}" class="d-inline" data-confirm="{{ __('admin.proceeding_instructions.delete_confirm') }}">
                                    @csrf @method('DELETE')
                                    <button class="btn btn-outline-danger btn-sm">{{ __('ui.delete') }}</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-center text-muted py-4">{{ __('admin.proceeding_instructions.none') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
