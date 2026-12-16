{{-- The sanctioned posts split by the Pre-DPC's recruitment terms (2026-12-16): shown
     on the form, never entered. Direct = floor(Total x Direct% / 100), Promotion = the
     rest — the same sum the server makes (VacancyMasterService::sanctionedSplit()).
     Expects: $position, $sanctioned. --}}
@php
    $splitTerms = app(\App\Domain\Dpc\Services\VacancyMasterService::class)->sanctionedSplit($position, (int) old('sanctioned_total', $sanctioned?->sanctioned_total ?? 0));
@endphp
@if ($splitTerms !== null)
    @php
        $pctText = fn (float $pct): string => rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.');
        $hasTotal = old('sanctioned_total', $sanctioned?->sanctioned_total) !== null && old('sanctioned_total', $sanctioned?->sanctioned_total) !== '';
    @endphp
    <div class="col-sm-6 col-lg-3">
        <label class="form-label small" for="sanctioned_direct">{{ __('vacancymaster.sanctioned.by_direct', ['pct' => $pctText($splitTerms['direct_pct'])]) }}</label>
        <input type="text" class="form-control form-control-sm" id="sanctioned_direct" value="{{ $hasTotal ? $splitTerms['direct'] : '' }}" readonly tabindex="-1"
               data-sanctioned-split="direct" data-direct-pct="{{ $splitTerms['direct_pct'] }}">
    </div>
    <div class="col-sm-6 col-lg-3">
        <label class="form-label small" for="sanctioned_promotion">{{ __('vacancymaster.sanctioned.by_promotion', ['pct' => $pctText($splitTerms['promotion_pct'])]) }}</label>
        <input type="text" class="form-control form-control-sm" id="sanctioned_promotion" value="{{ $hasTotal ? $splitTerms['promotion'] : '' }}" readonly tabindex="-1"
               data-sanctioned-split="promotion">
    </div>
    @push('scripts')
        <script src="@versioned('js/sanctioned-split.js')" defer></script>
    @endpush
@else
    {{-- No Pre-DPC found for this post and year: said so, rather than a split on a
         guessed percentage. --}}
    <div class="col-lg-6">
        <div class="form-text mt-lg-4 text-warning-emphasis" id="sanctioned-split-unavailable">{{ __('vacancymaster.sanctioned.split_unavailable') }}</div>
    </div>
@endif
