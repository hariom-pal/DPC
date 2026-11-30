{{-- The seniority lists (MoM of 27 November 2026, point 1): of the post promoted to, and
     of each post promoted from. All are required before the Pre-DPC is submitted; the
     candidates read them in their login. Uploaded here by whoever may edit the Pre-DPC.
     Expects: $proposal. --}}
@php
    $requiredLists = $proposal->requiredSeniorityLists();
    $mayUpload = auth()->user()?->can('update', $proposal) ?? false;
@endphp
<div class="card border-0 shadow-sm mb-3" id="seniority-lists">
    <div class="card-body">
        <h2 class="h6 mb-1">{{ __('predpc.seniority.heading') }}</h2>
        <p class="small text-muted mb-2">{{ __('predpc.seniority.help') }}</p>
        @error('seniority_list')<div class="alert alert-danger py-2">{{ $message }}</div>@enderror
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>{{ __('predpc.seniority.list') }}</th><th>{{ __('predpc.seniority.post') }}</th><th>{{ __('predpc.seniority.file') }}</th>@if ($mayUpload)<th></th>@endif</tr></thead>
                <tbody>
                    @forelse ($requiredLists as $required)
                        <tr data-seniority-row="{{ $required['kind'] }}-{{ $required['post']->id }}">
                            <td>{{ __('predpc.seniority.kind_'.$required['kind']) }} <span class="text-danger">*</span></td>
                            <td>{{ $required['post']->name }}</td>
                            <td>
                                @if ($required['list'])
                                    <a href="{{ route('pre-dpc.seniority-list', [$proposal, $required['list']]) }}">{{ $required['list']->original_name }}</a>
                                @else
                                    <span class="badge text-bg-warning" data-seniority-missing>{{ __('predpc.seniority.not_uploaded') }}</span>
                                @endif
                            </td>
                            @if ($mayUpload)
                                <td>
                                    <form method="POST" action="{{ route('pre-dpc.seniority-lists.store', $proposal) }}" enctype="multipart/form-data" class="d-flex gap-1">
                                        @csrf
                                        <input type="hidden" name="kind" value="{{ $required['kind'] }}">
                                        <input type="hidden" name="department_post_id" value="{{ $required['post']->id }}">
                                        <input type="file" name="seniority_list" accept="application/pdf,.pdf" class="form-control form-control-sm" required>
                                        <button class="btn btn-outline-primary btn-sm text-nowrap">{{ $required['list'] ? __('predpc.seniority.replace') : __('predpc.seniority.upload') }}</button>
                                    </form>
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="4" class="text-muted small">{{ __('predpc.seniority.no_posts') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
