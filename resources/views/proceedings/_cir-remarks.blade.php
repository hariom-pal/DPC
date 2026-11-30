{{-- The calculation's CIR candidates (MoM of 27 November 2026, point 10): the
     department's reason, as given, and the DPC Chairman's remark — written by the DPC
     Chairman, required before the proceeding goes on. Expects: $proposal, $run. --}}
@php
    $cirService = app(\App\Domain\Proceeding\Services\CirRemarkService::class);
    $cirResults = $cirService->cirResults($run);
    $cirRemarks = $cirService->remarks($run);
    $writesCir = app(\App\Domain\Proceeding\Services\SealedCoverService::class)->isDpcChairman($proposal, auth()->user());
@endphp
@if ($cirResults->isNotEmpty())
    <div class="card border-warning shadow-sm mb-3" id="cir-remarks">
        <div class="card-body">
            <h2 class="h6 mb-1">{{ __('proceeding.cir.heading') }}</h2>
            <p class="small text-muted mb-2">{{ __('proceeding.cir.help') }}</p>
            @foreach ($cirResults as $cirResult)
                @php($cirRemark = $cirRemarks->get($cirResult->id))
                <div class="border rounded p-2 mb-2" data-cir="{{ $cirResult->sn }}">
                    <div class="fw-semibold">{{ $cirResult->sn }}. {{ $cirResult->officer_name }} <span class="badge text-bg-warning">{{ __('proceeding.cir.badge') }}</span></div>
                    <div class="small"><span class="text-muted">{{ __('proceeding.cir.department_reason') }}:</span>
                        @forelse ($cirService->departmentReasons($cirResult) as $reason)
                            <div>• {{ $reason }}</div>
                        @empty
                            —
                        @endforelse
                    </div>
                    <div class="small mt-1"><span class="text-muted">{{ __('proceeding.cir.chairman_remark') }}:</span>
                        @if ($cirRemark)
                            <span class="text-break" style="white-space: pre-line" data-cir-remark="{{ $cirResult->sn }}">{{ $cirRemark->remarks }}</span>
                        @else
                            <span class="badge text-bg-danger" data-cir-missing="{{ $cirResult->sn }}">{{ __('proceeding.cir.pending') }}</span>
                        @endif
                    </div>
                    @if ($writesCir)
                        <form method="POST" action="{{ route('dpc-proposals.calculations.cir-remark', [$proposal, $run->uuid, $cirResult->sn]) }}" class="mt-1" data-cir-form="{{ $cirResult->sn }}">
                            @csrf
                            <textarea name="cir_remarks" class="form-control form-control-sm" rows="2" required>{{ $cirRemark?->remarks }}</textarea>
                            @error('cir_remarks_'.$cirResult->sn)<div class="text-danger small">{{ $message }}</div>@enderror
                            <button class="btn btn-outline-primary btn-sm mt-1">{{ __('proceeding.cir.save') }}</button>
                        </form>
                    @endif
                </div>
            @endforeach
        </div>
    </div>
@endif
