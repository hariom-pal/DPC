@extends('layouts.admin')

@section('title', __('admin.promotion_rules.add'))

@section('content')
    @php
        $val = fn (string $key, $default = null) => old($key, $default);
        // The line a new version starts from: the rule in force's own, or — for a rule
        // recorded before with year-wise lines — its first year's.
        $line = fn (string $field) => $current === null ? null
            : ($current->isOneLine() ? $current->{$field} : $current->years->firstWhere('years_before', 1)?->{$field});
    @endphp

    <a href="{{ route('admin.service-classes.promotion-rules.index', $class) }}" class="small">&larr; {{ __('admin.promotion_rules.title', ['class' => $class->name_en]) }}</a>
    <h1 class="h4 mb-1">{{ __('admin.promotion_rules.add') }} — {{ $class->name_en }}</h1>
    <p class="text-muted small mb-3">{{ __('admin.promotion_rules.form_intro') }}</p>

    @include('partials.alerts', ['inlineErrors' => true])

    @if ($grades === [])
        <div class="alert alert-warning">
            {{ __('admin.promotion_rules.errors.no_grades', ['year' => $year]) }}
            <a href="{{ route('admin.cr-grades.index') }}">{{ __('admin.cr_grades.title') }}</a>
        </div>
    @endif

    <form method="POST" action="{{ route('admin.service-classes.promotion-rules.store', $class) }}" id="promotion-rule-form">
        @csrf

        <div class="card border-0 shadow-sm mb-3">
            <div class="card-header bg-white"><strong>1. {{ __('admin.promotion_rules.step_which') }}</strong></div>
            <div class="card-body row g-3">
                <div class="col-md-4">
                    <label class="form-label" for="from_class">{{ __('admin.promotion_rules.from_class') }}</label>
                    <select class="form-select @error('from_class') is-invalid @enderror" id="from_class" name="from_class" required>
                        @foreach ($fromClasses as $option)
                            <option value="{{ $option->code }}" @selected($val('from_class', $from) === $option->code)>{{ __('admin.promotion_rules.pair', ['from' => $option->name_en, 'to' => $class->name_en]) }}</option>
                        @endforeach
                    </select>
                    @error('from_class')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="effective_from_year">{{ __('admin.promotion_rules.effective_from_year') }}</label>
                    <input type="number" min="2000" max="2100" class="form-control @error('effective_from_year') is-invalid @enderror" id="effective_from_year" name="effective_from_year" value="{{ $year }}" required>
                    @error('effective_from_year')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-5"><div class="form-text mt-md-4">{{ __('admin.promotion_rules.effective_help') }}</div></div>
                {{-- A band of minimum experience (2026-11-18): blank is the general rule. --}}
                <div class="col-md-4">
                    <label class="form-label" for="max_experience_years">{{ __('admin.promotion_rules.max_experience_years') }}</label>
                    <input type="number" min="1" max="40" class="form-control @error('max_experience_years') is-invalid @enderror" id="max_experience_years" name="max_experience_years" value="{{ old('max_experience_years', request('max_experience_years')) }}">
                    @error('max_experience_years')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-8"><div class="form-text mt-md-4">{{ __('admin.promotion_rules.max_experience_help') }}</div></div>
            </div>
        </div>

        {{-- One line for every CR year (business decision, 2026-12-08): how many CRs a
             DPC takes is the Department Admin's, stated on each Pre-DPC; the rule sets the
             minimum marks and what is mandatory, the same for every one of those years. A
             new version starts from the rule in force (its first year, for a rule recorded
             before with year-wise lines). --}}
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-header bg-white"><strong>2. {{ __('admin.promotion_rules.step_years') }}</strong></div>
            <div class="card-body">
                <p class="small text-muted">{{ __('admin.promotion_rules.one_line_help') }}
                    @if ($grades !== []) {{ __('admin.promotion_rules.grades_available', ['grades' => implode(', ', $grades)]) }} @endif</p>
                {{-- No .table-responsive (2026-12-09): its overflow clipped the searchable
                     marks dropdown inside this one-row table; four columns need no scrolling. --}}
                <div id="cr-line">
                    <table class="table table-sm align-middle">
                        <thead class="table-light"><tr>
                            <th>{{ __('admin.promotion_rules.cr_min_marks') }}</th>
                            <th class="text-center">{{ __('admin.promotion_rules.cr_mandatory') }}</th>
                            <th class="text-center">{{ __('admin.promotion_rules.loyalty_mandatory') }}</th>
                            <th class="text-center">{{ __('admin.promotion_rules.property_mandatory') }}</th>
                        </tr></thead>
                        <tbody>
                            <tr>
                                <td style="min-width: 9rem">
                                    <select class="form-select form-select-sm @error('cr_min_marks') is-invalid @enderror" id="cr_min_marks" name="cr_min_marks" aria-label="{{ __('admin.promotion_rules.cr_min_marks') }}" required>
                                        <option value="">—</option>
                                        @foreach ($grades as $grade)
                                            <option value="{{ $grade }}" @selected((string) $val('cr_min_marks', $line('cr_min_marks')) === (string) $grade)>{{ $grade }}</option>
                                        @endforeach
                                    </select>
                                    @error('cr_min_marks')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                </td>
                                @foreach (['cr_mandatory', 'loyalty_mandatory', 'property_mandatory'] as $field)
                                    <td class="text-center">
                                        <input type="hidden" name="{{ $field }}" value="0">
                                        <input class="form-check-input" type="checkbox" value="1" name="{{ $field }}" id="{{ $field }}"
                                               aria-label="{{ __('admin.promotion_rules.'.$field) }}"
                                               @checked((bool) $val($field, $line($field) ?? true))>
                                    </td>
                                @endforeach
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="form-text">{{ __('admin.promotion_rules.mandatory_help') }}</div>
            </div>
        </div>

        <div class="card border-0 shadow-sm mb-3">
            <div class="card-header bg-white"><strong>3. {{ __('admin.promotion_rules.step_marks') }}</strong></div>
            <div class="card-body row g-3">
                {{-- No qualifying total (business decision, 2026-12-08): it is a total of the
                     CRs a DPC takes, so the Department Admin states it with them on the Pre-DPC. --}}
                {{-- Super seat (UAT, 2026-11-02): Yes/No first; the grade only for Yes. --}}
                @php
                    $superApplicable = (string) $val('super_seat_applicable', $current?->super_seat_grade !== null ? '1' : '0');
                @endphp
                <div class="col-md-4">
                    <span class="form-label d-block">{{ __('admin.promotion_rules.super_seat_applicable') }}</span>
                    @foreach (['1' => __('ui.yes'), '0' => __('ui.no')] as $value => $label)
                        <label class="form-check form-check-inline">
                            <input class="form-check-input @error('super_seat_applicable') is-invalid @enderror" type="radio" name="super_seat_applicable" value="{{ $value }}" required
                                   @checked($superApplicable === (string) $value)>
                            {{ $label }}
                        </label>
                    @endforeach
                    @error('super_seat_applicable')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    <div class="mt-2" data-show-when="super_seat_applicable=1">
                        <label class="form-label" for="super_seat_grade">{{ __('admin.promotion_rules.super_seat_grade') }}</label>
                        <select class="form-select @error('super_seat_grade') is-invalid @enderror" id="super_seat_grade" name="super_seat_grade">
                            <option value="">—</option>
                            @foreach ($grades as $grade)
                                <option value="{{ $grade }}" @selected((string) $val('super_seat_grade', $current?->super_seat_grade) === (string) $grade)>{{ $gradeLabels[$grade] ?? $grade }}</option>
                            @endforeach
                        </select>
                        @error('super_seat_grade')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <div class="form-text">{{ __('admin.promotion_rules.super_seat_help') }}</div>
                    </div>
                </div>
                {{-- The tribal posting bonus (2026-11-01): Yes/No, then — for Yes — the points and
                     the Grade Master grades it is given at. A new version starts from the rule in
                     force; a rule recorded before carried "not at the highest or lowest grade",
                     and that reading is the starting tick. --}}
                @php
                    $tribalApplicable = (string) $val('tribal_bonus_applicable', $current === null ? '0' : ($current->tribal_bonus_applicable ? '1' : '0'));
                    // Nothing ticked on a first rule: the Administrator chooses.
                    $tribalDefault = $current === null ? [] : ($current->tribal_bonus_grades
                        ?? array_values(array_filter($grades, fn ($points) => ! $current->tribal_bonus_skips_extremes || ($points !== max($grades) && $points !== min($grades)))));
                    $tribalTicked = array_map('intval', (array) $val('tribal_bonus_grades', $tribalDefault));
                @endphp
                <div class="col-12">
                    <span class="form-label d-block">{{ __('admin.promotion_rules.tribal_applicable') }}</span>
                    @foreach (['1' => __('ui.yes'), '0' => __('ui.no')] as $value => $label)
                        <label class="form-check form-check-inline">
                            <input class="form-check-input @error('tribal_bonus_applicable') is-invalid @enderror" type="radio" name="tribal_bonus_applicable" value="{{ $value }}" required
                                   @checked($tribalApplicable === (string) $value)>
                            {{ $label }}
                        </label>
                    @endforeach
                    @error('tribal_bonus_applicable')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-3" data-show-when="tribal_bonus_applicable=1">
                    <label class="form-label" for="tribal_bonus">{{ __('admin.promotion_rules.tribal_bonus') }}</label>
                    <input type="number" min="1" max="10" class="form-control @error('tribal_bonus') is-invalid @enderror" id="tribal_bonus" name="tribal_bonus" value="{{ $val('tribal_bonus', $current !== null && $current->tribal_bonus > 0 ? $current->tribal_bonus : '') }}">
                    @error('tribal_bonus')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">{{ __('admin.promotion_rules.tribal_help') }}</div>
                </div>
                <div class="col-md-9" data-show-when="tribal_bonus_applicable=1">
                    <span class="form-label d-block">{{ __('admin.promotion_rules.tribal_grades') }}</span>
                    @foreach ($grades as $grade)
                        <label class="form-check form-check-inline">
                            <input class="form-check-input @error('tribal_bonus_grades') is-invalid @enderror" type="checkbox" name="tribal_bonus_grades[]" value="{{ $grade }}"
                                   @checked(in_array((int) $grade, $tribalTicked, true))>
                            {{ $gradeLabels[$grade] ?? $grade }}
                        </label>
                    @endforeach
                    @error('tribal_bonus_grades')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    @error('tribal_bonus_grades.*')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    <div class="form-text">{{ __('admin.promotion_rules.tribal_grades_help') }}</div>
                </div>
                {{-- "Appointed in this year" (2026-11-18): ends the years asked for, not Unfit. --}}
                <div class="col-12">
                    <span class="form-label d-block">{{ __('admin.promotion_rules.appointed_year_is_fit') }}</span>
                    @foreach (['1' => __('ui.yes'), '0' => __('ui.no')] as $value => $label)
                        <label class="form-check form-check-inline">
                            <input class="form-check-input" type="radio" name="appointed_year_is_fit" value="{{ $value }}" required
                                   @checked((string) old('appointed_year_is_fit', (int) ($current?->appointed_year_is_fit ?? false)) === $value)>
                            {{ $label }}
                        </label>
                    @endforeach
                    <div class="form-text">{{ __('admin.promotion_rules.appointed_year_help') }}</div>
                </div>
                <div class="col-12">
                    <label class="form-label" for="remarks">{{ __('ui.remarks') }}</label>
                    <textarea class="form-control" id="remarks" name="remarks" rows="2" maxlength="2000">{{ $val('remarks') }}</textarea>
                </div>
            </div>
        </div>

        <button class="btn btn-success">{{ __('admin.promotion_rules.save') }}</button>
        <a href="{{ route('admin.service-classes.promotion-rules.index', $class) }}" class="btn btn-outline-secondary">{{ __('ui.cancel') }}</a>
    </form>
@endsection

@push('scripts')
    {{-- Points and grades show only for "Yes": the shared ask-only-when-it-applies script. --}}
    <script src="@versioned('js/forms/dpc-employee-details.js')" defer></script>
@endpush
