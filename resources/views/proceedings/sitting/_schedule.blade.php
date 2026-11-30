{{-- The sitting's schedule (2026-11-27): the DPC Chairman's two steps before the sitting —
     accept the allotment, then set the date and time — on the sitting page itself, and
     for every member, plainly, who is to do them. Expects: $proposal, $schedule. --}}
@php
    $sitAllotment = \App\Domain\Cgpsc\Models\DpcAllotment::query()->where('dpc_proposal_id', $proposal->id)->current()->latest('id')->with('allottee')->first();
    $sitIsAllottee = $sitAllotment !== null && $sitAllotment->allotted_to === auth()->id();
    $sitAccepted = $sitAllotment !== null && in_array($sitAllotment->status->value, ['accepted', 'scheduled'], true);
@endphp
<div class="card shadow-sm mb-3 {{ $schedule === null ? 'border-warning' : 'border-0' }}" id="sitting-schedule">
    <div class="card-body">
        <h2 class="h6 mb-2">{{ __('proceeding.sitting.schedule_heading') }}</h2>
        @error('scheduling')<div class="alert alert-danger py-2 small">{{ $message }}</div>@enderror
        @error('dpc_at')<div class="alert alert-danger py-2 small">{{ $message }}</div>@enderror
        @error('dpc_date')<div class="alert alert-danger py-2 small">{{ $message }}</div>@enderror
        @error('dpc_time')<div class="alert alert-danger py-2 small">{{ $message }}</div>@enderror

        @if ($sitAllotment === null)
            <p class="small text-muted mb-0">{{ __('proceeding.sitting.schedule_none') }}</p>
        @else
            <ol class="list-unstyled small mb-2">
                <li data-schedule-step="accept" class="{{ $sitAccepted ? 'text-success' : 'fw-semibold' }}">
                    {{ $sitAccepted ? '✔' : '○' }} {{ __('proceeding.sitting.schedule_step_accept') }}
                    @if ($sitAccepted && $sitAllotment->accepted_at) <span class="text-muted">— {{ __('proceeding.sitting.schedule_accepted_on', ['date' => $sitAllotment->accepted_at->format('d-m-Y H:i')]) }}</span>@endif
                </li>
                <li data-schedule-step="set" class="{{ $schedule !== null ? 'text-success' : ($sitAccepted ? 'fw-semibold' : 'text-muted') }}">
                    {{ $schedule !== null ? '✔' : '○' }} {{ __('proceeding.sitting.schedule_step_set') }}
                </li>
                <li data-schedule-step="sitting" class="{{ $schedule !== null ? 'fw-semibold' : 'text-muted' }}">
                    {{ __('proceeding.sitting.schedule_step_sitting') }}:
                    {{ $schedule !== null ? $schedule->scheduledFor()->format('d-m-Y H:i') : __('proceeding.sitting.schedule_pending') }}
                </li>
            </ol>

            @if ($sitIsAllottee && ! $sitAccepted)
                <p class="small mb-2">{{ __('proceeding.sitting.schedule_accept_help') }}</p>
                <div class="d-flex flex-wrap gap-2 align-items-center">
                    <form method="POST" action="{{ route('cgpsc.schedules.accept', $proposal) }}" class="m-0">
                        @csrf<input type="hidden" name="from" value="sitting">
                        <button class="btn btn-primary btn-sm" id="accept-allotment">{{ __('proceeding.sitting.schedule_accept') }}</button>
                    </form>
                    <a href="{{ route('cgpsc.schedules.index') }}" class="small text-danger">{{ __('proceeding.sitting.schedule_decline') }}</a>
                </div>
            @elseif ($sitIsAllottee && $schedule === null)
                <p class="small mb-2">{{ __('proceeding.sitting.schedule_set_help') }}</p>
                <form method="POST" action="{{ route('cgpsc.schedules.store', $proposal) }}" class="row g-2 align-items-end m-0" id="set-sitting">
                    @csrf<input type="hidden" name="from" value="sitting">
                    <div class="col-sm-6">
                        <input type="datetime-local" name="dpc_at" class="form-control form-control-sm" required
                               @if ($sitAllotment->complete_by) max="{{ $sitAllotment->complete_by->format('Y-m-d') }}T23:59" @endif>
                        @if ($sitAllotment->complete_by)<div class="form-text small">{{ __('proceeding.sitting.schedule_on_or_before', ['date' => $sitAllotment->complete_by->format('d-m-Y')]) }}</div>@endif
                    </div>
                    <div class="col-sm-3"><button class="btn btn-success btn-sm w-100">{{ __('proceeding.sitting.schedule_set') }}</button></div>
                </form>
            @elseif ($sitIsAllottee)
                <a href="{{ route('cgpsc.schedules.index') }}" class="small">{{ __('proceeding.sitting.schedule_change') }}</a>
            @elseif ($schedule === null)
                <p class="small text-muted mb-0" id="schedule-waiting">
                    {{ __($sitAccepted ? 'proceeding.sitting.schedule_member_waiting_set' : 'proceeding.sitting.schedule_member_waiting_accept', ['name' => $sitAllotment->allottee?->name ?? '—']) }}
                </p>
            @endif
        @endif
    </div>
</div>
