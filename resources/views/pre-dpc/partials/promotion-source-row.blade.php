{{--
    One Promotion From Post on a Pre-DPC.

    `$index` is a row number rather than an id: the rows are replaced wholesale on
    save, and `__INDEX__` in the template below is substituted by the Add button.

    **The Pay Scale and Class shown are this post's own** — not the post being
    promoted into. Promotion eligibility is judged on the officer's current post,
    so the feeder's scale and class are what a reader needs beside it.
--}}
@php
    $postId = (int) ($row['promotion_from_post_id'] ?? 0);
    $attributes = $postId > 0 ? ($derived[$postId] ?? null) : null;
@endphp

<tr class="promotion-source-row">
    <td>
        <label class="visually-hidden" for="source-{{ $index }}-post">{{ __('predpc.form.promotion_from_post') }}</label>
        <select class="form-select form-select-sm source-post @error("promotion_sources.{$index}.promotion_from_post_id") is-invalid @enderror"
                id="source-{{ $index }}-post"
                name="promotion_sources[{{ $index }}][promotion_from_post_id]" required>
            <option value="">{{ __('ui.select') }}</option>
            {{-- The Promotion To Post is never offered here (2026-10-29). --}}
            @foreach ($posts as $post)
                @continue($post->id === (int) ($toPostId ?? 0) && $postId !== $post->id)
                <option value="{{ $post->id }}" @selected($postId === $post->id)>{{ $post->name }}</option>
            @endforeach
        </select>
        @error("promotion_sources.{$index}.promotion_from_post_id")
            <div class="invalid-feedback d-block">{{ $message }}</div>
        @enderror
        {{-- This post's seniority list, uploaded as the Pre-DPC is filled in (MoM of
             27 November 2026, point 1). --}}
        @php
            $sourceList = $postId > 0 && isset($proposal) && $proposal->exists
                ? $proposal->seniorityLists->first(fn ($l) => $l->kind === 'from' && (int) $l->department_post_id === $postId)
                : null;
        @endphp
        <label class="form-label small mb-0 mt-2" for="source-{{ $index }}-seniority">{{ __('predpc.seniority.kind_from') }}: {{ __('predpc.seniority.heading') }}{!! $sourceList ? '' : ' <span class="text-danger">*</span>' !!}</label>
        <input type="file" accept="application/pdf,.pdf" class="form-control form-control-sm @error("promotion_sources.{$index}.seniority_list") is-invalid @enderror"
               id="source-{{ $index }}-seniority" name="promotion_sources[{{ $index }}][seniority_list]" data-source-seniority>
        @error("promotion_sources.{$index}.seniority_list")<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
        @if ($sourceList)
            <div class="form-text" data-source-seniority-current>{{ __('predpc.form.rules_document_current') }} <a href="{{ route('pre-dpc.seniority-list', [$proposal, $sourceList]) }}">{{ $sourceList->original_name }}</a></div>
        @endif
    </td>

    {{-- Filled in by public/js/forms/pre-dpc-exercise.js as the post changes, and
         rendered server-side here so it is correct with JavaScript disabled. --}}
    <td class="small source-attributes">
        @if ($attributes === null)
            <span class="text-body-secondary">{{ __('predpc.form.select_a_post_first') }}</span>
        @else
            <span class="d-block">{{ __('ui.pay_scale') }}: <strong>{{ $attributes->payScaleLabel ?? '—' }}</strong></span>
            <span class="d-block">{{ __('ui.class') }}: <strong>{{ $attributes->classLevel->label() }}</strong></span>
        @endif
    </td>

    <td>
        <label class="visually-hidden" for="source-{{ $index }}-share">{{ __('predpc.form.share') }}</label>
        <div class="input-group input-group-sm">
            <input type="number" min="0" max="100" step="1" inputmode="numeric" data-whole-number
                   class="form-control @error("promotion_sources.{$index}.promotion_percentage") is-invalid @enderror"
                   id="source-{{ $index }}-share"
                   name="promotion_sources[{{ $index }}][promotion_percentage]"
                   value="{{ (fn ($v) => is_numeric($v) && (float) $v == (int) $v ? (int) $v : $v)($row['promotion_percentage'] ?? '100') }}" required>
            <span class="input-group-text">%</span>
        </div>
        @error("promotion_sources.{$index}.promotion_percentage")
            <div class="invalid-feedback d-block">{{ $message }}</div>
        @enderror
    </td>

    <td>
        <label class="visually-hidden" for="source-{{ $index }}-experience">{{ __('predpc.form.min_experience') }}</label>
        <div class="input-group input-group-sm">
            <input type="number" min="0" max="40" step="1" inputmode="numeric" data-whole-number
                   class="form-control @error("promotion_sources.{$index}.min_experience_years") is-invalid @enderror"
                   id="source-{{ $index }}-experience"
                   name="promotion_sources[{{ $index }}][min_experience_years]"
                   value="{{ $row['min_experience_years'] ?? 5 }}" required>
            {{-- Always years (business decision, 2026-12-08): no Years / Months choice. --}}
            <span class="input-group-text">{{ \App\Domain\Master\Enums\ExperienceUnit::Years->label() }}</span>
        </div>
        @error("promotion_sources.{$index}.min_experience_years")
            <div class="invalid-feedback d-block">{{ $message }}</div>
        @enderror
    </td>

    {{-- How many CRs this DPC takes (business decision, 2026-12-08): the CGPSC
         Admin's promotion rule gives one line of requirements for each of them. --}}
    <td>
        <label class="visually-hidden" for="source-{{ $index }}-cr-years">{{ __('predpc.form.cr_years') }}</label>
        <input type="number" min="1" max="{{ \App\Domain\Master\Requests\RecordPromotionCrRuleRequest::MAX_YEARS }}" step="1" inputmode="numeric" data-whole-number
               class="form-control form-control-sm @error("promotion_sources.{$index}.cr_years") is-invalid @enderror"
               id="source-{{ $index }}-cr-years"
               name="promotion_sources[{{ $index }}][cr_years]"
               value="{{ $row['cr_years'] ?? '' }}" required>
        @error("promotion_sources.{$index}.cr_years")
            <div class="invalid-feedback d-block">{{ $message }}</div>
        @enderror
    </td>

    {{-- The qualifying total of those CRs' marks (business decision, 2026-12-08):
         the Department Admin's, beside the count it is a total of. --}}
    <td>
        <label class="visually-hidden" for="source-{{ $index }}-qualifying-total">{{ __('predpc.form.qualifying_total') }}</label>
        <input type="number" min="1" max="1000" step="1" inputmode="numeric" data-whole-number
               class="form-control form-control-sm @error("promotion_sources.{$index}.qualifying_total") is-invalid @enderror"
               id="source-{{ $index }}-qualifying-total"
               name="promotion_sources[{{ $index }}][qualifying_total]"
               value="{{ $row['qualifying_total'] ?? '' }}" required>
        @error("promotion_sources.{$index}.qualifying_total")
            <div class="invalid-feedback d-block">{{ $message }}</div>
        @enderror
    </td>

    {{-- Item 11 (2026-08-26): a feeder may accept any of several qualifications.
         Selecting none is a real answer — a feeder may impose no qualification
         beyond holding the Promotion From Post — so there is no "none" option to
         choose; an empty selection is that answer. --}}
    <td>
        <label class="visually-hidden" for="source-{{ $index }}-qualification">{{ __('predpc.form.min_qualification') }}</label>
        @php $selectedQualifications = array_map('intval', (array) ($row['qualification_ids'] ?? [])); @endphp
        {{-- A dropdown of checkboxes with a filter box, not a ctrl-click list:
             public/js/multiselect-dropdown.js enhances any <select multiple>
             carrying `data-multiselect`. The select itself is unchanged — same
             name, same `[]`, same options, same posted payload — so with the
             script blocked this is still the multi-select it always was. --}}
        <select class="form-select form-select-sm" id="source-{{ $index }}-qualification"
                name="promotion_sources[{{ $index }}][qualification_ids][]"
                size="4"
                multiple
                data-multiselect
                data-multiselect-none="{{ __('ui.multiselect_none') }}"
                data-multiselect-count="{{ __('ui.multiselect_count') }}"
                data-multiselect-no-match="{{ __('ui.multiselect_no_match') }}"
                data-multiselect-clear="{{ __('ui.clear') }}"
                data-multiselect-done="{{ __('ui.multiselect_done') }}"
                data-multiselect-search="{{ __('ui.multiselect_search') }}">
            @foreach ($qualifications as $qualification)
                <option value="{{ $qualification->id }}"
                    @selected(in_array($qualification->id, $selectedQualifications, true))>{{ $qualification->name_en }}</option>
            @endforeach
        </select>
        <div class="form-text small">{{ __('predpc.form.qualifications_hint') }}</div>
        @error("promotion_sources.{$index}.qualification_ids")
            <div class="text-danger small mt-1">{{ $message }}</div>
        @enderror
    </td>

    <td class="text-end">
        <button type="button" class="btn btn-outline-danger btn-sm remove-promotion-source"
                aria-label="{{ __('predpc.form.remove_source') }}">{{ __('ui.remove') }}</button>
    </td>
</tr>
