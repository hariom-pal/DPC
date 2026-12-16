<?php

declare(strict_types=1);

namespace Tests\Feature\Import;

use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Dpc\Models\DpcWorkingOfficer;
use App\Domain\Dpc\Models\VacancyPosition;
use App\Domain\Dpc\Services\ProposalVacancyPosition;
use App\Domain\Dpc\Services\VacancyMasterService;
use App\Domain\Employee\Models\Employee;
use App\Domain\Import\Models\ImportBatch;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\Master\Models\ReservationCategory;
use App\Enums\MasterStatus;
use App\Enums\Role;
use Database\Seeders\LookupMasterSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\RaisesDpcProposals;
use Tests\TestCase;

/**
 * The simple Working Officers List (2026-11-01) of a Vacancy Management proposal:
 * SN, EMPLOYEE ID, NAME, DOB, MOBILE, EMAIL (2026-11-02), HERE ON DEPUTATION, OUT ON DEPUTATION —
 * each officer identified by employee number, and every deputation row matched with
 * its officer in the finalized record's B1 or B2.
 *
 * The record: sanctioned 10; 6 of our officers (one of them, E. Away, out on deputation
 * since 2024 — B2, matched by number); one officer here on deputation (D. Visitor — B1,
 * matched by name). Working 7.
 */
class WorkingListDeputationImportTest extends TestCase
{
    use RaisesDpcProposals;
    use RefreshDatabase;

    private const HEADER = ['SN', 'EMPLOYEE ID', 'NAME', 'DOB', 'MOBILE', 'EMAIL', 'HERE ON DEPUTATION', 'OUT ON DEPUTATION', 'RECRUITMENT TYPE'];

    private User $ao;

    private DpcProposal $proposal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(LookupMasterSeeder::class);
        Storage::fake((string) config('dpc.documents.disk', 'local'));
        Storage::fake((string) config('dpc.imports.disk', 'local'));
        config(['dpc.reservation.category_wise' => false, 'dpc.vacancy_master.source_for_new_proposals' => 'vacancy_master']);

        $department = Department::query()->create(['code' => 'SE', 'name' => 'School Education', 'status' => 'registered']);
        $this->ao = User::factory()->assignedTo($department->id, Role::AuthorizedOfficer)->create();
        $from = $this->makePost($department, 'Block Education Officer', 'II');
        $to = $this->makePost($department, 'Additional Director, Education', 'I');

        $this->proposal = $this->raiseDpc($this->ao, $from, $to);

        $service = app(VacancyMasterService::class);
        $pdf = fn (): UploadedFile => UploadedFile::fake()->create('order.pdf', 20, 'application/pdf');
        $position = $service->openDraft($department, $to, 2026, $this->ao);
        // Our six, 1006 away on deputation (B2) among them, and the visitor here (B1):
        // the working strength includes both (2026-11-04).
        $service->saveStrength($position, ['sanctioned_total' => 10, 'working_total' => 7, 'working_direct' => 0, 'working_promotion' => 7, 'order_number' => 'SANC/1', 'order_date' => '2026-01-02'], $pdf(), $this->ao);
        $service->addEntry($position->fresh(), ['kind' => 'deputation_in', 'officer_name' => 'Shri D. Visitor', 'deputation_from' => '2025-01-01', 'deputation_to' => '2026-09-30'], null, $this->ao);
        $service->addEntry($position->fresh(), ['kind' => 'deputation', 'officer_name' => 'E. Away', 'employee_number' => '1006', 'deputation_from' => '2024-07-01', 'promotion_made' => '0'], null, $this->ao);
        // C: 1005 retires in the year and is on the list as an ordinary row.
        $service->addEntry($position->fresh(), ['kind' => 'anticipated', 'reason' => 'retirement', 'officer_name' => 'Officer 5', 'employee_number' => '1005', 'date_of_birth' => '1966-09-15'], null, $this->ao);
        $service->finalize($position->fresh(), $this->ao);

        // B2 and C are our officers, so Vacancy Management already put them in the
        // employee database; B1 belongs to another department and is not recorded.
        $this->assertSame(['1005', '1006'], Employee::query()->orderBy('employee_number')->pluck('employee_number')->all());
    }

    private function makePost(Department $department, string $name, string $class): DepartmentPost
    {
        $post = new DepartmentPost(['department_id' => $department->id, 'name' => $name, 'class_level' => $class, 'effective_from' => '2020-01-01']);
        $post->status = MasterStatus::Active;
        $post->active_flag = 1;
        $post->forceFill(['retirement_age' => 60]);
        $post->save();

        return $post;
    }

    /**
     * The list that agrees with the record, with any row replaced.
     *
     * @param  array<int, list<string>>  $replace  sn => row
     * @return list<list<string>>
     */
    private function rows(array $replace = []): array
    {
        $rows = [];

        foreach (range(1, 7) as $sn) {
            $rows[$sn] = match ($sn) {
                // 1005 is in C, retiring at 60 on 30-09-2026.
                5 => ['5', '1005', 'Officer 5', '15-09-1966', '9425012345', 'N', 'N'],
                6 => ['6', '1006', 'Smt. E. Away', '01-01-1975', '', 'N', 'Y'],
                7 => ['7', '677', 'D. Visitor', '01-01-1976', '', 'Y', 'N'],
                default => [(string) $sn, '100'.$sn, 'Officer '.$sn, '01-01-1975', '9425012345', 'N', 'N'],
            };
        }

        return array_values(array_replace($rows, $replace));
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function preview(array $rows): ImportBatch
    {
        $path = tempnam(sys_get_temp_dir(), 'wl').'.csv';
        $handle = fopen($path, 'w');
        fputcsv($handle, self::HEADER);
        foreach ($rows as $row) {
            // The tests write rows without EMAIL; it sits after MOBILE.
            if (count($row) === 7) {
                array_splice($row, 5, 0, [$row[0] === '1' ? 'officer1@example.gov.in' : '']);
            }
            // RECRUITMENT TYPE (2026-12-16): Promotion unless a test writes its own.
            if (count($row) === 8) {
                $row[] = 'Promotion';
            }
            fputcsv($handle, $row);
        }
        fclose($handle);

        $this->actingAs($this->ao)->post(route('dpc-proposals.imports.store', $this->proposal), [
            'template' => 'currently_working_us',
            'file' => new UploadedFile($path, 'working.csv', 'text/csv', null, true),
        ])->assertSessionHasNoErrors();

        return ImportBatch::query()->latest('id')->firstOrFail();
    }

    /**
     * @return list<string> every message on the row
     */
    private function errorsOf(ImportBatch $batch, int $line): array
    {
        $row = $batch->rows()->where('row_number', $line)->firstOrFail();

        return array_merge(...array_values((array) $row->errors));
    }

    public function test_the_template_has_the_simple_columns(): void
    {
        $csv = $this->actingAs($this->ao)->get(route('dpc-import-templates.download-for', [$this->proposal, 'currently_working_us']))->assertOk()->getContent();

        // CANDIDATE CATEGORY and SELECTION CATEGORY (MoM of 12 November 2026).
        $this->assertStringContainsString('SN,"EMPLOYEE ID",NAME,DOB,MOBILE,EMAIL,"HERE ON DEPUTATION","OUT ON DEPUTATION","RECRUITMENT TYPE","CANDIDATE CATEGORY","SELECTION CATEGORY"', (string) $csv);
    }

    /**
     * Candidate Category and Selection Category (MoM of 12 November 2026): the officer's
     * own category and the one the seat was filled against, where reservation is
     * category-wise.
     */
    /**
     * RECRUITMENT TYPE (2026-12-16): Direct or Promotion for every officer, those on
     * deputation included; stored on the officer; anything else, or a blank, refused
     * on its row. The vacancy is still the record's, untouched by it.
     */
    public function test_every_officer_on_the_list_names_a_recruitment_type(): void
    {
        $before = app(ProposalVacancyPosition::class)->for($this->proposal)?->breakdown['final_quota'] ?? null;

        $rows = $this->rows();
        $typed = [];
        foreach ($rows as $row) {
            array_splice($row, 5, 0, ['']);
            $typed[] = [...$row, match ($row[0]) {
                '2' => 'Direct', '6' => 'direct', '7' => 'पदोन्नति', default => 'Promotion'
            }];
        }
        $batch = $this->preview($typed);
        $this->assertSame(0, (int) $batch->rejected_count);
        $this->actingAs($this->ao)->post(route('dpc-proposals.imports.commit', [$this->proposal, $batch]))->assertSessionHasNoErrors();

        $types = DpcWorkingOfficer::query()->where('dpc_proposal_id', $this->proposal->id)->pluck('recruitment_type', 'employee_number')->all();
        $this->assertSame('direct', $types['1002']);
        $this->assertSame('direct', $types['1006'], 'Away on deputation: counted by how they were recruited.');
        $this->assertSame('promotion', $types['677'], 'Here on deputation, written in Hindi.');
        $this->assertSame('promotion', $types['1001']);
        $this->assertSame($before, app(ProposalVacancyPosition::class)->for($this->proposal)?->breakdown['final_quota'] ?? null, 'The vacancy is not changed by the list.');

        // Blank, or anything but Direct or Promotion: refused on its row, never guessed.
        $bad = $typed;
        $bad[1][8] = '';
        $bad[2][8] = 'Deputation';
        $batch = $this->preview($bad);
        $this->assertSame(2, (int) $batch->rejected_count);
        $errors = $batch->rows()->orderBy('row_number')->get()->pluck('errors')->filter()->values()->all();
        $this->assertStringContainsString('RECRUITMENT TYPE is required: Direct or Promotion.', json_encode($errors, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('RECRUITMENT TYPE: expected Direct or Promotion, not \"Deputation\".', json_encode($errors, JSON_UNESCAPED_UNICODE));

        // Here on deputation says nothing of how the officer was recruited: the
        // Department Admin must state it, it is never inferred (2026-12-16).
        $here = $typed;
        foreach ($here as $i => $row) {
            if ($row[0] === '7') {
                $here[$i][8] = '';
            }
        }
        $batch = $this->preview($here);
        $this->assertSame(1, (int) $batch->rejected_count);
        $this->assertStringContainsString('RECRUITMENT TYPE is required', json_encode($batch->rows()->get()->pluck('errors')->filter()->values()->all(), JSON_UNESCAPED_UNICODE));
    }

    public function test_candidate_and_selection_category_are_read_from_the_list(): void
    {
        config(['dpc.reservation.category_wise' => true]);
        $codes = ReservationCategory::query()->pluck('id', 'code');

        $path = tempnam(sys_get_temp_dir(), 'wl').'.csv';
        $handle = fopen($path, 'w');
        fputcsv($handle, [...self::HEADER, 'CANDIDATE CATEGORY', 'SELECTION CATEGORY']);
        foreach ($this->rows() as $row) {
            array_splice($row, 5, 0, ['']);
            fputcsv($handle, [...$row, 'Promotion', $row[0] === '2' ? 'SC' : 'UR', $row[0] === '2' ? 'UR' : '']);
        }
        fclose($handle);
        $this->actingAs($this->ao)->post(route('dpc-proposals.imports.store', $this->proposal), [
            'template' => 'currently_working_us',
            'file' => new UploadedFile($path, 'working.csv', 'text/csv', null, true),
        ])->assertSessionHasNoErrors();
        $batch = ImportBatch::query()->latest('id')->firstOrFail();
        $this->assertSame(0, (int) $batch->rejected_count);
        $this->actingAs($this->ao)->post(route('dpc-proposals.imports.commit', [$this->proposal, $batch]))->assertSessionHasNoErrors();

        $officer = DpcWorkingOfficer::query()->where('dpc_proposal_id', $this->proposal->id)->where('employee_number', '1002')->sole();
        $this->assertSame([$codes['SC'], $codes['UR']], [$officer->reservation_category_id, $officer->seat_reservation_category_id]);
        $this->assertNull(DpcWorkingOfficer::query()->where('dpc_proposal_id', $this->proposal->id)->where('employee_number', '1001')->sole()->seat_reservation_category_id, 'Blank: not recorded.');

        // An unknown code is refused on its row.
        $handle = fopen($path, 'w');
        fputcsv($handle, [...self::HEADER, 'CANDIDATE CATEGORY', 'SELECTION CATEGORY']);
        foreach ($this->rows() as $row) {
            array_splice($row, 5, 0, ['']);
            fputcsv($handle, [...$row, 'Promotion', $row[0] === '3' ? 'XYZ' : 'UR', '']);
        }
        fclose($handle);
        $this->actingAs($this->ao)->post(route('dpc-proposals.imports.store', $this->proposal), [
            'template' => 'currently_working_us',
            'file' => new UploadedFile($path, 'working.csv', 'text/csv', null, true),
        ])->assertSessionHasNoErrors();
        $this->assertStringContainsString('Unknown category code "XYZ"', implode(' ', $this->errorsOf(ImportBatch::query()->latest('id')->firstOrFail(), 4)));
    }

    public function test_a_list_that_agrees_with_b1_and_b2_imports_and_reconciles(): void
    {
        $batch = $this->preview($this->rows());
        $this->assertSame(0, (int) $batch->rejected_count);

        $this->actingAs($this->ao)->post(route('dpc-proposals.imports.commit', [$this->proposal, $batch]))->assertSessionHasNoErrors();

        $away = $this->proposal->workingOfficers()->where('employee_number', '1006')->sole();
        $this->assertTrue($away->out_on_deputation);
        $this->assertSame(DpcWorkingOfficer::SOURCE_DEPUTATION, $this->proposal->workingOfficers()->where('employee_number', '677')->sole()->source);

        // The employee database (2026-11-02): our six officers by Employee ID, with the
        // list's details; not the officer here on deputation from another department.
        $this->assertSame(['1001', '1002', '1003', '1004', '1005', '1006'], Employee::query()->orderBy('employee_number')->pluck('employee_number')->all());
        $away = Employee::query()->where('employee_number', '1006')->sole();
        $this->assertSame(['Smt. E. Away', Employee::SOURCE_WORKING_LIST, $this->proposal->department_id], [$away->name, $away->source, $away->department_id]);
        $this->assertSame('officer1@example.gov.in', Employee::query()->where('employee_number', '1001')->value('email'));

        $reconciliation = app(ProposalVacancyPosition::class)->reconcile($this->proposal->refresh());
        $this->assertSame(['deputation', 'deputation_out', 'total'], $reconciliation['figures']);
        $this->assertSame([1, 1, 7], [$reconciliation['uploaded']['deputation'], $reconciliation['uploaded']['deputation_out'], $reconciliation['uploaded']['total']]);
        $this->assertSame([1, 1, 7], [$reconciliation['record']['deputation'], $reconciliation['record']['deputation_out'], $reconciliation['record']['total']]);
        $this->assertTrue($reconciliation['matches'], json_encode($reconciliation));
    }

    public function test_the_preview_shows_each_rejected_row_with_its_reason(): void
    {
        // The rejected rows were hidden behind an unclosed link (2026-11-12).
        $batch = $this->preview($this->rows([4 => ['4', '1004', 'Officer 4', '01-01-1975', '', 'Y', 'Y']]));

        $this->actingAs($this->ao)->get(route('dpc-proposals.imports.show', [$this->proposal, $batch]))
            ->assertOk()
            ->assertSee('<a href="'.route('dpc-proposals.working-officers', $this->proposal).'" class="btn btn-outline-secondary btn-sm">', false)
            ->assertSeeInOrder(['Rejected Rows (1)', 'Officer 4', 'cannot be both HERE ON DEPUTATION and OUT ON DEPUTATION']);
    }

    public function test_a_file_without_the_templates_headings_names_this_templates_columns(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'wl').'.csv';
        file_put_contents($path, "FOO,BAR\n1,2\n");

        $this->actingAs($this->ao)->from(route('dpc-proposals.working-officers', $this->proposal))->post(route('dpc-proposals.imports.store', $this->proposal), [
            'template' => 'currently_working_us',
            'file' => new UploadedFile($path, 'working.csv', 'text/csv', null, true),
        ])->assertSessionHasErrors(['file' => "The file was not imported: its first row has none of the template's column headings. Expected: ".implode(', ', [...self::HEADER, 'CANDIDATE CATEGORY', 'SELECTION CATEGORY']).'.']);
    }

    /**
     * The retirement is checked from the uploaded list (2026-11-12): by the row's date
     * of birth and the post's Retirement Age (60, from the mapping in force on 1
     * January), the retirement falls on the last day of the birth month — an officer
     * retiring inside the Vacancy Year must be in C, and a C retirement must fall on
     * the date the row gives.
     */
    public function test_the_list_dates_of_birth_are_checked_against_the_retirements_in_c(): void
    {
        $this->assertSame(60, app(ProposalVacancyPosition::class)->for($this->proposal)?->breakdown['retirement_age']);

        // 1003, born 01-03-1966, retires on 28-02-2026 — born on the 1st, the month
        // before — inside the year, and is not in C. 1005 agrees with C.
        $batch = $this->preview($this->rows([3 => ['3', '1003', 'Officer 3', '01-03-1966', '', 'N', 'N']]));
        $this->assertStringContainsString('retires on 28-02-2026 and the post falls vacant on 01-03-2026, inside the Vacancy Year, but Vacancy Management does not record the retirement in C', implode(' ', $this->errorsOf($batch, 4)));
        $this->assertSame([], $this->errorsOf($batch, 6));
        $this->assertSame(1, (int) $batch->rejected_count);

        // 1005 born in August, not September: C records 30-09-2026, the row gives 31-08-2026.
        $batch = $this->preview($this->rows([5 => ['5', '1005', 'Officer 5', '20-08-1966', '', 'N', 'N']]));
        $this->assertStringContainsString('retires on 31-08-2026, but Vacancy Management C records the retirement of Officer 5 on 30-09-2026', implode(' ', $this->errorsOf($batch, 6)));

        // Born 1965 retires in 2025, before the year: not a C matter.
        $batch = $this->preview($this->rows([3 => ['3', '1003', 'Officer 3', '10-11-1965', '', 'N', 'N']]));
        $this->assertSame([], $this->errorsOf($batch, 4));

        // Item 5 (2026-12-06): the post falls vacant the day after. Retiring on
        // 31-12-2026 is a vacancy of 2027, so not a C matter for 2026...
        $batch = $this->preview($this->rows([3 => ['3', '1003', 'Officer 3', '15-12-1966', '', 'N', 'N']]));
        $this->assertSame([], $this->errorsOf($batch, 4));

        // ...and retiring on 31-12-2025 the officer is not in the working strength of
        // 1 January 2026: the vacancy is already in A, so asking for it in C too would
        // count it twice (safety audit of 2026-12-06).
        $batch = $this->preview($this->rows([3 => ['3', '1003', 'Officer 3', '15-12-1965', '', 'N', 'N']]));
        $this->assertSame([], $this->errorsOf($batch, 4));
    }

    /**
     * The date of birth recorded in Vacancy Management is checked against the
     * list's (2026-11-13) — even a date in the same month, which gives the same
     * retirement date and so slipped past the retirement check.
     */
    public function test_the_list_date_of_birth_must_match_the_one_vacancy_management_records(): void
    {
        $this->assertSame('1966-09-15', collect(app(ProposalVacancyPosition::class)->for($this->proposal)?->breakdown['entries'])->firstWhere('employee_number', '1005')['date_of_birth']);

        $batch = $this->preview($this->rows([5 => ['5', '1005', 'Officer 5', '20-09-1966', '', 'N', 'N']]));

        $this->assertStringContainsString('The date of birth on this row (20-09-1966) differs from the one Vacancy Management records for Officer 5 (15-09-1966)', implode(' ', $this->errorsOf($batch, 6)));
        $this->assertSame(1, (int) $batch->rejected_count);
    }

    public function test_a_record_finalised_before_dates_of_birth_were_snapshotted_reads_the_entry(): void
    {
        $position = VacancyPosition::query()->latest('id')->firstOrFail();
        $breakdown = $position->breakdown;
        $breakdown['entries'] = array_map(function (array $entry): array {
            unset($entry['date_of_birth']);

            return $entry;
        }, $breakdown['entries']);
        DB::table('vacancy_positions')->where('id', $position->id)->update(['breakdown' => json_encode($breakdown)]);

        $batch = $this->preview($this->rows([5 => ['5', '1005', 'Officer 5', '20-09-1966', '', 'N', 'N']]));

        $this->assertStringContainsString('differs from the one Vacancy Management records for Officer 5 (15-09-1966)', implode(' ', $this->errorsOf($batch, 6)));
    }

    /**
     * Each officer's Retirement Date is shown on the reconciliation, calculated and
     * read-only (2026-11-12).
     */
    public function test_the_reconciliation_shows_each_officers_calculated_retirement_date(): void
    {
        $batch = $this->preview($this->rows());
        $this->actingAs($this->ao)->post(route('dpc-proposals.imports.commit', [$this->proposal, $batch]))->assertSessionHasNoErrors();

        $reconciliation = app(ProposalVacancyPosition::class)->reconcile($this->proposal->refresh());
        $this->assertTrue($reconciliation['matches']);
        $retires = collect($reconciliation['officers'])->mapWithKeys(fn (array $o): array => [$o['employee_number'] => $o['retires']?->toDateString()])->all();
        $this->assertSame('2026-09-30', $retires['1005']);
        $this->assertSame('2034-12-31', $retires['1001'], 'Born on 1 January 1975.');

        $this->actingAs($this->ao)->get(route('dpc-proposals.working-officers', $this->proposal))->assertOk()
            ->assertSee(__('vacancymaster.proposal.working_list.retirement.date'))
            ->assertSee('data-officer-retires="2026-09-30"', false)
            ->assertSee('30-09-2026')
            ->assertDontSee('name="date_of_retirement"', false)
            ->assertDontSee('id="working-list-no-retirement-age"', false);
    }

    /** A record without a Retirement Age says so rather than guessing (2026-11-12). */
    public function test_a_record_without_a_retirement_age_says_so(): void
    {
        $position = app(ProposalVacancyPosition::class)->for($this->proposal);
        DB::table('vacancy_positions')->where('id', $position->id)->update(['breakdown' => json_encode(['retirement_age' => null] + $position->breakdown)]);

        $batch = $this->preview($this->rows());
        $this->actingAs($this->ao)->post(route('dpc-proposals.imports.commit', [$this->proposal, $batch]))->assertSessionHasNoErrors();

        $this->actingAs($this->ao)->get(route('dpc-proposals.working-officers', $this->proposal))->assertOk()
            ->assertSee('id="working-list-no-retirement-age"', false)
            ->assertSee(__('vacancymaster.proposal.working_list.retirement.not_calculated'));
    }

    public function test_invalid_rows_are_refused_with_the_reason(): void
    {
        $batch = $this->preview($this->rows([
            1 => ['1', '', 'Officer 1', '01-01-1975', '', 'N', 'N'],          // no employee number
            2 => ['2', '1002', 'Officer 2', '31-02-1975', '', 'N', 'N'],       // no such date
            3 => ['3', '1003', 'Officer 3', '01-01-1975', '', 'maybe', 'N'],   // not Y or N
            4 => ['4', '1004', 'Officer 4', '01-01-1975', '', 'Y', 'Y'],       // both
            5 => ['5', '1005', '', '01-01-1975', '', 'N', 'N'],                // no name
            6 => ['6', '1006', 'Smt. E. Away', '01-01-1975', '', 'not-an-email', 'N', 'Y'], // bad email
        ]));

        $this->assertStringContainsString('EMPLOYEE ID is required', implode(' ', $this->errorsOf($batch, 2)));
        $this->assertNotSame([], $this->errorsOf($batch, 3), 'An impossible date.');
        $this->assertStringContainsString('HERE ON DEPUTATION: expected Y or N.', implode(' ', $this->errorsOf($batch, 4)));
        $this->assertStringContainsString('cannot be both HERE ON DEPUTATION and OUT ON DEPUTATION', implode(' ', $this->errorsOf($batch, 5)));
        $this->assertNotSame([], $this->errorsOf($batch, 6), 'A name is required.');
        $this->assertArrayHasKey('email', (array) $batch->rows()->where('row_number', 7)->firstOrFail()->errors);
        $this->assertSame(6, (int) $batch->rejected_count);
    }

    /**
     * The column is EMPLOYEE ID since 2026-11-08; a list still headed EMPLOYEE NO —
     * the old template — is read the same.
     */
    /**
     * An Employee ID is digits 0–9 only (CGPSC point 7, 2026-12-06, superseding the
     * "letters, digits or both" reading of 2026-11-12). A digits-only one is kept as
     * typed, leading zeros and all; letters, hyphens and decimal points are refused.
     */
    public function test_an_employee_id_is_digits_only_and_keeps_its_leading_zeros(): void
    {
        $batch = $this->preview($this->rows([
            1 => ['1', '0012345', 'Officer 1', '01-01-1975', '', 'N', 'N'],
            4 => ['4', '9876543210', 'Officer 4', '01-01-1975', '', 'N', 'N'],
        ]));
        $this->assertSame(0, (int) $batch->rejected_count, json_encode($batch->rows()->pluck('errors')->filter()->values()));
        $this->actingAs($this->ao)->post(route('dpc-proposals.imports.commit', [$this->proposal, $batch]))->assertSessionHasNoErrors();
        $this->assertSame(['0012345', '9876543210'], $this->proposal->workingOfficers()->whereIn('sn', [1, 4])->orderBy('sn')->pluck('employee_number')->all());

        $refused = $this->preview($this->rows([
            1 => ['1', 'ABCDE', 'Officer 1', '01-01-1975', '', 'N', 'N'],
            2 => ['2', 'PHE2026A7', 'Officer 2', '01-01-1975', '', 'N', 'N'],
            3 => ['3', '12.34', 'Officer 3', '01-01-1975', '', 'N', 'N'],
            4 => ['4', '12-34', 'Officer 4', '01-01-1975', '', 'N', 'N'],
        ]));
        foreach ([2, 3, 4, 5] as $row) {
            $this->assertStringContainsString(__('messages.errors.employee_code_digits'), implode(' ', $this->errorsOf($refused, $row)), "Row {$row}.");
        }
    }

    public function test_the_old_employee_no_header_is_still_read(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'wl').'.csv';
        $handle = fopen($path, 'w');
        fputcsv($handle, array_replace(self::HEADER, [1 => 'EMPLOYEE NO']));
        foreach ($this->rows() as $row) {
            array_splice($row, 5, 0, ['']);
            fputcsv($handle, [...$row, 'Promotion']);
        }
        fclose($handle);

        $this->actingAs($this->ao)->post(route('dpc-proposals.imports.store', $this->proposal), [
            'template' => 'currently_working_us',
            'file' => new UploadedFile($path, 'working.csv', 'text/csv', null, true),
        ])->assertSessionHasNoErrors();

        $this->assertSame(0, (int) ImportBatch::query()->latest('id')->firstOrFail()->rejected_count);
    }

    public function test_a_duplicate_employee_number_is_refused_on_every_row_that_carries_it(): void
    {
        $batch = $this->preview($this->rows([2 => ['2', '1001', 'Officer 2', '01-01-1975', '', 'N', 'N']]));

        $this->assertStringContainsString('appears more than once', implode(' ', $this->errorsOf($batch, 2)));
        $this->assertStringContainsString('appears more than once', implode(' ', $this->errorsOf($batch, 3)));
    }

    public function test_deputation_rows_must_match_b1_and_b2(): void
    {
        $batch = $this->preview($this->rows([
            // B2 officer not marked OUT.
            6 => ['6', '1006', 'E. Away', '01-01-1975', '', 'N', 'N'],
            // Marked HERE, but nobody of that number or name is in B1.
            1 => ['1', '1001', 'Officer 1', '01-01-1975', '', 'Y', 'N'],
            // The B1 officer marked OUT: the wrong side.
            7 => ['7', '677', 'D. Visitor', '01-01-1976', '', 'N', 'Y'],
        ]));

        $this->assertStringContainsString(__('vacancymaster.proposal.working_list.match.not_marked', ['side' => 'B2', 'name' => 'E. Away', 'column' => 'OUT ON DEPUTATION']), implode(' ', $this->errorsOf($batch, 7)));
        $this->assertStringContainsString(__('vacancymaster.proposal.working_list.match.not_recorded', ['side' => 'B1']), implode(' ', $this->errorsOf($batch, 2)));
        $this->assertStringContainsString(__('vacancymaster.proposal.working_list.match.other_side', ['side' => 'B1', 'name' => 'Shri D. Visitor']), implode(' ', $this->errorsOf($batch, 8)));
    }

    public function test_the_same_officer_twice_is_refused_and_a_b1_officer_left_out_blocks_the_reconciliation(): void
    {
        // D. Visitor on two rows, under two numbers: the second is refused.
        $batch = $this->preview([...$this->rows(), ['8', '678', 'D. Visitor', '01-01-1976', '', 'Y', 'N']]);
        $this->assertStringContainsString(__('vacancymaster.proposal.working_list.match.twice', ['side' => 'B1', 'name' => 'Shri D. Visitor']), implode(' ', $this->errorsOf($batch, 9)));

        // A list without the B1 officer: imported, but it does not reconcile, and says who is missing.
        $batch = $this->preview(array_slice($this->rows(), 0, 6));
        $this->assertSame(0, (int) $batch->rejected_count);
        $this->actingAs($this->ao)->post(route('dpc-proposals.imports.commit', [$this->proposal, $batch]))->assertSessionHasNoErrors();

        $reconciliation = app(ProposalVacancyPosition::class)->reconcile($this->proposal->refresh());
        $this->assertFalse($reconciliation['matches']);
        $this->assertSame([['kind' => 'B1', 'name' => 'Shri D. Visitor']], $reconciliation['missing']);

        $this->actingAs($this->ao)->get(route('dpc-proposals.working-officers', $this->proposal))
            ->assertOk()
            ->assertSee('id="working-list-unnamed"', false)
            ->assertSee('Shri D. Visitor');
    }

    /**
     * C officers are working on 1 January (2026-11-04): each is matched with an
     * ordinary row of the list by Employee ID, never one marked on deputation, and a
     * C officer the list leaves out blocks the reconciliation.
     */
    public function test_c_officers_must_be_on_the_list_as_ordinary_rows(): void
    {
        $batch = $this->preview($this->rows([5 => ['5', '1005', 'Officer 5', '01-01-1975', '', 'N', 'Y']]));
        $this->assertStringContainsString(__('vacancymaster.proposal.working_list.match.c_marked', ['name' => 'Officer 5']), implode(' ', $this->errorsOf($batch, 6)));

        // 1005 replaced by someone the record does not name: imported, but 1005 is missing.
        $batch = $this->preview($this->rows([5 => ['5', '10055', 'Officer 55', '01-01-1975', '', 'N', 'N']]));
        $this->assertSame(0, (int) $batch->rejected_count);
        $this->actingAs($this->ao)->post(route('dpc-proposals.imports.commit', [$this->proposal, $batch]))->assertSessionHasNoErrors();

        $reconciliation = app(ProposalVacancyPosition::class)->reconcile($this->proposal->refresh());
        $this->assertFalse($reconciliation['matches']);
        $this->assertSame([['kind' => 'C', 'name' => 'Officer 5 (1005)']], $reconciliation['missing']);
    }

    public function test_the_b1_and_b2_eligibility_rules_are_the_records_and_unchanged(): void
    {
        $breakdown = app(ProposalVacancyPosition::class)->for($this->proposal)->breakdown;

        // B1 ends 30-09-2026, inside the year: counted. B2 away since 01-07-2024 — over a
        // year by 31-12-2026, no promotion made: counted.
        $this->assertSame([1, 1], [$breakdown['deputation_in_vacancy'], $breakdown['deputation_out_vacancy']]);
    }
}
