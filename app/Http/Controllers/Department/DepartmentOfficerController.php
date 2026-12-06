<?php

declare(strict_types=1);

namespace App\Http\Controllers\Department;

use App\Domain\Allotment\Models\ProposalAllotment;
use App\Domain\Authentication\Exceptions\OtpDeliveryFailed;
use App\Domain\Authentication\Exceptions\OtpThrottled;
use App\Domain\Authentication\Models\User;
use App\Domain\Authentication\Services\OtpService;
use App\Domain\Authentication\Services\SecurityLog;
use App\Domain\Identity\Models\IdentityCorrection;
use App\Domain\Master\Models\Designation;
use App\Domain\Shared\Services\ActivityTimelineService;
use App\Domain\UserManagement\Services\DepartmentUserAuthority;
use App\Domain\UserManagement\Services\OfficerPool;
use App\Domain\UserManagement\Services\UserProvisioningService;
use App\Enums\OtpChannel;
use App\Enums\OtpPurpose;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Support\OfficialEmail;
use App\Support\Validation\EmployeeCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The AO / AH picker on the allotment screens (2026-10-28, reworked 2026-10-29).
 * As the Department Admin types an e-mail the picker suggests the officers the
 * department may allot — its own and those another department has released
 * ({@see OfficerPool}). A chosen officer's details are shown read-only except the
 * mobile, which may be changed once an OTP proves the new number. An e-mail
 * nobody has is added on the spot — name, mobile, gender, date of birth — in the
 * Department Admin's own department, once the e-mail and mobile OTPs prove both.
 * Answers in JSON for the picker.
 */
class DepartmentOfficerController extends Controller
{
    private const GOV_EMAIL = OfficialEmail::RULE;

    public function __construct(
        private readonly DepartmentUserAuthority $authority,
        private readonly OtpService $otp,
        private readonly UserProvisioningService $provisioning,
        private readonly OfficerPool $pool,
    ) {}

    /**
     * Suggestions while the e-mail is typed: the department's own officers and
     * released officers whose e-mail or name contains what was typed.
     */
    public function search(Request $request): JsonResponse
    {
        $admin = $this->admin($request);
        $term = mb_strtolower(trim((string) $request->query('q')));

        if ($term === '') {
            return response()->json(['officers' => []]);
        }

        $like = '%'.addcslashes($term, '%_\\').'%';
        $officers = $this->pool->selectable((int) $admin->department_id)
            ->with(['designation', 'activeAssignment.department', 'releasedFrom'])
            ->where(fn ($q) => $q->whereRaw('LOWER(email) LIKE ?', [$like])->orWhereRaw('LOWER(name) LIKE ?', [$like]))
            ->orderBy('email')
            ->limit(15)
            ->get();

        return response()->json(['officers' => $officers->map(fn (User $user): array => $this->describe($user))->values()]);
    }

    public function lookup(Request $request): JsonResponse
    {
        $admin = $this->admin($request);
        $email = mb_strtolower(trim((string) $request->query('email')));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return response()->json(['found' => false, 'message' => __('allotments.picker.invalid_email')], 422);
        }

        $user = User::query()->with('designation')->whereRaw('LOWER(email) = ?', [$email])->first();

        if ($user === null) {
            return response()->json(['found' => false]);
        }

        $commission = array_map(static fn (Role $role): string => $role->value, Role::commission());
        if (! $user->is_active || array_intersect($user->grantedRoleNames(), $commission) !== []) {
            return response()->json(['found' => false, 'blocked' => true, 'message' => __('allotments.picker.not_selectable')]);
        }

        // Registered in another department and not released by it (2026-10-29).
        if (! $this->pool->isSelectable($user, (int) $admin->department_id)) {
            return response()->json(['found' => false, 'blocked' => true, 'message' => __('allotments.picker.other_department', [
                'department' => $user->department->name ?? __('allotments.picker.another_department'),
            ])]);
        }

        return response()->json(['found' => true] + $this->describe($user->load('releasedFrom')));
    }

    /**
     * Send an OTP to the new mobile number of a chosen officer.
     */
    public function sendMobileOtp(Request $request, User $officer): JsonResponse
    {
        $admin = $this->admin($request);
        abort_unless($this->mayEdit($admin, $officer), 403);

        $data = $this->validated($request, ['mobile' => $this->mobileRule($officer)]);
        if ($data instanceof JsonResponse) {
            return $data;
        }

        try {
            $this->otp->issue($data['mobile'], OtpChannel::Sms, OtpPurpose::Registration);
        } catch (OtpThrottled|OtpDeliveryFailed $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['sent' => true, 'message' => __('allotments.picker.mobile_otp_sent')]);
    }

    /**
     * Change a chosen officer's mobile once the OTP proves the new number. Sign-in
     * is by mobile OTP, so the number is never changed unproved.
     */
    public function updateMobile(Request $request, User $officer): JsonResponse
    {
        $admin = $this->admin($request);
        abort_unless($this->mayEdit($admin, $officer), 403);

        $data = $this->validated($request, [
            'mobile' => $this->mobileRule($officer),
            'mobile_code' => ['required', 'digits:'.(int) config('dpc.otp.length')],
        ]);
        if ($data instanceof JsonResponse) {
            return $data;
        }

        if (! $this->otp->verifyAll([[$data['mobile'], (string) $data['mobile_code']]], OtpPurpose::Registration)) {
            return response()->json(['message' => __('authui.otp.invalid'), 'errors' => ['mobile_code' => [__('authui.otp.invalid')]]], 422);
        }

        $old = $officer->mobile;
        $officer->forceFill(['mobile' => $data['mobile'], 'mobile_verified_at' => now()])->save();
        app(ActivityTimelineService::class)->record('officer.mobile_changed', $officer, 'Mobile number changed by the Department Admin.', [], $admin);
        app(SecurityLog::class)->record('officer.mobile_changed', $officer, context: ['had_mobile' => $old === null ? 'no' : 'yes'], actor: $admin);

        return response()->json(['message' => __('allotments.picker.mobile_changed')] + $this->describe($officer->load('releasedFrom')));
    }

    /**
     * Change a chosen officer's post (MoM of 2026-10-29): editable like the
     * mobile, from the Post (Designation) master, with no OTP.
     */
    public function updateDesignation(Request $request, User $officer): JsonResponse
    {
        $admin = $this->admin($request);
        abort_unless($this->mayEdit($admin, $officer), 403);

        $data = $this->validated($request, ['designation_id' => $this->designationRule()]);
        if ($data instanceof JsonResponse) {
            return $data;
        }

        $old = $officer->designation_id;
        $officer->forceFill(['designation_id' => (int) $data['designation_id']])->save();
        app(ActivityTimelineService::class)->record('officer.post_changed', $officer, 'Post changed by the Department Admin.', ['from' => $old, 'to' => $officer->designation_id], $admin);

        return response()->json(['message' => __('allotments.picker.post_changed')] + $this->describe($officer->load(['releasedFrom', 'designation'])));
    }

    /**
     * Send the OTPs that prove the new officer's e-mail and mobile.
     */
    public function sendOtp(Request $request): JsonResponse
    {
        $this->admin($request);
        $data = $this->validated($request, $this->contactRules());

        if ($data instanceof JsonResponse) {
            return $data;
        }

        try {
            $this->otp->issue($data['email'], OtpChannel::Email, OtpPurpose::Registration);
            $this->otp->issue($data['mobile'], OtpChannel::Sms, OtpPurpose::Registration);
        } catch (OtpThrottled|OtpDeliveryFailed $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['sent' => true, 'message' => __('allotments.picker.otp_sent')]);
    }

    /**
     * Add the officer once both codes are right. The account is posted to the
     * Department Admin's department in the role it is being allotted (AO or AH), its e-mail
     * and mobile verified; a one-time password is returned to hand over.
     */
    public function store(Request $request): JsonResponse
    {
        $admin = $this->admin($request);
        $digits = 'digits:'.(int) config('dpc.otp.length');

        $data = $this->validated($request, $this->contactRules() + [
            // An AO's or AH's Employee ID too (2026-11-04); one account per ID. Digits
            // only (CGPSC correction list, item 7, 2026-12-06).
            'employee_number' => ['required', 'string', 'max:60', new EmployeeCode, Rule::unique('users', 'employee_number')->withoutTrashed()],
            'name' => ['required', 'string', 'max:255'],
            'gender' => ['required', 'in:M,F'],
            'date_of_birth' => ['required', 'date', 'before:today', 'after:1940-01-01'],
            'role' => ['required', Rule::in(Role::departmentManageableValues())],
            'designation_id' => $this->designationRule(),
            'email_code' => ['required', $digits],
            'mobile_code' => ['required', $digits],
        ]);

        if ($data instanceof JsonResponse) {
            return $data;
        }

        if (! $this->otp->verifyAll([[$data['email'], (string) $data['email_code']], [$data['mobile'], (string) $data['mobile_code']]], OtpPurpose::Registration)) {
            return response()->json(['message' => __('authui.otp.invalid_pair'), 'errors' => ['email_code' => [__('authui.otp.invalid_pair')]]], 422);
        }

        $issued = $this->provisioning->provision([
            'employee_number' => trim($data['employee_number']),
            'name' => trim($data['name']),
            'email' => $data['email'],
            'mobile' => $data['mobile'],
            'designation_id' => (int) $data['designation_id'],
            'role' => $data['role'],
            // Always the Department Admin's own department (2026-10-29).
            'department_id' => (int) $admin->department_id,
            'date_of_birth' => $data['date_of_birth'],
            'gender' => $data['gender'],
        ], $admin);

        $user = $issued->user;
        $user->forceFill(['email_verified_at' => now(), 'mobile_verified_at' => now()])->save();

        return response()->json($this->describe($user->fresh() ?? $user) + [
            'password' => $issued->temporaryPassword,
            'message' => __('allotments.picker.added', ['name' => $user->name]),
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, private');
    }

    /**
     * Correct the details of an AO or AH (2026-10-28) — the remedy, besides
     * choosing another officer, when their eSign name did not match. Only for an
     * officer who is the current AO or AH of one of the department's proposals
     * still in progress, never for a DigiLocker-verified identity; with a reason,
     * each changed field kept on record.
     */
    public function updateDetails(Request $request, User $officer): RedirectResponse
    {
        $admin = $this->admin($request);

        abort_unless($this->isCurrentOfficerHere($officer, (int) $admin->department_id) && $this->ownsAccount($admin, $officer), 403);

        if ($officer->identity_verified_at !== null) {
            return back()->withErrors(['officer_details' => __('identity.errors.locked')]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'gender' => ['nullable', 'in:M,F'],
            'designation_id' => ['required', 'integer', Designation::masterRule($officer->designation_id)],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $changes = [];
        // Date of birth is shown, never edited here (2026-11-04).
        foreach (['name', 'gender', 'designation_id'] as $field) {
            // A field the form did not send is left as it is.
            if (! $request->has($field)) {
                continue;
            }

            $old = $officer->{$field} === null ? null : (string) $officer->{$field};
            $new = ($data[$field] ?? null) === null || $data[$field] === '' ? null : (string) $data[$field];

            if ($old !== $new) {
                $changes[$field] = [$old, $new];
            }
        }

        if ($changes === []) {
            return back()->with('status', __('allotments.details.unchanged'));
        }

        DB::transaction(function () use ($officer, $changes, $data, $admin): void {
            foreach ($changes as $field => [$old, $new]) {
                IdentityCorrection::query()->create([
                    'user_id' => $officer->id,
                    'stage' => IdentityCorrection::STAGE_ESIGN,
                    'field' => $field,
                    'old_value' => $old,
                    'new_value' => $new,
                    'reason' => $data['reason'],
                    'corrected_by' => $admin->id,
                ]);
            }

            $officer->forceFill(array_map(fn (array $pair): ?string => $pair[1], $changes))->save();
            app(ActivityTimelineService::class)->record('officer.details_corrected', $officer, 'Details corrected by the Department Admin: '.implode(', ', array_keys($changes)), ['fields' => array_keys($changes)], $admin);
            app(SecurityLog::class)->record('officer.details_corrected', $officer, context: ['fields' => implode(',', array_keys($changes))], actor: $admin);
        });

        return back()->with('status', __('allotments.details.saved', ['name' => $officer->fresh()?->name]));
    }

    /**
     * Whether this Department Admin may change the officer's account — the login
     * mobile (sign-in is by mobile OTP), the post, the personal details. The
     * picker's own rule (the officer is selectable here) and, besides, the account
     * belongs to this department: an additional charge opens a department's DPC
     * work to an officer, never the officer's account (safety audit, 2026-12-06).
     */
    private function mayEdit(User $admin, User $officer): bool
    {
        return $this->pool->isSelectable($officer, (int) $admin->department_id)
            && $this->ownsAccount($admin, $officer);
    }

    /**
     * The officer's home posting is in the Department Admin's department
     * (DepartmentUserAuthority::canManage), or the officer is released and posted
     * nowhere, for the department picking them up (MoM of 2026-10-29).
     *
     * canManage() reads activeAssignment(), which falls back to an additional
     * charge when no primary posting is left; a charge never hands over the
     * account, so the primary posting itself must be here (independent review,
     * 2026-12-06).
     */
    private function ownsAccount(User $admin, User $officer): bool
    {
        if ($this->pool->isReleased($officer)) {
            return true;
        }

        $primaryHere = $officer->activeAssignments()
            ->whereNotNull('primary_flag')
            ->where('department_id', (int) $admin->department_id)
            ->exists();

        return $primaryHere && $this->authority->canManage($admin, $officer);
    }

    private function isCurrentOfficerHere(User $officer, int $departmentId): bool
    {
        $inProgress = fn (string $table) => fn ($q) => $q->selectRaw('1')->from($table)
            ->whereColumn("{$table}.id", 'proposal_allotments.'.($table === 'pre_dpc_proposals' ? 'pre_dpc_proposal_id' : 'dpc_proposal_id'))
            ->where("{$table}.department_id", $departmentId)
            ->whereNotIn("{$table}.status", ['approved', 'cancelled']);

        return ProposalAllotment::query()->current()
            ->where(fn ($q) => $q->where('ao_user_id', $officer->id)->orWhere('ah_user_id', $officer->id))
            ->where(fn ($q) => $q->whereExists($inProgress('pre_dpc_proposals'))->orWhereExists($inProgress('dpc_proposals')))
            ->exists();
    }

    /**
     * Validate for the picker: a refusal is always JSON (422), never a redirect.
     *
     * @param  array<string, array<int, mixed>>  $rules
     * @return array<string, mixed>|JsonResponse
     */
    private function validated(Request $request, array $rules): array|JsonResponse
    {
        $validator = Validator::make($request->all(), $rules, [
            'email.regex' => __('department.users.validation.gov_email'),
            'email.unique' => __('allotments.picker.email_taken'),
            'mobile.regex' => __('department.users.validation.mobile'),
            'mobile.unique' => __('allotments.picker.mobile_taken'),
            'employee_number.unique' => __('allotments.picker.employee_number_taken'),
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first(), 'errors' => $validator->errors()->toArray()], 422);
        }

        return $validator->validated();
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function contactRules(): array
    {
        return [
            'email' => ['required', 'email', 'max:255', self::GOV_EMAIL, Rule::unique('users', 'email')->withoutTrashed()],
            'mobile' => ['required', 'regex:/^[6-9]\d{9}$/', Rule::unique('users', 'mobile')->withoutTrashed()],
        ];
    }

    /**
     * What the picker shows of an officer.
     *
     * @return array<string, mixed>
     */
    private function describe(User $user): array
    {
        $released = $this->pool->isReleased($user);

        return [
            'id' => $user->id,
            // The officer's public identifier, for the picker's mobile-change URLs.
            'key' => $user->getRouteKey(),
            'email' => $user->email,
            'name' => $user->name,
            'mobile' => $user->mobile,
            'employee_number' => $user->employee_number,
            'date_of_birth' => $user->date_of_birth?->toDateString(),
            'gender' => $user->gender,
            'designation' => $user->designation?->name,
            'designation_id' => $user->designation_id,
            'department' => $released ? null : $user->department?->name,
            'released' => $released,
            'released_from' => $released ? $user->releasedFrom?->name : null,
        ];
    }

    /**
     * An active designation from the whole Designation master the Administrator
     * keeps (MoM of 2026-10-29; the whole master, 2026-10-30, confirmed 2026-11-05).
     *
     * @return array<int, mixed>
     */
    private function designationRule(): array
    {
        return ['required', 'integer', Designation::masterRule()];
    }

    /**
     * @return array<int, mixed>
     */
    private function mobileRule(User $officer): array
    {
        return ['required', 'regex:/^[6-9]\d{9}$/', Rule::unique('users', 'mobile')->withoutTrashed()->ignore($officer->id)];
    }

    private function admin(Request $request): User
    {
        $admin = $request->user();
        abort_unless($admin instanceof User && $this->authority->isDepartmentAdmin($admin), 403);

        return $admin;
    }
}
