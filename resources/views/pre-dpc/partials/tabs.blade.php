{{-- The Pre-DPC in tabs (business decision, 2026-12-08), so no one form grows long:
     the exercise itself and its Vacancy Management, both the Department Admin's. --}}
@php
    $detailsUrl = $proposal->status->isEditable() && auth()->user()->can('update', $proposal)
        ? route('pre-dpc.edit', $proposal)
        : route('pre-dpc.show', $proposal);
    $tabs = [
        'details' => [__('predpc.tabs.details'), $detailsUrl],
    ];
    // Vacancy Management for the Promotion To Post and the DPC year: the record once
    // it exists; opening it is the Department Admin's (2026-12-08).
    $vacancyRecord = $proposal->promotionToPost !== null && $proposal->dpc_year !== null
        ? app(\App\Domain\Dpc\Services\VacancyMasterService::class)->current($proposal->department_id, $proposal->promotionToPost->name, (int) $proposal->dpc_year)
        : null;
    $vacancyOpenable = $proposal->promotionToPost !== null
        && (($proposal->status->value === 'approved' && $proposal->isActive()) || in_array($proposal->status->value, ['draft', 'returned', 'submitted'], true))
        // Its Department Admin, or its allotted AO or AH (2026-12-08: not a posting).
        && (auth()->user()?->can('view', $proposal) ?? false);
@endphp
<ul class="nav nav-tabs mb-3" id="pre-dpc-tabs" role="tablist">
    @foreach ($tabs as $key => [$label, $url])
        <li class="nav-item">
            <a class="nav-link @if ($active === $key) active @endif" @if ($active === $key) aria-current="page" @endif
               href="{{ $url }}" data-pre-dpc-tab="{{ $key }}">{{ $label }}</a>
        </li>
    @endforeach
    @if ($vacancyOpenable)
        <li class="nav-item">
            <form method="POST" action="{{ route('vacancy-management.pre-dpc', $proposal) }}" class="m-0">
                @csrf
                <button class="nav-link @if ($active === 'vacancy') active @endif" data-pre-dpc-tab="vacancy">{{ __('predpc.tabs.vacancy') }}</button>
            </form>
        </li>
    @endif
</ul>
