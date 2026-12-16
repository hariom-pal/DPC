@extends('layouts.app')

@section('title', __('predpc.tabs.accept'))

{{-- The AO's Accept Pre-DPC tab (business decision, 2026-12-16): an Agree on the
     Pre-DPC Details and on the Vacancy Management, each separately — none on the
     AO / AH allotment, and no Disagree. Accept with eSign opens once both are
     agreed on this send; Send Back needs a reason and no Agree. --}}

@section('content')
    <div class="row justify-content-center">
        <div class="col-lg-10">
            @include('partials.alerts')
            @include('partials.esign-issue', ['proposal' => $proposal])

            <div class="d-flex justify-content-between align-items-center mb-3">
                <div>
                    <h1 class="h4 mb-0">{{ $proposal->pre_dpc_number ?? 'Pre-DPC Proposal' }}</h1>
                    <div class="text-muted small">{{ $proposal->exerciseLabel() }} — {{ __('ui.version_n', ['number' => $proposal->version]) }}</div>
                </div>
                <span class="badge {{ $proposal->status->badgeClass() }} fs-6">{{ $proposal->status->label() }}</span>
            </div>

            @include('pre-dpc.partials.tabs', ['active' => 'accept'])

            <p class="text-muted small mb-3" id="pre-dpc-accept-lead">{{ __('predpc.accept.lead') }} {{ __('predpc.accept.resent_note') }}</p>

            @can('approve', $proposal)
                @foreach (\App\Domain\PreDpc\Models\PreDpcSectionAgreement::SECTIONS as $section)
                    @php
                        $agreement = $agreed->get($section);
                    @endphp
                    <div class="card border-0 shadow-sm mb-3" data-agree-section="{{ $section }}" data-agreed="{{ $agreement ? 'yes' : 'no' }}">
                        <div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <div>
                                <h2 class="h6 mb-1">{{ __('predpc.accept.sections.'.$section) }}</h2>
                                @if ($agreement)
                                    <span class="badge text-bg-success">{{ __('predpc.accept.agreed', ['at' => $agreement->agreed_at->format('d-m-Y H:i')]) }}</span>
                                @else
                                    <span class="badge text-bg-warning">{{ __('predpc.accept.pending') }}</span>
                                @endif
                            </div>
                            <div class="d-flex gap-2">
                                @if ($section === 'details')
                                    <a href="{{ route('pre-dpc.show', $proposal) }}" class="btn btn-outline-secondary btn-sm">{{ __('predpc.accept.open_section') }}</a>
                                @else
                                    <form method="POST" action="{{ route('vacancy-management.pre-dpc', $proposal) }}" class="m-0">
                                        @csrf
                                        <button class="btn btn-outline-secondary btn-sm">{{ __('predpc.accept.open_section') }}</button>
                                    </form>
                                @endif
                                @unless ($agreement)
                                    <form method="POST" action="{{ route('pre-dpc.agree', $proposal) }}" class="m-0">
                                        @csrf
                                        <input type="hidden" name="section" value="{{ $section }}">
                                        <button class="btn btn-primary btn-sm" data-agree="{{ $section }}">{{ __('predpc.accept.agree') }}</button>
                                    </form>
                                @endunless
                            </div>
                        </div>
                    </div>
                @endforeach

                <div class="card border-0 shadow-sm mb-3">
                    <div class="card-body d-flex flex-wrap align-items-center gap-2">
                        @if ($missing === [] && $blockers === [])
                            <a href="{{ route('esign.show', ['kind' => 'pre-dpc-approve', 'uuid' => $proposal->uuid]) }}" class="btn btn-success btn-sm" data-esign id="pre-dpc-approve">{{ __('predpc.accept.accept_esign') }}</a>
                        @else
                            <button type="button" class="btn btn-success btn-sm" disabled id="pre-dpc-approve-disabled">{{ __('predpc.accept.accept_esign') }}</button>
                            @if ($missing !== [])
                                <span class="small text-muted">{{ __('predpc.accept.agree_both_first') }}</span>
                            @endif
                        @endif
                    </div>
                </div>
            @endcan

            @can('return', $proposal)
                <div class="card border-0 shadow-sm mb-3">
                    <div class="card-body">
                        {{-- Signed by the AO; the remarks go to the eSign screen. No Agree needed. --}}
                        <form method="GET" action="{{ route('esign.show', ['kind' => 'pre-dpc-return', 'uuid' => $proposal->uuid]) }}" class="row g-2" id="pre-dpc-return">
                            <div class="col-md-9">
                                <input type="text" class="form-control form-control-sm @error('return_remarks') is-invalid @enderror" name="return_remarks" required placeholder="{{ __('ui.remarks_required_to_return') }}">
                                @error('return_remarks')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-md-3"><button class="btn btn-outline-warning btn-sm w-100" data-esign>{{ __('predpc.workflow.send_back') }}</button></div>
                        </form>
                    </div>
                </div>
            @endcan
        </div>
    </div>
@endsection
