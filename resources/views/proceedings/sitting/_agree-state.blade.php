{{-- This member's own Agree on one candidate (2026-11-25). Expects: $review (theirs or null). --}}
@if ($review === null)
    <span class="badge text-bg-light border" data-my-state="pending">{{ __('proceeding.sitting.ok_pending') }}</span>
@else
    <span class="badge text-bg-success" data-my-state="agreed">{{ __('proceeding.sitting.agreed_short') }}</span>
@endif
