{{-- One rule, as it reads: counts, marks, and its one line (or, for a rule recorded before, the year-wise table for a DPC of $dpcYear). --}}
<dl class="row small mb-2">
    {{-- The band of minimum experience, and "appointed in this year" (2026-11-18). --}}
    <dt class="col-sm-5">{{ __('admin.promotion_rules.max_experience_years') }}</dt>
    <dd class="col-sm-7" data-experience-band>{{ $rule->max_experience_years === null ? __('admin.promotion_rules.band_general') : __('admin.promotion_rules.band', ['years' => $rule->max_experience_years]) }}</dd>
    @if ($rule->appointed_year_is_fit)
        <dt class="col-sm-5"></dt>
        <dd class="col-sm-7" data-appointed-fit>{{ __('admin.promotion_rules.appointed_fit') }}</dd>
    @endif
    <dt class="col-sm-5">{{ __('admin.promotion_rules.counts') }}</dt>
    <dd class="col-sm-7" data-counts>{{ $rule->isOneLine() ? __('admin.promotion_rules.counts_per_dpc') : __('admin.promotion_rules.counts_value', ['cr' => $rule->cr_years, 'loyalty' => $rule->loyalty_years, 'property' => $rule->property_years]) }}</dd>
    <dt class="col-sm-5">{{ __('admin.promotion_rules.qualifying_total') }}</dt>
    <dd class="col-sm-7" data-qualifying-total>{{ $rule->qualifying_total ?? __('admin.promotion_rules.counts_per_dpc') }}@if ($rule->qualifying_average !== null) <span class="text-muted">({{ __('admin.promotion_rules.qualifying_average') }}: {{ rtrim(rtrim((string) $rule->qualifying_average, '0'), '.') }})</span>@endif</dd>
    <dt class="col-sm-5">{{ __('admin.promotion_rules.super_seat_grade') }}</dt>
    <dd class="col-sm-7">{{ $rule->super_seat_grade ?? __('admin.promotion_rules.none') }}</dd>
    <dt class="col-sm-5">{{ __('admin.promotion_rules.tribal_bonus') }}</dt>
    <dd class="col-sm-7" data-tribal-bonus>
        @if ($rule->tribal_bonus === 0)
            {{ __('admin.promotion_rules.no_bonus') }}
        @else
            {{ __('admin.promotion_rules.tribal_value_'.($rule->tribal_bonus_basis === 'officer' ? 'officer' : 'year'), ['bonus' => $rule->tribal_bonus]) }}@if ($rule->tribal_bonus_basis !== 'officer' && $rule->tribal_bonus_grades !== null) — {{ __('admin.promotion_rules.tribal_value_grades', ['grades' => implode(', ', $rule->tribal_bonus_grades)]) }}@elseif ($rule->tribal_bonus_basis !== 'officer' && $rule->tribal_bonus_skips_extremes) — {{ __('admin.promotion_rules.tribal_value_skips') }}@endif
        @endif
    </dd>
</dl>
<div class="table-responsive">
    <table class="table table-sm small align-middle mb-0">
        <thead class="table-light"><tr>
            <th>{{ __('admin.promotion_rules.year') }}</th>
            <th class="text-center">{{ __('admin.promotion_rules.cr_min_marks') }}</th>
            <th class="text-center">{{ __('admin.promotion_rules.cr_mandatory') }}</th>
            <th class="text-center">{{ __('admin.promotion_rules.loyalty_mandatory') }}</th>
            <th class="text-center">{{ __('admin.promotion_rules.property_mandatory') }}</th>
        </tr></thead>
        <tbody>
            {{-- A rule of one line (2026-12-08): the same line for every CR year. --}}
            @if ($rule->isOneLine())
                <tr data-one-line>
                    <td>{{ __('admin.promotion_rules.every_cr_year') }}</td>
                    <td class="text-center">{{ $rule->cr_min_marks ?? '—' }}</td>
                    @foreach (['cr_mandatory', 'loyalty_mandatory', 'property_mandatory'] as $field)
                        <td class="text-center">
                            @if ($rule->{$field})
                                <span class="badge text-bg-primary">{{ __('admin.promotion_rules.mandatory') }}</span>
                            @else
                                <span class="badge text-bg-light border">{{ __('admin.promotion_rules.may_be_missing') }}</span>
                            @endif
                        </td>
                    @endforeach
                </tr>
            @endif
            @foreach ($rule->isOneLine() ? [] : $rule->years as $row)
                <tr>
                    <td>{{ __('admin.promotion_rules.year_label', ['n' => $row->years_before, 'year' => $dpcYear - $row->years_before]) }}</td>
                    <td class="text-center">{{ $row->cr_min_marks ?? '—' }}</td>
                    @foreach (['cr_mandatory' => $rule->cr_years, 'loyalty_mandatory' => $rule->loyalty_years, 'property_mandatory' => $rule->property_years] as $field => $count)
                        <td class="text-center">
                            @if ($row->years_before > $count)
                                <span class="text-muted">—</span>
                            @elseif ($row->{$field})
                                <span class="badge text-bg-primary">{{ __('admin.promotion_rules.mandatory') }}</span>
                            @else
                                <span class="badge text-bg-light border">{{ __('admin.promotion_rules.may_be_missing') }}</span>
                            @endif
                        </td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
