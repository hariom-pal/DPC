<?php

declare(strict_types=1);

namespace App\Domain\UserManagement\Requests;

use App\Domain\Committee\Services\CgpscChairmanService;
use App\Domain\Master\Models\Designation;
use App\Enums\Role;
use App\Support\OfficialEmail;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreUserRequest extends FormRequest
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
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', OfficialEmail::RULE, Rule::unique('users', 'email')->withoutTrashed()],
            'mobile' => ['required', 'digits:10', Rule::unique('users', 'mobile')->withoutTrashed()],
            // From the Designation master only (2026-11-04).
            'designation_id' => ['nullable', 'integer', Designation::masterRule()],
            'role' => ['required', Rule::in(Role::provisionableValues()), function (string $attribute, mixed $value, \Closure $fail): void {
                // One Chairman (2026-11-17): a successor is appointed on the CGPSC
                // Chairman screen, not created here beside the serving one.
                $holder = $value === Role::Chairman->value ? app(CgpscChairmanService::class)->linkedAccountOtherThan(null) : null;

                if ($holder !== null) {
                    $fail((string) __('admin.cgpsc_chairman.one_chairman', ['name' => $holder->name]));
                }
            }],

            // Checked against DigiLocker at first sign-in where a role must verify
            // its identity (2026-10-27).
            'date_of_birth' => [Rule::requiredIf(fn (): bool => in_array($this->input('role'), (array) config('dpc.identity.roles'), true)), 'nullable', 'date', 'before:today', 'after:1940-01-01'],
            'gender' => [Rule::requiredIf(fn (): bool => in_array($this->input('role'), (array) config('dpc.identity.roles'), true)), 'nullable', 'in:M,F'],

            // No department (business decision, 2026-12-08): the roles given here are
            // the Commission's, and an officer belongs to no department.
            'department_id' => ['prohibited'],
        ];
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
