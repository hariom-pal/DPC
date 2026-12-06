<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Dpc\Validation\DpcRowRules;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\Master\Models\Designation;
use App\Domain\Master\Models\ReservationCategory;
use App\Domain\PreviousDpc\Models\PreviousDpcRecord;
use App\Enums\MasterStatus;
use App\Enums\Role;
use App\Support\Validation\EmployeeCode;
use Database\Seeders\LookupMasterSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CompletesDpcProposals;
use Tests\Concerns\RaisesDpcProposals;
use Tests\TestCase;

/**
 * CGPSC correction list, item 7 (2026-12-06): an Employee Code is digits 0–9
 * only. It stays text — `00123` keeps its leading zeros — and a code already
 * stored on the record being edited does not block an unrelated save; a changed
 * code meets the rule. Existing records are never rewritten.
 */
class EmployeeCodeNumericTest extends TestCase
{
    use CompletesDpcProposals;
    use RaisesDpcProposals;
    use RefreshDatabase;

    private Department $department;

    private User $ao;

    private DpcProposal $proposal;

    private ReservationCategory $ur;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dpc.manual_entry.seniority_list' => true]);
        $this->seed([RolesAndPermissionsSeeder::class, LookupMasterSeeder::class]);

        $this->department = Department::query()->create(['code' => 'HE', 'name' => 'Higher Education Department', 'status' => 'active']);
        $this->ao = User::factory()->assignedTo($this->department->id, Role::AuthorizedOfficer)->create();
        $from = DepartmentPost::query()->create(['department_id' => $this->department->id, 'name' => 'Under Secretary', 'class_level' => 'I', 'status' => 'active']);
        $to = DepartmentPost::query()->create(['department_id' => $this->department->id, 'name' => 'Deputy Secretary', 'class_level' => 'I', 'status' => 'active']);
        $this->ur = ReservationCategory::query()->where('code', 'UR')->firstOrFail();

        $this->actingAs($this->ao)->post(route('dpc-proposals.store'), $this->dpcStorePayload($this->sanctioningPreDpc($from->id, $to->id)));
        $this->proposal = DpcProposal::query()->latest('id')->firstOrFail();
    }

    /** @return array<string, array{string}> */
    public static function accepted(): array
    {
        return ['plain' => ['12345'], 'leading zeros' => ['00123']];
    }

    /** @return array<string, array{string}> */
    public static function refused(): array
    {
        return [
            'letters first' => ['ABC123'],
            'letters last' => ['123ABC'],
            'hyphen' => ['12-34'],
            'space' => ['12 34'],
            'decimal point' => ['12.34'],
            'sign' => ['+123'],
        ];
    }

    #[DataProvider('accepted')]
    public function test_the_rule_accepts_digits_only(string $code): void
    {
        $this->assertTrue(Validator::make(['c' => $code], ['c' => ['required', 'string', new EmployeeCode]])->passes());
    }

    #[DataProvider('refused')]
    public function test_the_rule_refuses_anything_but_digits(string $code): void
    {
        $validator = Validator::make(['c' => $code], ['c' => ['required', 'string', new EmployeeCode]]);

        $this->assertTrue($validator->fails());
        $this->assertSame(__('messages.errors.employee_code_digits'), $validator->errors()->first('c'));
    }

    public function test_empty_is_left_to_each_forms_own_required_or_nullable_rule(): void
    {
        $this->assertTrue(Validator::make(['c' => ''], ['c' => ['nullable', 'string', new EmployeeCode]])->passes());
        $this->assertTrue(Validator::make(['c' => null], ['c' => ['nullable', 'string', new EmployeeCode]])->passes());
        $this->assertTrue(Validator::make(['c' => ''], ['c' => ['required', 'string', new EmployeeCode]])->fails());
    }

    public function test_a_number_is_not_a_code_so_a_json_integer_is_refused(): void
    {
        $this->assertTrue(Validator::make(['c' => 12345], ['c' => [new EmployeeCode]])->fails());
    }

    public function test_a_stored_code_is_kept_but_a_new_one_must_be_digits(): void
    {
        $this->assertTrue(Validator::make(['c' => 'EMP-OLD'], ['c' => [new EmployeeCode(['EMP-OLD'])]])->passes());
        $this->assertTrue(Validator::make(['c' => 'EMP-NEW'], ['c' => [new EmployeeCode(['EMP-OLD'])]])->fails());
    }

    /** The import templates read the same row rules, without any kept code. */
    public function test_the_import_row_rules_apply_the_same_rule(): void
    {
        foreach ([DpcRowRules::seniorityEntry(), DpcRowRules::workingOfficer(), DpcRowRules::evaluationRow()] as $rules) {
            $this->assertNotEmpty(array_filter($rules['employee_number'], fn (mixed $rule): bool => $rule instanceof EmployeeCode));
            $this->assertTrue(Validator::make(['employee_number' => '00123'], ['employee_number' => $rules['employee_number']])->passes());
            $this->assertTrue(Validator::make(['employee_number' => 'ABC123'], ['employee_number' => $rules['employee_number']])->fails());
        }
    }

    private function entry(int $sn, string $code): array
    {
        return [
            'seniority_number' => $sn,
            'employee_number' => $code,
            'name' => "US{$sn}",
            'dob' => '1964-03-20',
            'qualification' => '11th',
            'promotion_to_post' => 'Under Secretary',
            'promotion_from_post' => 'Under Secretary',
            'reservation_category_id' => $this->ur->id,
            'date_of_joining_service' => '1985-04-01',
            'date_of_posting_on_promotion_to_post' => '2015-06-01',
            'date_of_posting_on_promotion_from_post' => '2012-01-15',
        ];
    }

    private function saveSeniority(array $entries): TestResponse
    {
        return $this->actingAs($this->ao)->put(route('dpc-proposals.seniority-list.update', $this->proposal), [
            'entries' => $entries,
            'seniority_list_as_on' => $this->proposal->seniorityReferenceDate()->toDateString(),
        ]);
    }

    public function test_the_seniority_list_keeps_leading_zeros_as_text(): void
    {
        $this->saveSeniority([$this->entry(1, '12345'), $this->entry(2, '00123')])->assertSessionHasNoErrors();

        $this->assertSame(['12345', '00123'], $this->proposal->seniorityEntries()->orderBy('seniority_number')->pluck('employee_number')->all());
    }

    #[DataProvider('refused')]
    public function test_the_seniority_list_refuses_a_code_that_is_not_digits(string $code): void
    {
        $this->saveSeniority([$this->entry(1, $code)])->assertSessionHasErrors('entries.0.employee_number');

        $this->assertSame(0, $this->proposal->seniorityEntries()->count());
    }

    /**
     * An older alphanumeric code already on the list does not hold back a save made
     * for another correction; changing it to another non-digit code is refused.
     */
    public function test_a_legacy_code_does_not_block_an_unrelated_save_but_a_changed_one_must_be_digits(): void
    {
        $this->saveSeniority([$this->entry(1, '1001'), $this->entry(2, '1002')])->assertSessionHasNoErrors();
        // A code recorded before item 7, as it would be in an existing database.
        DB::table('dpc_seniority_entries')->where('dpc_proposal_id', $this->proposal->id)->where('seniority_number', 1)->update(['employee_number' => 'EMP-OLD']);

        $unrelated = $this->entry(1, 'EMP-OLD');
        $unrelated['name'] = 'US1 corrected';
        $this->saveSeniority([$unrelated, $this->entry(2, '1002')])->assertSessionHasNoErrors();
        $this->assertSame('EMP-OLD', $this->proposal->seniorityEntries()->where('seniority_number', 1)->value('employee_number'), 'The stored code is never rewritten.');

        $this->saveSeniority([$this->entry(1, 'EMP-NEW'), $this->entry(2, '1002')])->assertSessionHasErrors('entries.0.employee_number');
        $this->saveSeniority([$this->entry(1, '00777'), $this->entry(2, '1002')])->assertSessionHasNoErrors();
        $this->assertSame('00777', $this->proposal->seniorityEntries()->where('seniority_number', 1)->value('employee_number'));
    }

    /** The JSON endpoint the Department Admin's picker posts to. */
    public function test_the_officer_api_applies_the_same_rule(): void
    {
        $admin = User::factory()->assignedTo($this->department, Role::DepartmentAdmin)->create();
        $designation = Designation::query()->create(['name' => 'Executive Engineer', 'status' => MasterStatus::Active->value]);
        $payload = fn (mixed $code, string $email): array => [
            'employee_number' => $code, 'name' => 'Shri New Officer', 'email' => $email, 'mobile' => '9123456780',
            'gender' => 'M', 'date_of_birth' => '1980-05-01',
            'role' => Role::AuthorizedOfficer->value, 'email_code' => '123456', 'mobile_code' => '123456',
            'designation_id' => (string) $designation->id,
        ];
        // Six refusals in a row: the store route's otp-verify throttle is not what is under test.
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->actingAs($admin)->postJson(route('department.officers.otp'), ['email' => 'new.officer@cg.gov.in', 'mobile' => '9123456780'])->assertOk();

        foreach ([12345, 'ABC123', '123ABC', '12-34', '12 34', '12.34'] as $code) {
            $refused = $this->postJson(route('department.officers.store'), $payload($code, 'new.officer@cg.gov.in'));
            $this->assertSame(422, $refused->status(), var_export($code, true).': '.$refused->getContent());
            $refused->assertJsonValidationErrors('employee_number');
        }
        $this->assertFalse(User::query()->where('email', 'new.officer@cg.gov.in')->exists());

        $response = $this->postJson(route('department.officers.store'), $payload('00123', 'new.officer@cg.gov.in'));
        $this->assertSame(200, $response->status(), (string) $response->getContent());
        $this->assertSame('00123', User::query()->where('email', 'new.officer@cg.gov.in')->value('employee_number'));
    }

    public function test_previous_dpc_officer_lines_take_digit_codes_only(): void
    {
        $staff = User::factory()->create();
        $staff->assignRole(Role::CgpscStaff->value);
        $from = DepartmentPost::query()->create(['department_id' => $this->department->id, 'name' => 'Block Education Officer', 'class_level' => 'II', 'status' => 'active']);
        $record = fn (string $officers) => $this->actingAs($staff)->post(route('previous-dpcs.store'), [
            'department_id' => $this->department->id,
            'promotion_from_post_id' => $from->id,
            'promotion_to_post_id' => $this->proposal->promotion_to_post_id,
            'dpc_year' => 2022, 'held_on' => '2022-11-15', 'reference' => 'DPC/HE/2022/7',
            'order_number' => 'F-2/2022/PROMO', 'order_date' => '2022-12-01', 'eligible_count' => 12,
            'promoted_officers' => $officers,
            'minutes' => UploadedFile::fake()->create('minutes.pdf', 20, 'application/pdf'),
        ]);

        $record("00123, Shri A. Verma\nABC123, Smt. B. Sahu")->assertSessionHasErrors('promoted_officers');
        $this->assertSame(0, PreviousDpcRecord::query()->count());

        $record("00123, Shri A. Verma\nSmt. B. Sahu")->assertSessionHasNoErrors();
        $this->assertSame('00123', PreviousDpcRecord::query()->sole()->promoted_officers[0]['employee_number']);
    }
}
