{{-- The AH's Administrative Acceptance (2026-11-30): uploaded afresh for every sending,
     before the eSign that approves the DPC to the Secretary. Expects: $proposal, $buttonClass. --}}
@php($acceptance = app(\App\Domain\Dpc\Services\AdministrativeAcceptanceService::class)->current($proposal))
<div class="border rounded p-2 w-100" id="administrative-acceptance">
    <div class="small fw-semibold mb-1">{{ __('dpc.administrative_acceptance.heading') }}</div>
    @error('administrative_acceptance')<div class="text-danger small mb-1">{{ $message }}</div>@enderror
    @if ($acceptance)
        <div class="small mb-2" data-acceptance-uploaded>
            ✔ <a href="{{ route('dpc-proposals.administrative-acceptance.show', [$proposal, $acceptance]) }}" target="_blank" rel="noopener">{{ $acceptance->original_name }}</a>
            <span class="text-muted">— {{ __('dpc.administrative_acceptance.uploaded_on', ['date' => $acceptance->uploaded_at->format('d-m-Y H:i')]) }}</span>
        </div>
    @else
        <p class="small text-muted mb-1">{{ __('dpc.administrative_acceptance.help') }}</p>
    @endif
    <form method="POST" action="{{ route('dpc-proposals.administrative-acceptance.store', $proposal) }}" enctype="multipart/form-data" class="row g-2 align-items-end m-0">
        @csrf
        <div class="col-sm-8"><input type="file" name="administrative_acceptance" accept="application/pdf,.pdf" class="form-control form-control-sm" required></div>
        <div class="col-sm-4"><button class="btn btn-outline-primary btn-sm w-100" id="upload-administrative-acceptance">{{ $acceptance ? __('dpc.administrative_acceptance.replace') : __('dpc.administrative_acceptance.upload') }}</button></div>
    </form>
    <div class="mt-2">
        @if ($acceptance)
            <a href="{{ route('esign.show', ['kind' => 'dpc-approve', 'uuid' => $proposal->uuid]) }}" class="{{ $buttonClass }}" data-esign id="dpc-approve">{{ __('esign.button.approve_dpc') }}</a>
        @else
            <span class="small text-danger" id="dpc-approve-blocked">{{ __('dpc.administrative_acceptance.required') }}</span>
        @endif
    </div>
</div>
