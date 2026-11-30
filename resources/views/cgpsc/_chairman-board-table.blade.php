{{-- One list of the CGPSC Chairman's dashboard. Expects: $rows, $list, $board. --}}
<div class="table-responsive" data-board-list="{{ $list }}">
    <table class="table table-sm align-middle small mb-0">
        <thead>
            <tr>
                <th>{{ __('ui.sn') }}</th><th>{{ __('ui.department') }}</th><th>{{ __('ui.dpc_p_no') }}</th>
                <th>{{ __('ui.post_from') }}</th><th>{{ __('ui.post_to') }}</th>
                @if ($list !== 'pending')<th>{{ __('cgpsc.allotments.index.dpc_allotted_to') }}</th><th>{{ __('cgpsc.allotments.index.complete_by') }}</th>@endif
                <th></th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $index => $proposal)
                @php($current = $board['allotments'][$proposal->id] ?? null)
                <tr data-board-row="{{ $proposal->uuid }}">
                    <td>{{ $index + 1 }}</td>
                    <td>{{ $proposal->department->name }}</td>
                    <td class="font-monospace">{{ $proposal->dpc_code ?? '—' }}</td>
                    <td>{{ $proposal->promotionFromPost->name }}</td>
                    <td>{{ $proposal->promotionToPost->name }}</td>
                    @if ($list !== 'pending')
                        <td>{{ $current?->allottee?->name ?? '—' }}</td>
                        <td>{{ $current?->complete_by?->format('d/m/Y') ?? '—' }}</td>
                    @endif
                    <td class="text-end">
                        <a href="{{ route('cgpsc.allotments.index') }}" class="btn btn-outline-primary btn-sm">{{ $list === 'pending' ? __('cgpsc.allotments.index.allot') : __('ui.view') }}</a>
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="text-center text-muted py-3">{{ __('cgpsc.board.empty') }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
