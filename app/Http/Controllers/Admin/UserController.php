<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Authentication\Models\User;
use App\Domain\Committee\Services\CommitteeMemberAccounts;
use App\Domain\Master\Models\Designation;
use App\Domain\Shared\Workflow\WorkflowException;
use App\Domain\UserManagement\Requests\StoreUserRequest;
use App\Domain\UserManagement\Requests\UpdateUserRequest;
use App\Domain\UserManagement\Services\UserProvisioningService;
use App\Enums\MasterStatus;
use App\Enums\Role;
use App\Http\Controllers\Concerns\ShowsIssuedPassword;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;

class UserController extends Controller
{
    use ShowsIssuedPassword;

    public function __construct(private readonly UserProvisioningService $provisioning) {}

    public function index(Request $request): View
    {
        // Found by name, e-mail or mobile (2026-11-17): the Chairman's or the
        // Secretary's account, to reset its password, without paging for it.
        $search = trim((string) $request->query('q', ''));

        return view('admin.users.index', [
            'search' => $search,
            // `activeAssignment.department` rather than `department`: since
            // change item 2 the department is read off the live assignment, so
            // eager-loading the old relation name would be eager-loading nothing
            // and every row would issue its own query.
            'users' => User::query()
                ->with(['roles', 'activeAssignment.department'])
                ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner
                    ->where('name', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%')
                    ->orWhere('mobile', 'like', '%'.$search.'%')))
                ->orderBy('name')
                ->paginate(20)
                ->withQueryString(),
        ]);
    }

    public function create(): View
    {
        return view('admin.users.form', $this->formData(new User));
    }

    /**
     * Provision an account and show its temporary password once (business decision,
     * 2026-10-26): never mailed, never flashed.
     */
    public function store(StoreUserRequest $request): Response
    {
        /** @var array{name:string,email:string,mobile:string,designation_id:?int,role:string} $data */
        $data = $request->validated();
        $issued = $this->provisioning->provision($data, $request->user());

        return $this->showIssuedPassword($issued->user, $issued->temporaryPassword, 'created', 'layouts.admin', route('admin.users.index'));
    }

    public function edit(User $user): View
    {
        return view('admin.users.form', $this->formData($user));
    }

    public function update(UpdateUserRequest $request, User $user): RedirectResponse
    {
        /** @var array{name:string,email:string,mobile:string,designation_id?:?int,role?:string} $data */
        $data = $request->validated();
        $this->provisioning->update($user, $data, $request->user());

        return redirect()->route('admin.users.index')->with('status', __('messages.flash.account_updated'));
    }

    public function toggleActive(Request $request, User $user): RedirectResponse
    {
        try {
            $this->provisioning->setActive($user, ! $user->is_active, $request->user());
        } catch (RuntimeException $e) {
            return redirect()->route('admin.users.index')->withErrors(['user' => $e->getMessage()]);
        }

        return redirect()->route('admin.users.index')
            ->with('status', $user->is_active ? __('messages.flash.account_deactivated') : __('messages.flash.account_activated'));
    }

    /**
     * Issue a NEW temporary password and show it once (business decision,
     * 2026-10-26). The previous password stops working; it is never shown, because
     * it is never stored. Rate limited per administrator and per account.
     */
    public function resetPassword(Request $request, User $user): Response|RedirectResponse
    {
        // A DPC committee member's own account sets its own password (2026-11-18): the
        // reset is started — codes to the member's registered e-mail and mobile — and
        // no temporary password is issued or shown.
        $members = app(CommitteeMemberAccounts::class);
        if ($members->isCommitteeOnly($user)) {
            try {
                $members->initiateReset($user, $request->user());
            } catch (WorkflowException $e) {
                return back()->withErrors(['reset' => $e->getMessage()]);
            }

            return back()->with('status', __('dpc.committee.account.reset_started', ['name' => $user->name]));
        }

        $password = $this->provisioning->resetPassword($user, $request->user());

        return $this->showIssuedPassword($user, $password, 'reset', 'layouts.admin', route('admin.users.index'));
    }

    /**
     * @return array<string, mixed>
     */
    private function formData(User $user): array
    {
        return [
            'user' => $user,
            'designations' => Designation::query()->where('status', MasterStatus::Active->value)->orderBy('name')->get(),
            // The Commission's roles only, and no department (2026-12-08). An officer's
            // account shows no role to change: its roles follow its allotments.
            'roles' => Role::provisionable(),
            'givesRole' => ! $user->exists || UpdateUserRequest::isCommissionAccount($user),
            // No post for an AO or AH (2026-12-14): asked of a Commission account and a
            // Department Admin only.
            'asksPost' => UpdateUserRequest::asksPost($user),
            'currentRole' => $user->exists ? $user->getRoleNames()->first() : null,
        ];
    }
}
