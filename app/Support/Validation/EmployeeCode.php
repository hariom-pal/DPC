<?php

declare(strict_types=1);

namespace App\Support\Validation;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An Employee Code is digits only, 0–9 (CGPSC correction list, item 7, 2026-12-06):
 * no letters, spaces, hyphens, decimal points or signs. It stays text: `00123`
 * keeps its leading zeros, and nothing here casts it to a number.
 *
 * This supersedes the earlier reading of 2026-11-12 that an Employee ID "may be
 * letters, digits or both" — for new and changed codes only. A code already
 * stored on the record being edited is accepted unchanged (`$kept`), so a list
 * saved again for an unrelated correction is not refused for an old code; typing
 * a new or different code meets the rule. Records already stored are never
 * changed by it.
 *
 * Empty is not judged here: whether the code is required stays with each form's
 * own `required` / `nullable` rule.
 */
final class EmployeeCode implements ValidationRule
{
    /** The whole rule. Mirrored by public/js/employee-code.js. */
    public const PATTERN = '/^[0-9]+$/';

    /** @var array<string, true> */
    private array $kept = [];

    /**
     * @param  iterable<mixed>  $kept  codes already stored on the record being edited
     */
    public function __construct(iterable $kept = [])
    {
        foreach ($kept as $code) {
            if (is_string($code) && $code !== '') {
                $this->kept[$code] = true;
            }
        }
    }

    public static function isValid(string $code): bool
    {
        return preg_match(self::PATTERN, $code) === 1;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        // A JSON number is not a code: it would have lost any leading zero already.
        if (! is_string($value)) {
            $fail('messages.errors.employee_code_digits')->translate();

            return;
        }

        if (self::isValid($value) || isset($this->kept[$value])) {
            return;
        }

        $fail('messages.errors.employee_code_digits')->translate();
    }
}
