<?php

declare(strict_types=1);

namespace App\Http\Controllers\Department;

use App\Domain\Authentication\Models\User;
use App\Domain\Identity\Services\SupportingDocumentStore;
use App\Domain\UserManagement\Exceptions\AssignmentRefused;
use App\Domain\UserManagement\Models\AssignmentRequest;
use App\Domain\UserManagement\Models\UserDepartmentAssignment;
use App\Domain\UserManagement\Services\AssignmentRequestService;
use App\Domain\UserManagement\Services\DepartmentUserAuthority;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One AO / AH in more than one department (CGPSC correction list, item 2,
 * 2026-12-06): the Department Admin asks for an officer of another department to
 * hold additional charge here, as AO or AH, with the order. The CGPSC Admin
 * approves (Admin → Transfer and additional-charge requests); on the effective
 * date the officer gains this department and keeps their own. Every rule is
 * AssignmentRequestService's; this is only its screen.
 */
class DepartmentAssignmentRequestController extends Controller
{
    public function __construct(
        private readonly AssignmentRequestService $requests,
        private readonly DepartmentUserAuthority $authority,
        private readonly SupportingDocumentStore $documents,
    ) {}

    public function index(Request $request): View
    {
        $admin = $this->admin($request);
        $departmentId = (int) $admin->department_id;

        return view('department.assignment-requests.index', [
            'department' => $admin->department,
            'requests' => AssignmentRequest::query()
                ->with(['user', 'fromDepartment', 'decidedBy'])
                ->where('to_department_id', $departmentId)
                ->where('type', AssignmentRequest::TYPE_ADDITIONAL_CHARGE)
                ->latest('id')
                ->paginate(25),
            'charges' => UserDepartmentAssignment::query()
                ->with('user')
                ->current()
                ->where('department_id', $departmentId)
                ->where('kind', UserDepartmentAssignment::KIND_ADDITIONAL_CHARGE)
                ->orderBy('id')
                ->get(),
            'roles' => Role::departmentManageable(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $admin = $this->admin($request);

        $data = $request->validate([
            'officer' => ['required', 'string', 'max:255'],
            'role' => ['required', Rule::in(array_map(fn (Role $role): string => $role->value, Role::departmentManageable()))],
            'order_number' => ['required', 'string', 'max:100'],
            'order_date' => ['required', 'date', 'before_or_equal:today'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'order' => ['required', 'file', 'mimes:pdf', 'max:'.(int) config('dpc.documents.max_kb', 10240)],
        ], [], [
            'officer' => __('assignments.field.officer'),
            'role' => __('assignments.field.role'),
            'order_number' => __('assignments.field.order_number'),
            'order_date' => __('assignments.field.order_date'),
            'effective_from' => __('assignments.field.effective_from'),
            'effective_to' => __('assignments.field.effective_to'),
            'order' => __('assignments.field.order'),
        ]);

        $needle = trim($data['officer']);
        $officer = User::query()->where('email', mb_strtolower($needle))->orWhere('mobile', $needle)->first();

        if ($officer === null) {
            return back()->withInput()->withErrors(['officer' => __('assignments.errors.officer_not_found')]);
        }

        try {
            $this->requests->request($admin, $officer, [
                'type' => AssignmentRequest::TYPE_ADDITIONAL_CHARGE,
                'role' => $data['role'],
                'order_number' => $data['order_number'],
                'order_date' => $data['order_date'],
                'effective_from' => $data['effective_from'],
                'effective_to' => $data['effective_to'] ?? null,
                'reason' => $data['reason'] ?? null,
            ], $request->file('order'));
        } catch (AssignmentRefused $e) {
            return back()->withInput()->withErrors(['officer' => $e->getMessage()]);
        }

        return redirect()->route('department.assignment-requests.index')->with('status', __('assignments.submitted'));
    }

    public function cancel(Request $request, AssignmentRequest $assignmentRequest): RedirectResponse
    {
        $admin = $this->admin($request);
        $this->ownDepartment($admin, $assignmentRequest);

        try {
            $this->requests->cancel($assignmentRequest, $admin);
        } catch (AssignmentRefused $e) {
            return back()->withErrors(['request' => $e->getMessage()]);
        }

        return back()->with('status', __('assignments.cancelled'));
    }

    public function end(Request $request, UserDepartmentAssignment $assignment): RedirectResponse
    {
        $admin = $this->admin($request);
        abort_unless((int) $assignment->department_id === (int) $admin->department_id, 404);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']], [], ['reason' => __('assignments.field.reason')]);

        try {
            $this->requests->endAdditionalCharge($assignment, $admin, $data['reason']);
        } catch (AssignmentRefused $e) {
            return back()->withErrors(['request' => $e->getMessage()]);
        }

        return back()->with('status', __('assignments.ended'));
    }

    public function document(Request $request, AssignmentRequest $assignmentRequest): StreamedResponse
    {
        $this->ownDepartment($this->admin($request), $assignmentRequest);

        return $this->documents->download($assignmentRequest->document_disk, $assignmentRequest->document_path, $assignmentRequest->document_name);
    }

    // Another department's request is not this Department Admin's to see.
    private function ownDepartment(User $admin, AssignmentRequest $assignmentRequest): void
    {
        abort_unless((int) $assignmentRequest->to_department_id === (int) $admin->department_id, 404);
    }

    private function admin(Request $request): User
    {
        $admin = $request->user();
        abort_unless($admin instanceof User && $this->authority->isDepartmentAdmin($admin) && $admin->department !== null, 403);

        return $admin;
    }
}
