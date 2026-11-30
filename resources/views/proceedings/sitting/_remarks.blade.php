{{-- The Remarks on one candidate (MoM of 27 November 2026, point 8): every member's,
     read by the whole committee; and the Remark form, for a member other than the DPC
     Chairman, until 24 hours before the sitting. A Remark never holds the
     DPC up. Expects: $proposal, $row, $rowRemarks, $remarkRefusal, $isDpcChairman, $compact. --}}
@foreach ($rowRemarks as $remark)
    <div class="small text-warning-emphasis mt-1" data-remark="{{ $row->id }}">
        <strong>{{ $remark->user?->name ?? '—' }}</strong>
        {{-- A member the AH took off the committee: the Remark stays, and says so (MoM 27-11-2026, point 9). --}}
        @if ($remark->user === null || ! app(\App\Domain\Proceeding\Services\CommitteeSittingService::class)->isSeatedOn($proposal, $remark->user))
            <span class="badge text-bg-light border" data-removed-member>{{ __('dpc.committee.removed_member') }}</span>
        @endif
        ({{ $remark->created_at->format('d-m-Y H:i') }}):
        <span class="text-break" style="white-space: pre-line">{{ $remark->remarks }}</span>
    </div>
@endforeach
@unless ($isDpcChairman)
    @if ($remarkRefusal === null)
        <details class="mt-1" @if (! $compact) open @endif>
            <summary class="small" data-remark-toggle="{{ $row->id }}">{{ __('proceeding.sitting.remark') }}</summary>
            <form method="POST" action="{{ route('sitting.candidate.remark', [$proposal, $row]) }}" class="mt-1" data-remark-form="{{ $row->id }}">
                @csrf
                <label class="form-label small mb-1" for="remark-{{ $row->id }}">{{ __('proceeding.sitting.remark_label') }}</label>
                <textarea class="form-control form-control-sm" id="remark-{{ $row->id }}" name="remarks" rows="3" required></textarea>
                <button class="btn btn-outline-primary btn-sm mt-1">{{ __('proceeding.sitting.remark_submit') }}</button>
            </form>
        </details>
    @elseif (! $compact)
        <div class="small text-body-secondary mt-1" data-remark-closed>{{ $remarkRefusal }}</div>
    @endif
@endunless
