<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * CR grade घ scores zero (CGPSC correction list, item 8, 2026-12-06). It was 1
 * (Coder Instructions rule 3.4: क+ = 9, क = 7, ख = 5, ग = 3, घ = 1).
 *
 * Data only, no schema change. The Eligible CR Grades row coded घ moves from 1 to 0
 * in place. A Class Master promotion rule that names 1 point means "at least घ",
 * so it moves to 0 with it and keeps its meaning: a year's minimum marks, the Super
 * Seat grade and the grades a tribal year earns the bonus at.
 *
 * A calculation already run keeps the points it was run on: its rules are a
 * snapshot. Nothing happens if घ is not 1, or if a row already holds 0 (the
 * Administrator has set the grades up differently).
 */
return new class extends Migration
{
    private const GRADE = 'घ';

    public function up(): void
    {
        $this->move(from: 1, to: 0);
    }

    public function down(): void
    {
        $this->move(from: 0, to: 1);
    }

    private function move(int $from, int $to): void
    {
        $rows = DB::table('cr_grade_values')->where('grade_code', self::GRADE)->where('value', $from);

        if (! $rows->exists() || DB::table('cr_grade_values')->where('value', $to)->exists()) {
            return;
        }

        DB::transaction(function () use ($from, $to): void {
            DB::table('cr_grade_values')->where('grade_code', self::GRADE)->where('value', $from)->update(['value' => $to]);

            DB::table('promotion_cr_rule_years')->where('cr_min_marks', $from)->update(['cr_min_marks' => $to]);
            DB::table('promotion_cr_rules')->where('super_seat_grade', $from)->update(['super_seat_grade' => $to]);

            DB::table('promotion_cr_rules')->whereNotNull('tribal_bonus_grades')->orderBy('id')
                ->each(function (object $rule) use ($from, $to): void {
                    $grades = json_decode((string) $rule->tribal_bonus_grades, true);

                    if (! is_array($grades) || ! in_array($from, $grades, true)) {
                        return;
                    }

                    $moved = array_map(fn ($grade) => $grade === $from ? $to : $grade, $grades);
                    DB::table('promotion_cr_rules')->where('id', $rule->id)->update(['tribal_bonus_grades' => json_encode($moved)]);
                });
        });
    }
};
