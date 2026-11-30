{{-- The Karyawahi to make (MoM of 27 November 2026, point 13): each sitting whose DPC
     Chairman pressed Karyawahi Vivran. The Secretary, CGPSC generates it; then every
     member signs, and the result is approved after. Expects: $karyavahi. --}}
<div class="card border-0 shadow-sm mb-3" id="secretary-karyavahi">
    <div class="card-body">
        <h2 class="h6">{{ __('proceeding.karyavahi.secretary_heading') }} <span class="badge text-bg-primary">{{ $karyavahi->count() }}</span></h2>
        <p class="small text-muted">{{ __('proceeding.karyavahi.secretary_help') }}</p>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>{{ __('dpc.secretary.department') }}</th><th>{{ __('dpc.secretary.dpc') }}</th><th>{{ __('proceeding.karyavahi.requested') }}</th><th class="text-end">{{ __('ui.actions') }}</th></tr></thead>
                <tbody>
                    @forelse ($karyavahi as $entry)
                        <tr data-karyavahi="{{ $entry['proceeding']->uuid }}">
                            <td>{{ $entry['proceeding']->proposal->department?->name }}</td>
                            <td>{{ $entry['proceeding']->proposal->dpc_code ?? $entry['proceeding']->proposal->citation() }}</td>
                            <td>{{ $entry['request']?->requester?->name ?? '—' }} · {{ $entry['request']?->requested_at?->format('d-m-Y H:i') }}</td>
                            <td class="text-end">
                                <form method="POST" action="{{ route('result-documents.generate', $entry['proceeding']) }}" class="m-0">
                                    @csrf<button class="btn btn-primary btn-sm" id="secretary-generate-{{ $entry['proceeding']->uuid }}">{{ __('proceeding.karyavahi.generate') }}</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="text-center text-muted py-3">{{ __('proceeding.karyavahi.none_to_generate') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
