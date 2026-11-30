{{-- The CGPSC Chairman's dashboard (MoM of 27 November 2026, point 6): Pending for
     Allotment; Allotted — In Process or Completed; and Cancelled. Expects: $board
     (ChairmanAllotmentBoard::lists()). --}}
<div class="card border-0 shadow-sm mb-3" id="chairman-board">
    <div class="card-body">
        <ul class="nav nav-tabs mb-3" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link active" data-bs-toggle="tab" data-bs-target="#board-pending" type="button" role="tab" id="board-pending-tab">
                    {{ __('cgpsc.board.pending') }} <span class="badge text-bg-warning">{{ $board['pending']->count() }}</span>
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" data-bs-toggle="tab" data-bs-target="#board-allotted" type="button" role="tab" id="board-allotted-tab">
                    {{ __('cgpsc.board.allotted') }} <span class="badge text-bg-secondary">{{ $board['in_process']->count() + $board['completed']->count() }}</span>
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" data-bs-toggle="tab" data-bs-target="#board-cancelled" type="button" role="tab" id="board-cancelled-tab">
                    {{ __('cgpsc.board.cancelled') }} <span class="badge text-bg-light border">{{ $board['cancelled']->count() }}</span>
                </button>
            </li>
        </ul>
        <div class="tab-content">
            <div class="tab-pane fade show active" id="board-pending" role="tabpanel">
                @include('cgpsc._chairman-board-table', ['rows' => $board['pending'], 'list' => 'pending'])
            </div>
            <div class="tab-pane fade" id="board-allotted" role="tabpanel">
                <ul class="nav nav-pills nav-sm mb-2" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active py-1" data-bs-toggle="pill" data-bs-target="#board-in-process" type="button" role="tab">
                            {{ __('cgpsc.board.in_process') }} <span class="badge text-bg-light border">{{ $board['in_process']->count() }}</span>
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link py-1" data-bs-toggle="pill" data-bs-target="#board-completed" type="button" role="tab">
                            {{ __('cgpsc.board.completed') }} <span class="badge text-bg-light border">{{ $board['completed']->count() }}</span>
                        </button>
                    </li>
                </ul>
                <div class="tab-content">
                    <div class="tab-pane fade show active" id="board-in-process" role="tabpanel">
                        @include('cgpsc._chairman-board-table', ['rows' => $board['in_process'], 'list' => 'in_process'])
                    </div>
                    <div class="tab-pane fade" id="board-completed" role="tabpanel">
                        @include('cgpsc._chairman-board-table', ['rows' => $board['completed'], 'list' => 'completed'])
                    </div>
                </div>
            </div>
            <div class="tab-pane fade" id="board-cancelled" role="tabpanel">
                @include('cgpsc._chairman-board-table', ['rows' => $board['cancelled'], 'list' => 'cancelled'])
            </div>
        </div>
    </div>
</div>
