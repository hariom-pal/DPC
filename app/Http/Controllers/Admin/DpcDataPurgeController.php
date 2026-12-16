<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Maintenance\DpcDataPurgeService;
use App\Domain\Maintenance\DpcRecordPurgeService;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Admin → Clear DPC data: `dpc:purge-dpc-data` from the browser (2026-11-02). The
 * page shows what would go; deleting needs the database name typed.
 */
class DpcDataPurgeController extends Controller
{
    public function __construct(
        private readonly DpcDataPurgeService $purge,
        private readonly DpcRecordPurgeService $records,
    ) {}

    public function index(Request $request): View
    {
        // One DPC or Pre-DPC and everything about it (2026-12-16): found by its
        // number, then previewed before anything is deleted.
        $search = mb_substr(trim((string) $request->query('q', '')), 0, 64);
        $kind = (string) $request->query('kind', '');
        $id = (int) $request->query('id', 0);
        $record = null;

        if (in_array($kind, [DpcRecordPurgeService::DPC, DpcRecordPurgeService::PRE_DPC], true) && $id > 0
            && $this->records->describe($kind, $id) !== null) {
            $record = $this->records->plan($kind, $id);
        }

        return view('admin.dpc-data-purge.index', [
            'plan' => $this->purge->plan(),
            'users' => $this->purge->usersPlan(),
            'search' => $search,
            'found' => $this->records->search($search),
            'record' => $record,
        ]);
    }

    public function destroyRecord(Request $request): RedirectResponse
    {
        abort_unless($this->records->allowed(), 403);

        $data = $request->validate([
            'kind' => ['required', 'string', 'in:'.DpcRecordPurgeService::DPC.','.DpcRecordPurgeService::PRE_DPC],
            'id' => ['required', 'integer', 'min:1'],
            'record_confirmation' => ['required', 'string', 'max:128'],
            'scope' => ['required', 'string', 'size:64'],
            'all_dpcs' => ['nullable', 'boolean'],
        ]);

        try {
            $result = $this->records->apply((string) $data['kind'], (int) $data['id'], (string) $data['record_confirmation'], (string) $data['scope'], $request->boolean('all_dpcs'), $request->user());
        } catch (RuntimeException $exception) {
            return back()->withErrors(['record_confirmation' => $exception->getMessage()]);
        }

        return redirect()->route('admin.dpc-data-purge.index')->with('status', __('admin.dpc_data_purge.record.done', [
            'records' => implode('; ', $result['records']),
            'rows' => $result['total'],
            'files' => $result['files']['deleted'],
        ]));
    }

    public function destroy(Request $request): RedirectResponse
    {
        abort_unless($this->purge->allowed(), 403);

        $request->validate(['confirmation' => ['required', 'string', 'max:128'], 'with_users' => ['nullable', 'boolean']]);
        $withUsers = $request->boolean('with_users');

        try {
            $result = $this->purge->apply((string) $request->input('confirmation'), $request->user(), $withUsers);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['confirmation' => $exception->getMessage()]);
        }

        return redirect()->route('admin.dpc-data-purge.index')->with('status', __($withUsers ? 'admin.dpc_data_purge.done_with_users' : 'admin.dpc_data_purge.done', [
            'rows' => $result['total'],
            'files' => $result['files']['deleted'],
            'users' => $result['users'],
        ]));
    }
}
