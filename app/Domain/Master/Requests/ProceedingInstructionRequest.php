<?php

declare(strict_types=1);

namespace App\Domain\Master\Requests;

use App\Enums\MasterStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** One Generate Proceeding instruction, in Hindi and English (MoM of 27 November 2026, point 12). */
class ProceedingInstructionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'sort_order' => ['required', 'integer', 'min:1', 'max:99'],
            'text_en' => ['required', 'string', 'max:5000'],
            'text_hi' => ['required', 'string', 'max:5000'],
            'status' => ['required', Rule::in(MasterStatus::values())],
        ];
    }
}
