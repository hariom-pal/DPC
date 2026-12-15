@extends('layouts.app')

@section('title', __('predpc.tabs.send'))

{{-- "Submit and send it to AO" (2026-12-15): the one place the Department Admin
     sends the Pre-DPC and its Vacancy Management to the AO, through the same
     single eSign. Saving stays on the Pre-DPC and Vacancy Management tabs. --}}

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

            @include('pre-dpc.partials.tabs', ['active' => 'send'])

            @if ($blockers !== [])
                <div class="alert alert-warning" id="pre-dpc-blockers" role="alert">
                    <div class="fw-semibold mb-1">{{ __('predpc.blockers.title') }}</div>
                    <ul class="mb-0">
                        @foreach ($blockers as $blocker)
                            <li>{{ $blocker }}</li>
                        @endforeach
                    </ul>
                    @if (in_array(__('predpc.blockers.no_allotment'), $blockers, true))
                        <a href="{{ route('department.allotments.pre-dpc.edit', $proposal) }}" class="btn btn-warning btn-sm mt-2" id="pre-dpc-go-to-allotment">{{ __('predpc.blockers.go_to_allotment') }} &rarr;</a>
                    @endif
                </div>
            @endif

            <div class="card border-0 shadow-sm mb-3">
                <div class="card-body">
                    {{-- The declaration, carried to the eSign screen (MoM of 2026-10-29). --}}
                    <form method="GET" action="{{ route('esign.show', ['kind' => 'pre-dpc-submit', 'uuid' => $proposal->uuid]) }}" id="pre-dpc-declaration">
                        @include('partials.declaration', ['key' => 'pre_dpc_submit'])
                        <button class="btn btn-success btn-sm mt-2" data-esign @disabled($blockers !== [])>{{ __('predpc.workflow.send') }}</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
@endsection
