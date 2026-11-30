@extends('layouts.app')

@section('title', __('proceeding.sitting.candidates'))

@section('content')
    <div class="row justify-content-center">
        <div class="col-lg-11">
            @include('partials.alerts')

            @error('meeting')<div class="alert alert-danger py-2">{{ $message }}</div>@enderror
            @error('ok')<div class="alert alert-danger py-2">{{ $message }}</div>@enderror
            @error('remarks')<div class="alert alert-danger py-2">{{ $message }}</div>@enderror

            <h1 class="h4 mb-1">{{ __('proceeding.sitting.candidates') }}</h1>
            <p class="text-muted small mb-2">{{ $proposal->citation() }}</p>

            {{-- 2026-11-27: the DPC Chairman's steps before the sitting, and who is to do them. --}}
            @include('proceedings.sitting._schedule')

            {{-- The sitting's meeting (2026-11-18): the DPC Chairman starts it; every
                 member joins it through the portal. Candidates are never called. --}}
            @php($meetings = app(\App\Domain\Proceeding\Services\SittingMeetingService::class))
            <div class="card border-0 shadow-sm mb-3" id="sitting-meeting">
                <div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div class="small">
                        @if ($meeting)
                            <span class="badge text-bg-success">{{ __('proceeding.sitting.meeting_live') }}</span>
                            {{ __('proceeding.sitting.meeting_started_by', ['name' => $meeting->initiator?->name ?? '—', 'at' => $meeting->initiated_at->format('d-m-Y H:i')]) }}
                        @else
                            {{ __('proceeding.sitting.meeting_none') }}
                        @endif
                        {{-- The day and hour every member joins (2026-11-18). --}}
                        @if ($schedule)
                            <div id="meeting-when">{{ __('proceeding.sitting.scheduled_for', ['when' => $schedule->scheduledFor()->format('d-m-Y H:i')]) }}</div>
                        @endif
                    </div>
                    <div class="d-flex gap-2">
                        @if ($meeting)
                            <a href="{{ route('sitting.meeting', $proposal) }}" target="_blank" rel="noopener" class="btn btn-success btn-sm" id="join-meeting">{{ __('proceeding.sitting.meeting_join') }}</a>
                        @endif
                        @if ($meetings->mayInitiate($proposal, auth()->user()))
                            <form method="POST" action="{{ route('sitting.meeting.initiate', $proposal) }}" class="m-0">
                                @csrf
                                <button class="btn btn-primary btn-sm" id="initiate-meeting">{{ $meeting ? __('proceeding.sitting.meeting_restart') : __('proceeding.sitting.meeting_initiate') }}</button>
                            </form>
                        @endif
                    </div>
                </div>
            </div>

            {{-- 2026-11-24: the DPC Chairman opens the DPC to the committee members. --}}

            @include('dpc-proposals._next-process')

            @can('viewRecords', $proposal)
                <div class="mb-3 d-flex flex-wrap gap-2">
                    <a href="{{ route('dpc-proposals.tabulation-chart', $proposal) }}" class="btn btn-outline-primary btn-sm" id="sitting-tabulation-link">{{ __('dpc.tabulation.open') }}</a>
                    {{-- The whole DPC, read-only, as the Secretary reads it (MoM 27-11-2026, point 11). --}}
                    @can('view', $proposal)
                        <a href="{{ route('dpc-proposals.show', $proposal) }}" class="btn btn-outline-secondary btn-sm" id="sitting-proposal-link">{{ __('proceeding.sitting.proposal_link') }}</a>
                    @endcan
                </div>
            @endcan

            @include('proceedings.sitting._decision')

            {{-- 2026-11-25: the result documents, eSigned by every member. --}}
            @include('proceedings.sitting._result-documents')

            {{-- 2026-11-25: each member agrees once with the whole DPC; Remarks by candidate (MoM 27-11-2026). --}}
            @if ($memberCount > 0 && in_array(auth()->id(), $meetings->requiredMemberIds($proposal), true))
                <div class="card border-0 shadow-sm mb-3" id="member-agree">
                    <div class="card-body d-flex flex-wrap gap-2 align-items-center">
                        <h2 class="h6 w-100 mb-1">{{ __('proceeding.sitting.agree_heading') }}</h2>
                        @if ($awaitingAgree === [])
                            <span class="badge text-bg-success fs-6" id="agreed-badge">{{ __('proceeding.sitting.agreed_yours') }}</span>
                            <span class="small text-body-secondary">{{ __('proceeding.sitting.agree_done_hint') }}</span>
                        @elseif ($agreeRefusal)
                            <span class="small text-body-secondary" id="agree-unavailable">{{ $agreeRefusal }}</span>
                        @else
                            <form method="POST" action="{{ route('sitting.agree', $proposal) }}" class="m-0">
                                @csrf
                                <button class="btn btn-success" id="record-agree">{{ __('proceeding.sitting.agree') }}</button>
                            </form>
                            <span class="small text-body-secondary">
                                {{ count($awaitingAgree) < $candidates->count() ? __('proceeding.sitting.agree_changed', ['count' => count($awaitingAgree)]) : __('proceeding.sitting.agree_hint') }}
                            </span>
                        @endif
                    </div>
                </div>
            @endif

            {{-- Remarks, until 24 hours before the sitting (MoM 27-11-2026, point 8). --}}
            @unless ($isDpcChairman)
                <p class="small text-body-secondary mb-3" id="remark-window">
                    {{ $remarkRefusal ?? ($remarkClosesAt ? __('proceeding.sitting.remark_open_until', ['when' => $remarkClosesAt->format('d-m-Y H:i')]) : __('proceeding.sitting.remark_open')) }}
                </p>
            @endunless

            {{-- The eligibility calculation, the committee's alone (2026-11-16). --}}
            @can('viewCalculation', $proposal)
                <div class="card border-0 shadow-sm mb-3" id="committee-calculation">
                    <div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div>
                            <h2 class="h6 mb-0">{{ __('dpc.show.eligibility_calculation') }}</h2>
                            <p class="text-muted small mb-0">{{ __('dpc.show.scores_the_evaluation_chart_and_produces_the_mai') }}</p>
                        </div>
                        <div class="d-flex gap-2">
                            <a href="{{ route('dpc-proposals.calculations.index', $proposal) }}" class="btn btn-outline-secondary btn-sm">{{ __('ui.history') }}</a>
                            {{-- Generate Proceeding, in Calculate's place (MoM 27-11-2026, point 12): the
                                 DPC Chairman alone, once every member has agreed (2026-11-18). --}}
                            @can('calculate', $proposal)
                                <form method="POST" action="{{ route('dpc-proposals.calculate', $proposal) }}">
                                    @csrf<button class="btn btn-primary btn-sm" id="committee-calculate">{{ __('proceeding.generate.button') }}</button>
                                </form>
                            @endcan
                            @if (app(\App\Domain\Proceeding\Services\CalculationGate::class)->proceeding($proposal)?->latest_calculation_run_id)
                                <a href="{{ route('sitting.proceeding', $proposal) }}" class="btn btn-outline-primary btn-sm" id="open-proceeding">{{ __('proceeding.generate.open_page') }}</a>
                            @endif
                        </div>
                    </div>
                    @cannot('calculate', $proposal)
                        <p class="small text-muted mx-3 mb-2" id="calculate-unavailable">{{ app(\App\Domain\Proceeding\Services\CalculationGate::class)->refusal($proposal, auth()->user()) }}</p>
                    @endcannot
                    {{-- Whose Agree is still awaited, and why (2026-11-18). --}}
                    @php($pendingMembers = app(\App\Domain\Proceeding\Services\CalculationGate::class)->pendingMembers($proposal))
                    @if ($pendingMembers !== [])
                        <div class="small mx-3 mb-2" id="pending-agreements">
                            @if (collect($pendingMembers)->contains(fn ($m) => $m['user_id'] === auth()->id()))
                                <div class="text-danger fw-semibold mb-1" id="your-agree-pending">{{ __('dpc.calculation_gate.your_agree_pending') }}</div>
                            @endif
                            <span class="fw-semibold">{{ __('dpc.calculation_gate.pending_heading') }}:</span>
                            @foreach ($pendingMembers as $pendingMember)
                                <span class="badge text-bg-light border" data-pending-member="{{ $pendingMember['state'] }}">{{ $pendingMember['name'] }} — {{ __('dpc.calculation_gate.state_'.$pendingMember['state']) }}</span>
                            @endforeach
                        </div>
                    @endif
                    @error('calculate')<div class="alert alert-danger py-2 mx-3">{{ $message }}</div>@enderror
                </div>
            @endcan

            <div class="card border-0 shadow-sm">
                <div class="table-responsive">
                    <table class="table table-striped align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>{{ __('ui.sn') }}</th>
                                <th>{{ __('ui.name') }}</th>
                                <th>{{ __('ui.category') }}</th>
                                <th>{{ __('proceeding.sitting.agree_column') }}</th>
                                <th class="text-end">{{ __('ui.actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($candidates as $row)
                                @php($rowReviews = $reviews->get($row->id, collect()))
                                <tr>
                                    <td>{{ $row->sn }}</td>
                                    <td>
                                        <a href="{{ route('sitting.candidate', [$proposal, $row]) }}">{{ $row->name }}</a>
                                        <div class="small text-body-secondary">{{ $row->employee_number }}</div>
                                    </td>
                                    <td>
                                        {{ $row->reservationCategory->code ?? '—' }}
                                        @if ($row->seatReservationCategory && $row->seat_reservation_category_id !== $row->reservation_category_id)
                                            <span class="small text-body-secondary">({{ __('ui.seat_category') }}: {{ $row->seatReservationCategory->code }})</span>
                                        @endif
                                    </td>
                                    <td data-candidate-ok="{{ $row->id }}">
                                        @php($myReview = $rowReviews->firstWhere('user_id', auth()->id()))
                                        @include('proceedings.sitting._agree-state', ['review' => $myReview])
                                        <div class="small text-body-secondary">{{ __('proceeding.sitting.agreed_count', ['n' => $rowReviews->count(), 'of' => $memberCount]) }}</div>
                                        {{-- The Remarks (MoM 27-11-2026, point 8): every member reads every member's. --}}
                                        @include('proceedings.sitting._remarks', ['rowRemarks' => $remarks->get($row->id, collect()), 'compact' => true])
                                    </td>
                                    <td class="text-end">
                                        <a href="{{ route('sitting.candidate', [$proposal, $row]) }}" class="btn btn-outline-primary btn-sm">
                                            {{ __('proceeding.sitting.open_record') }}
                                        </a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- The DPC's Chairman opens its sealed covers once the result is approved (2026-11-05). --}}
            @php($approvedProceeding = \App\Domain\Proceeding\Models\DpcProceeding::query()->where('dpc_proposal_id', $proposal->id)->where('status', \App\Domain\Proceeding\Enums\DpcProceedingStatus::ResultApproved->value)->latest('id')->first())
            @if ($approvedProceeding !== null && app(\App\Domain\Proceeding\Services\SealedCoverService::class)->isDpcChairman($proposal, auth()->user()))
                <a href="{{ route('cgpsc.proceedings.sealed-covers', $approvedProceeding) }}" class="btn btn-outline-warning btn-sm mt-3" id="sealed-covers-link">{{ __('dpc.sealed_cover.title') }}</a>
            @endif
            <a href="{{ route('sitting.index') }}" class="btn btn-outline-secondary btn-sm mt-3">{{ __('ui.back') }}</a>
        </div>
    </div>
@endsection
