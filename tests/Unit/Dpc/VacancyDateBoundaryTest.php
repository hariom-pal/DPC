<?php

declare(strict_types=1);

namespace Tests\Unit\Dpc;

use App\Domain\Dpc\Services\VacancyMasterService;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Leap years and the turn of the year (CGPSC correction list, item 5, 2026-12-06):
 * a retirement falls on the last day of the month (the month before, for a birthday
 * on the 1st), and the post falls vacant the day after — which is the date that
 * decides its Vacancy Year.
 */
class VacancyDateBoundaryTest extends TestCase
{
    /** @return array<string, array{string, int, string, string}> dob, age, retires, vacant */
    public static function boundaries(): array
    {
        return [
            'born 29 Feb, retiring in a common year' => ['1964-02-29', 62, '2026-02-28', '2026-03-01'],
            'born 29 Feb, retiring in a leap year' => ['1968-02-29', 60, '2028-02-29', '2028-03-01'],
            'born mid-Feb, retiring in a leap year' => ['1966-02-15', 62, '2028-02-29', '2028-03-01'],
            'born 1 Mar, retiring in a common year' => ['1964-03-01', 62, '2026-02-28', '2026-03-01'],
            'born 1 Mar, retiring in a leap year' => ['1966-03-01', 62, '2028-02-29', '2028-03-01'],
            'retiring on 31 Dec, vacant in the next year' => ['1964-12-15', 62, '2026-12-31', '2027-01-01'],
            'born 1 Jan, retiring on 31 Dec before' => ['1965-01-01', 62, '2026-12-31', '2027-01-01'],
            'born 2 Jan, retiring on 31 Jan' => ['1965-01-02', 62, '2027-01-31', '2027-02-01'],
            'retiring on 30 Nov, vacant on 1 Dec' => ['1964-11-20', 62, '2026-11-30', '2026-12-01'],
        ];
    }

    #[DataProvider('boundaries')]
    public function test_retirement_and_vacancy_dates(string $dob, int $age, string $retires, string $vacant): void
    {
        $retirement = VacancyMasterService::retirementDate(Carbon::parse($dob), $age);

        $this->assertSame($retires, $retirement->toDateString());
        $this->assertSame($vacant, VacancyMasterService::vacantFrom($retirement)->toDateString());
    }

    public function test_the_vacancy_date_ignores_the_time_and_does_not_move_the_retirement(): void
    {
        $retires = Carbon::parse('2026-12-31 23:59:59');

        $this->assertSame('2027-01-01 00:00:00', VacancyMasterService::vacantFrom($retires)->toDateTimeString());
        $this->assertSame('2026-12-31 23:59:59', $retires->toDateTimeString(), 'The retirement date itself is unchanged.');
    }
}
