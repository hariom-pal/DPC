@extends('layouts.portal')
@section('title', __('candidate.verification.final_list.title'))
@section('content')
    @include('candidate-verification.partials.shell-start', ['signedIn' => true])
    {{-- The final result list of the candidate's DPC, once the Commission approved it
         (MoM of 27 November 2026, point 10). --}}
    <div class="mb-3"><a href="{{ route('candidate-verification.dashboard') }}" class="badge text-bg-light border text-decoration-none p-2">{{ __('candidate.verification.actions.back') }}</a></div>
    <h2 class="h6 mb-1">{{ __('candidate.verification.final_list.title') }}</h2>
    <p class="small text-body-secondary mb-2">
        {{ \App\Domain\CandidateVerification\Services\CandidateRecordView::reference($row->proposal) }}
        @if ($list['approved_at']) · {{ __('candidate.verification.final_list.approved_on', ['date' => $list['approved_at']->format('d-m-Y')]) }} @endif
    </p>
    @php($cirService = app(\App\Domain\Proceeding\Services\CirRemarkService::class))
    <div class="gov-card p-0 table-responsive" id="final-list">
        <table class="table table-sm align-middle mb-0">
            <thead><tr>
                <th>{{ __('ui.sn') }}</th><th>{{ __('ui.name') }}</th><th>{{ __('ui.category') }}</th>
                <th>{{ __('candidate.verification.final_list.list') }}</th><th>{{ __('candidate.verification.final_list.status') }}</th><th>{{ __('candidate.verification.final_list.cir_reason') }}</th>
            </tr></thead>
            <tbody>
                @foreach ($list['results'] as $result)
                    @php($status = $result->status())
                    <tr data-final-row="{{ $result->sn }}" @if ($result->employee_number !== null && $result->employee_number === $row->employee_number) class="table-primary" @endif>
                        <td>{{ $result->sn }}</td>
                        <td>{{ $result->officer_name }}</td>
                        <td>{{ $result->reservation_category_code }}</td>
                        <td>{{ $result->list_type->label() }}</td>
                        <td>{{ $status->label() }}</td>
                        <td class="small">
                            @if ($status === \App\Domain\Eligibility\Enums\RemarkCode::Circulation)
                                @foreach ($cirService->departmentReasons($result) as $reason)<div>• {{ $reason }}</div>@endforeach
                                @if ($cirRemark = $list['cir']->get($result->id))
                                    <div class="mt-1" data-final-cir="{{ $result->sn }}"><span class="text-body-secondary">{{ __('proceeding.cir.chairman_remark') }}:</span> <span class="text-break" style="white-space: pre-line">{{ $cirRemark->remarks }}</span></div>
                                @endif
                            @else
                                —
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @include('candidate-verification.partials.shell-end')
@endsection
