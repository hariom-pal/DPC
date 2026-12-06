<?php

declare(strict_types=1);

namespace Tests\Feature\Dpc;

use App\Domain\Dpc\Models\DpcWorkingOfficer;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The old chart counts a retirement in the year the post falls vacant, the day
 * after (CGPSC, 2026-12-06): retiring on 31-12-2026 is a vacancy of 2027.
 */
class OldChartRetirementYearTest extends TestCase
{
    /** @return array<string, array{string, int, bool, bool}> retires, DPC year, adds a vacancy in the year, holds the chair */
    public static function boundaries(): array
    {
        return [
            '31 Dec of the year: next year\'s' => ['2026-12-31', 2026, false, true],
            '31 Dec of the year before: already vacant on 1 January' => ['2025-12-31', 2026, false, false],
            '30 Dec: vacant on 31 Dec, this year' => ['2026-12-30', 2026, true, false],
            '31 Jan: the first month-end' => ['2026-01-31', 2026, true, false],
            '29 Feb of a leap year' => ['2028-02-29', 2028, true, false],
            '28 Feb of a common year' => ['2026-02-28', 2026, true, false],
            'next year' => ['2027-06-30', 2026, false, true],
        ];
    }

    #[DataProvider('boundaries')]
    public function test_a_retirement_belongs_to_the_year_the_post_falls_vacant(string $retires, int $year, bool $adds, bool $holds): void
    {
        $officer = new DpcWorkingOfficer([
            'status' => DpcWorkingOfficer::STATUS_WORKING,
            'source' => DpcWorkingOfficer::SOURCE_PROMOTION,
            'date_of_retirement' => $retires,
        ]);
        $from = Carbon::create($year, 1, 1)->startOfDay();
        $to = Carbon::create($year, 12, 31)->endOfDay();

        $this->assertSame($adds, $officer->retiresDuring($from, $to), 'adds a vacancy');
        $this->assertSame($holds, $officer->substantivelyOccupies($from, $to), 'holds the chair');
    }
}
