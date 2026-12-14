<?php

declare(strict_types=1);

namespace App\Domain\UserManagement\Requests;

use App\Domain\Authentication\Models\User;
use App\Domain\Committee\Services\CgpscChairmanService;
use App\Domain\Master\Models\Designation;
use App\Enums\Role;
use App\Support\OfficialEmail;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $id = $this->route('user')?->id;

        $current = $this->route('user');

        return [
            // The name is an identity field (2026-10-27): it changes on the Identity
            // page, with a reason and a recorded history — never here.
            'name' => ['required', 'string', 'max:255', function (string $attribute, mixed $value, \Closure $fail) use ($current): void {
                if ($current instanceof User && trim((string) $value) !== trim((string) $current->name)) {
                    $fail((string) __('identity.name_via_identity'));
                }
            }],
            // The .gov.in rule binds a new address only (2026-10-30): an account
            // that already holds another one could otherwise not be saved at all,
            // whatever was being changed.
            'email' => ['required', 'email', 'max:255', ...($this->emailChanged($current) ? [OfficialEmail::RULE] : []), Rule::unique('users', 'email')->withoutTrashed()->ignore($id)],
            'mobile' => ['required', 'digits:10', Rule::unique('users', 'mobile')->withoutTrashed()->ignore($id)],
            // Required for a Department Admin's account (2026-11-04; 2026-12-08). An AO
            // or AH carries no post (2026-12-09): the form shows none and one sent is refused.
            'designation_id' => [Rule::requiredIf(fn (): bool => self::isDepartmentAdminAccount($current)), Rule::prohibitedIf(fn (): bool => ! self::asksPost($current)), 'nullable', 'integer', Designation::masterRule($current instanceof User ? $current->designation_id : null)],
            // A Commission account's role. An officer's account has none to give here
            // (2026-12-08): the AO or AH role comes with an allotment and a Department
            // Admin's with the department's invitation, so the form sends none and the
            // role stays as it is.
            'role' => [Rule::requiredIf(fn (): bool => self::isCommissionAccount($current)), Rule::prohibitedIf(fn (): bool => ! self::isCommissionAccount($current)), Rule::in(Role::provisionableValues()), function (string $attribute, mixed $value, \Closure $fail) use ($current): void {
                // One Chairman (2026-11-17): a successor is appointed on the CGPSC
                // Chairman screen, not created here beside the serving one.
                $holder = $value === Role::Chairman->value ? app(CgpscChairmanService::class)->linkedAccountOtherThan($current instanceof User ? $current : null) : null;

                if ($holder !== null) {
                    $fail((string) __('admin.cgpsc_chairman.one_chairman', ['name' => $holder->name]));
                }
            }],

            // No department (business decision, 2026-12-08): the roles given here are
            // the Commission's, and an officer belongs to no department.
            'department_id' => ['prohibited'],
        ];
    }

    /**
     * Whether the account is one of the Commission's — the roles this screen gives.
     */
    public static function isCommissionAccount(mixed $current): bool
    {
        return $current instanceof User
            && array_intersect($current->grantedRoleNames(), Role::provisionableValues()) !== [];
    }

    /** Whether the account's form asks for a post: never an AO's or AH's (2026-12-14). */
    public static function asksPost(mixed $current): bool
    {
        return ! $current instanceof User || ! $current->exists
            || self::isCommissionAccount($current) || self::isDepartmentAdminAccount($current);
    }

    private static function isDepartmentAdminAccount(mixed $current): bool
    {
        return $current instanceof User && in_array(Role::DepartmentAdmin->value, $current->grantedRoleNames(), true);
    }

    private function emailChanged(mixed $current): bool
    {
        return ! $current instanceof User
            || mb_strtolower(trim((string) $this->input('email'))) !== mb_strtolower((string) $current->email);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.regex' => 'The email must be an official .gov.in or .nic.in address.',
            'department_id.prohibited' => 'An account created here holds no department.',
        ];
    }
}
