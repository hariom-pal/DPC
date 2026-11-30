@extends('layouts.app')
@section('title', __('proceeding.generate.title'))
@section('content')
    {{-- Generate Proceeding (MoM of 27 November 2026, point 12): the result, the CIR
         remarks, the instructions, the remark, "None of the Above", and "Karyawahi Vivran". --}}
    <div class="row justify-content-center">
        <div class="col-lg-11">
            @include('partials.alerts')
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <div>
                    <h1 class="h4 mb-0">{{ __('proceeding.generate.title') }}</h1>
                    <div class="small text-muted">{{ $proposal->citation() }} · {{ __('proceeding.generate.calculated_at', ['when' => $run->executed_at?->format('d-m-Y H:i') ?? '—']) }}</div>
                </div>
                <a href="{{ route('sitting.show', $proposal) }}" class="btn btn-outline-secondary btn-sm">{{ __('proceeding.generate.back') }}</a>
            </div>

            @if ($stale)
                <div class="alert alert-warning" id="generate-stale">{{ __('proceeding.generate.stale') }}</div>
            @endif

            {{-- 1. The result list. --}}
            <div class="card border-0 shadow-sm mb-3" id="generate-result">
                <div class="card-body">
                    <h2 class="h6">{{ __('proceeding.generate.result') }}</h2>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead><tr><th>{{ __('ui.sn') }}</th><th>{{ __('ui.name') }}</th><th>{{ __('ui.category') }}</th><th>{{ __('proceeding.generate.list') }}</th><th>{{ __('proceeding.generate.status') }}</th></tr></thead>
                            <tbody>
                                @foreach ($run->results->sortBy('sn') as $result)
                                    <tr data-generate-row="{{ $result->sn }}">
                                        <td>{{ $result->sn }}</td>
                                        <td>{{ $result->officer_name }}</td>
                                        <td>{{ $result->reservation_category_code }}</td>
                                        <td>{{ $result->list_type->label() }}</td>
                                        <td>{{ $result->status()->label() }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <a href="{{ route('dpc-proposals.calculations.show', [$proposal, $run->uuid]) }}" class="small">{{ __('proceeding.generate.full_calculation') }}</a>
                </div>
            </div>

            {{-- 2. The CIR remarks (point 10). --}}
            @include('proceedings._cir-remarks', ['proposal' => $proposal, 'run' => $run])

            {{-- 3–5. The instructions, the remark, "None of the Above" — and Karyawahi Vivran. --}}
            <div class="card border-0 shadow-sm mb-3" id="generate-karyavahi">
                <div class="card-body">
                    <h2 class="h6">{{ __('proceeding.generate.instructions_heading') }}</h2>
                    @error('karyavahi')<div class="alert alert-danger py-2">{{ $message }}</div>@enderror
                    @if ($karyavahi)
                        <div class="alert alert-success py-2" id="karyavahi-requested">
                            {{ __('proceeding.generate.requested_on', ['name' => $karyavahi->requester?->name ?? '—', 'when' => $karyavahi->requested_at->format('d-m-Y H:i')]) }}
                        </div>
                        <ul class="small mb-2">
                            @forelse ($karyavahi->instructions as $ticked)
                                <li>{{ app()->getLocale() === 'hi' ? $ticked['text_hi'] : $ticked['text_en'] }}</li>
                            @empty
                                <li>{{ __('proceeding.generate.none_of_the_above') }}</li>
                            @endforelse
                        </ul>
                        @if ($karyavahi->remarks)
                            <div class="small"><span class="text-muted">{{ __('proceeding.generate.remark') }}:</span> <span class="text-break" style="white-space: pre-line">{{ $karyavahi->remarks }}</span></div>
                        @endif
                    @elseif (! $isDpcChairman)
                        <p class="small text-muted mb-0">{{ __('proceeding.generate.awaiting_chairman') }}</p>
                    @elseif ($instructions->isEmpty())
                        <div class="alert alert-warning py-2 mb-0" id="instructions-not-configured">{{ __('proceeding.generate.instructions_not_configured') }}</div>
                    @else
                        <form method="POST" action="{{ route('sitting.karyavahi', $proposal) }}" id="karyavahi-form">
                            @csrf
                            @foreach ($instructions as $instruction)
                                <div class="form-check mb-1">
                                    <input class="form-check-input" type="checkbox" name="instructions[]" value="{{ $instruction->id }}" id="instruction-{{ $instruction->id }}" data-instruction-box @checked(in_array((string) $instruction->id, (array) old('instructions', []), true))>
                                    <label class="form-check-label text-break" style="white-space: pre-line" for="instruction-{{ $instruction->id }}">{{ $instruction->text() }}</label>
                                </div>
                            @endforeach
                            <div class="form-check mt-2 mb-3">
                                <input class="form-check-input" type="checkbox" name="none_of_the_above" value="1" id="none-of-the-above" @checked(old('none_of_the_above'))>
                                <label class="form-check-label fw-semibold" for="none-of-the-above">{{ __('proceeding.generate.none_of_the_above') }}</label>
                                <div class="form-text">{{ __('proceeding.generate.none_help') }}</div>
                            </div>
                            <label class="form-label" for="karyavahi_remarks">{{ __('proceeding.generate.remark') }}</label>
                            <textarea class="form-control mb-2" id="karyavahi_remarks" name="karyavahi_remarks" rows="3">{{ old('karyavahi_remarks') }}</textarea>
                            <button class="btn btn-primary" id="karyavahi-vivran" @disabled($stale)>{{ __('proceeding.generate.karyavahi_vivran') }}</button>
                        </form>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection
