{{-- The Pre-DPC in tabs (business decision, 2026-12-08), so no one form grows long:
     the exercise itself, its Vacancy Management and its AO / AH allotment, all the
     Department Admin's. --}}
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
    // Pending until the record is ready to go with the Pre-DPC, as the AO / AH tab
    // shows its allotment (2026-12-14): the same check the send makes.
    // Once the Pre-DPC has gone, a record that exists has gone with it.
    $vacancies = app(\App\Domain\Dpc\Services\VacancyMasterService::class);
    $vacancyPending = $vacancyOpenable && ($vacancies->recordForPreDpc($proposal) === null
        || (in_array($proposal->status->value, ['draft', 'returned'], true) && $vacancies->submissionBlockers($proposal) !== []));
    // Its AO and AH, allotted by its own Department Admin (2026-12-09: a tab beside
    // Vacancy Management, so the allotment is found from the Pre-DPC itself).
    $viewer = auth()->user();
    $allotmentUrl = $viewer !== null
        && $proposal->status->value !== 'cancelled'
        && app(\App\Domain\UserManagement\Services\DepartmentUserAuthority::class)->isDepartmentAdmin($viewer)
        && (int) $viewer->department_id === (int) $proposal->department_id
        ? route('department.allotments.pre-dpc.edit', $proposal)
        : null;
    $allotted = $allotmentUrl !== null && app(\App\Domain\Allotment\Services\ProposalAllotmentService::class)->current($proposal) !== null;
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
                <button class="nav-link @if ($active === 'vacancy') active @endif" data-pre-dpc-tab="vacancy">{{ __('predpc.tabs.vacancy') }}
                    <span class="badge {{ $vacancyPending ? 'text-bg-warning' : 'text-bg-success' }} ms-1" data-vacancy-state="{{ $vacancyPending ? 'pending' : 'complete' }}">{{ $vacancyPending ? __('predpc.tabs.vacancy_pending') : __('predpc.tabs.vacancy_complete') }}</span></button>
            </form>
        </li>
    @endif
    @if ($allotmentUrl !== null)
        <li class="nav-item">
            <a class="nav-link @if ($active === 'allotment') active @endif" @if ($active === 'allotment') aria-current="page" @endif
               href="{{ $allotmentUrl }}" data-pre-dpc-tab="allotment">{{ __('predpc.tabs.allotment') }}
                <span class="badge {{ $allotted ? 'text-bg-success' : 'text-bg-warning' }} ms-1">{{ $allotted ? __('predpc.tabs.allotted') : __('predpc.tabs.not_allotted') }}</span></a>
        </li>
    @endif
    {{-- The AO's Accept Pre-DPC tab (2026-12-16): Agree on each section, then accept. --}}
    @if (auth()->user()?->can('approve', $proposal) || auth()->user()?->can('return', $proposal))
        <li class="nav-item">
            <a class="nav-link @if ($active === 'accept') active @endif" @if ($active === 'accept') aria-current="page" @endif
               href="{{ route('pre-dpc.accept', $proposal) }}" data-pre-dpc-tab="accept">{{ __('predpc.tabs.accept') }}</a>
        </li>
    @endif
    {{-- The only place it is sent to the AO (2026-12-15). --}}
    @can('submit', $proposal)
        <li class="nav-item">
            <a class="nav-link @if ($active === 'send') active @endif" @if ($active === 'send') aria-current="page" @endif
               href="{{ route('pre-dpc.send', $proposal) }}" data-pre-dpc-tab="send">{{ __('predpc.tabs.send') }}</a>
        </li>
    @endcan
</ul>
