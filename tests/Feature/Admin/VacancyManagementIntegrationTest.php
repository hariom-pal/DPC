<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\Dpc\Enums\DpcProposalStatus;
use App\Domain\Dpc\Enums\VacancyPositionStatus;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Dpc\Models\DpcVacancy;
use App\Domain\Dpc\Models\DpcVacancyCalculation;
use App\Domain\Dpc\Models\DpcWorkingOfficer;
use App\Domain\Dpc\Models\VacancyPosition;
use App\Domain\Dpc\Services\DpcProposalCompletenessService;
use App\Domain\Dpc\Services\DpcProposalService;
use App\Domain\Dpc\Services\ProposalVacancyPosition;
use App\Domain\Dpc\Services\VacancyCalculationService;
use App\Domain\Dpc\Services\VacancyMasterService;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\Master\Models\RecruitmentRule;
use App\Domain\Master\Models\ReservationCategory;
use App\Domain\Master\Models\VacancyType;
use App\Domain\PreDpc\Services\PreDpcProposalService;
use App\Domain\Shared\Workflow\WorkflowException;
use App\Domain\Signature\Models\Signature;
use App\Enums\MasterStatus;
use App\Enums\Role;
use Database\Seeders\LookupMasterSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CompletesDpcProposals;
use Tests\Concerns\RaisesDpcProposals;
use Tests\TestCase;

/**
 * Vacancy Management as the single source of a new proposal's vacancy figures
 * (2026-10-17): the Administrator's finalized record, read-only to the AO, the same
 * results as the Working Officers chart for the same facts, and no change to
 * proposals raised before.
 */
class VacancyManagementIntegrationTest extends TestCase
{
    use CompletesDpcProposals;
    use RaisesDpcProposals;
    use RefreshDatabase;

    private const YEAR = 2026;

    private User $admin;

    private User $ao;

    private Department $department;

    private DepartmentPost $from;

    private DepartmentPost $to;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(LookupMasterSeeder::class);
        Storage::fake((string) config('dpc.documents.disk', 'local'));

        // Single pool, as in production today.
        config(['dpc.reservation.category_wise' => false, 'dpc.vacancy_master.source_for_new_proposals' => 'vacancy_master']);

        $this->admin = User::factory()->create();
        $this->admin->assignRole(Role::Admin->value);

        $this->department = Department::query()->create(['code' => 'SE', 'name' => 'School Education', 'status' => 'active']);
        // Allotted in the department (2026-12-08: an officer is posted to none).
        $this->ao = User::factory()->create();
        $this->allotInDepartment($this->ao, $this->department);
        $this->ao = $this->ao->fresh();

        $this->from = $this->makePost('Lecturer');
        $this->to = $this->makePost('Deputy Director');

        // The promotion post's Recruitment Rule; each scenario sets its share.
        $this->rule = RecruitmentRule::query()->create([
            'post_id' => $this->to->id, 'version' => 1, 'government_order_number' => 'GO/RR/1',
            'direct_recruitment_pct' => 25, 'promotion_recruitment_pct' => 75,
            'effective_from' => '2020-01-01', 'status' => MasterStatus::Active->value,
        ]);
    }

    private RecruitmentRule $rule;

    private function makePost(string $name, ?Department $department = null): DepartmentPost
    {
        $post = new DepartmentPost([
            'department_id' => ($department ?? $this->department)->id,
            'name' => $name,
            'class_level' => 'II',
            'effective_from' => '2020-01-01',
            'retirement_age' => 60,
        ]);
        $post->status = MasterStatus::Active;
        $post->active_flag = 1;
        $post->save();

        return $post;
    }

    private function raise(string $source = 'vacancy_master'): DpcProposal
    {
        config(['dpc.vacancy_master.source_for_new_proposals' => $source]);
        $proposal = $this->raiseDpc($this->ao, $this->from, $this->to);
        config(['dpc.vacancy_master.source_for_new_proposals' => 'vacancy_master']);

        return $proposal;
    }

    /**
     * The promotion share: the Pre-DPC's, which a record kept per Pre-DPC reads
     * (2026-10-30), and the Recruitment Rule's, which a chart reads.
     */
    private function share(DpcProposal $proposal, string $promotion): void
    {
        $rule = $proposal->recruitment_rule_id === null ? $this->rule : RecruitmentRule::query()->findOrFail($proposal->recruitment_rule_id);
        $rule->forceFill(['promotion_recruitment_pct' => $promotion, 'direct_recruitment_pct' => 100 - (float) $promotion])->save();
        $proposal->preDpcProposal?->forceFill(['promotion_recruitment_pct' => $promotion, 'direct_recruitment_pct' => 100 - (float) $promotion])->save();
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->create('order.pdf', 20, 'application/pdf');
    }

    /**
     * The department's record, through the service the screens use: sanctioned,
     * our working officers, and one retirement row per officer retiring on 30 June.
     * Opened under the approved Pre-DPC of the post and year (2026-10-30).
     *
     * @param  list<array{reason: string, quota: string, count: int}>  $anticipated
     */
    private function finalize(int $sanctioned, int $promotion, int $direct, array $anticipated = [], ?Department $department = null, int $year = self::YEAR, ?DepartmentPost $post = null): VacancyPosition
    {
        $department ??= $this->department;
        $post ??= $this->to;
        $feeder = $department->is($this->department) ? $this->from : $this->makePost('Feeder '.$post->id, $department);
        $this->sanctioningPreDpc($feeder, $post, $year);

        $service = app(VacancyMasterService::class);
        $position = $service->openDraft($department, $post, $year, $this->admin);

        $service->saveSanctionedStrength($position, ['sanctioned_total' => $sanctioned, 'order_number' => 'SANC/'.$year, 'order_date' => $year.'-01-02'], $this->pdf(), $this->admin);
        // The figure entered includes the officers named as C rows below (2026-11-04).
        $service->saveWorkingStrength($position->fresh(), [
            'working_total' => $promotion + $direct, 'working_direct' => $direct, 'working_promotion' => $promotion,
            'order_number' => 'EST/'.$year, 'order_date' => $year.'-01-02',
        ], $this->pdf(), $this->admin);

        $n = 0;

        foreach ($anticipated as $entry) {
            for ($i = 0; $i < $entry['count']; $i++) {
                $service->addEntry($position->fresh(), [
                    'kind' => 'anticipated', 'reason' => $entry['reason'], 'officer_name' => 'Retiring Officer '.(++$n),
                    'employee_number' => (string) (40000 + $n),
                    // At 60, born in June: retires on 30 June of the year.
                    'date_of_birth' => ($year - 60).'-06-15',
                    'effective_date' => $year.'-06-30',
                ], null, $this->admin);
            }
        }

        return $service->finalize($position->fresh(), $this->admin);
    }

    /**
     * The same facts as a Working Officers chart: promotion and direct officers, one
     * promotion officer per anticipated retirement retiring on 30 June, the rest vacant.
     */
    private function chart(DpcProposal $proposal, int $sanctioned, int $promotion, int $direct, int $retiring): void
    {
        $category = ReservationCategory::query()->where('code', 'UR')->value('id');
        $rows = [];

        for ($i = 0; $i < $sanctioned; $i++) {
            $sn = $i + 1;
            $row = ['sn' => $sn, 'reservation_category_id' => $category];

            if ($i < $promotion + $direct) {
                $row += [
                    'status' => DpcWorkingOfficer::STATUS_WORKING,
                    'source' => $i < $promotion ? DpcWorkingOfficer::SOURCE_PROMOTION : DpcWorkingOfficer::SOURCE_DIRECT,
                    'name' => 'Officer '.$sn,
                    'dob' => '1970-01-01',
                    'date_of_retirement' => $i < $retiring ? self::YEAR.'-06-30' : null,
                ];
            } else {
                $row['status'] = DpcWorkingOfficer::STATUS_VACANT;
            }

            $rows[] = $row;
        }

        $service = app(DpcProposalService::class);
        $service->saveWorkingOfficers($proposal, $rows, $this->ao);
        $service->saveVacancies($proposal->refresh(), $this->ao);
    }

    // ======================================= The department's area, not the Admin's

    public function test_the_ao_opens_a_record_by_post_and_year_in_the_departments_area(): void
    {
        $this->actingAs($this->ao)
            ->get(route('vacancy-management.index'))
            ->assertOk()
            ->assertSee('Deputy Director')
            ->assertSee('Lecturer');

        $this->actingAs($this->ao)
            ->get(route('vacancy-management.go', ['department_id' => $this->department->id, 'post' => 'Deputy Director', 'year' => self::YEAR]))
            ->assertRedirect(route('vacancy-records.show', [$this->department, self::YEAR, $this->to]));

        // A post of another department is not offered through this one.
        $other = Department::query()->create(['code' => 'PW', 'name' => 'Public Works', 'status' => 'active']);
        $this->makePost('Assistant Engineer', $other);

        $this->actingAs($this->ao)
            ->get(route('vacancy-management.go', ['department_id' => $this->department->id, 'post' => 'Assistant Engineer', 'year' => self::YEAR]))
            ->assertSessionHasErrors('post');
    }

    public function test_the_whole_trail_of_a_record_is_shown_across_revisions(): void
    {
        $position = $this->finalize(12, 7, 2, [['reason' => 'retirement', 'quota' => 'promotion', 'count' => 1]]);
        $draft = app(VacancyMasterService::class)->revise($position->fresh(), 'Strength revised.', $this->ao);
        app(VacancyMasterService::class)->saveSanctionedStrength($draft, ['sanctioned_total' => 14, 'order_number' => 'SANC/2', 'order_date' => '2026-03-01', 'correction_reason' => 'New order.'], $this->pdf(), $this->ao);

        $this->actingAs($this->ao)
            ->get(route('vacancy-records.show', [$this->department, self::YEAR, $this->to]))
            ->assertOk()
            ->assertSee('id="vacancy-trail"', false)
            ->assertSee($this->ao->name)
            // Revision 1's steps and revision 2's, newest first.
            ->assertSeeInOrder([
                'corrected from 12 to 14',
                'Revision 2 opened',
                'finalized (revision 1)',
                'Anticipated — Retiring Officer 1',
                'Working strength for Deputy Director, 2026 recorded',
                'Sanctioned strength for Deputy Director, 2026 recorded: 12',
                'draft opened',
            ]);
    }

    public function test_the_record_list_is_filtered_and_keeps_each_years_figures(): void
    {
        $this->finalize(12, 7, 2, [], null, 2025);
        $this->finalize(20, 15, 2, [], null, 2026);

        $this->actingAs($this->ao)->get(route('vacancy-management.index', ['year' => 2025]))
            ->assertOk()
            ->assertSee('data-vacancy-record', false)
            ->assertSeeInOrder(['2025', 'Deputy Director', '12']);

        $years = VacancyPosition::query()->where('post_name', 'Deputy Director')->orderBy('vacancy_year')->pluck('sanctioned_strength', 'vacancy_year')->all();
        $this->assertSame([2025 => 12, 2026 => 20], $years, 'Each year keeps its own sanctioned strength.');
    }

    /**
     * 2026-11-02: Vacancy Management is in neither the top menu nor the
     * Administrator's area. The department's Department Admin keeps the records
     * (2026-12-08; the Authorized Officer until then), own department only; the
     * Authorized Officer reads them; the Administrator has no access.
     */
    public function test_the_department_admin_keeps_own_department_records_and_the_admin_has_no_vacancy_management(): void
    {
        $this->assertFalse(Route::has('admin.vacancy-management.index'));
        $this->actingAs($this->admin)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertDontSee(route('vacancy-management.index'), false)
            ->assertDontSee('admin/vacancy-types', false);
        $this->actingAs($this->admin)->get(route('vacancy-management.index'))->assertForbidden();

        $this->actingAs($this->ao)->get(route('dashboard'))->assertOk()->assertDontSee('href="'.route('vacancy-management.index').'"', false);

        $this->sanctioningPreDpc($this->from, $this->to, self::YEAR);
        $this->actingAs($this->ao)->post(route('vacancy-records.open', [$this->department, self::YEAR, $this->to]))->assertForbidden();
        $this->assertSame(0, VacancyPosition::query()->count(), 'The AO reads, and does not open.');
        $departmentAdmin = User::factory()->assignedTo($this->department, Role::DepartmentAdmin)->create();
        $this->actingAs($departmentAdmin)->post(route('vacancy-records.open', [$this->department, self::YEAR, $this->to]))->assertRedirect();
        $this->assertSame(1, VacancyPosition::query()->where('department_id', $this->department->id)->count());

        // Another department is neither listed nor reachable.
        $other = Department::query()->create(['code' => 'PW', 'name' => 'Public Works', 'status' => 'active']);
        $this->actingAs($departmentAdmin)
            ->get(route('vacancy-management.go', ['department_id' => $other->id, 'post' => 'Deputy Director', 'year' => self::YEAR]))
            ->assertForbidden();
    }

    public function test_the_vacancy_type_screens_are_gone_and_the_rows_survive(): void
    {
        $this->assertFalse(Route::has('admin.vacancy-types.index'));
        $this->actingAs($this->admin)->get(route('admin.master-data.template', 'vacancy-types'))->assertNotFound();
        $this->actingAs($this->admin)->post(route('admin.master-data.import', 'vacancy-types'), [
            'file' => UploadedFile::fake()->createWithContent('t.csv', "code,name_en,name_hi,status\nX,X,X,active\n"),
        ])->assertNotFound();

        $this->assertSame(['clear', 'from_deputation', 'from_promotion', 'from_retirement'], VacancyType::query()->orderBy('code')->pluck('code')->all());
    }

    // ======================================== the figures a proposal reads

    /**
     * @return array<string, array{0: int, 1: int, 2: int, 3: string, 4: int, 5: int}>
     */
    public static function scenarios(): array
    {
        return [
            // A = 12 − 9 = 3, C = 1 → 4; 4 × 75% = 3 promotion, 1 direct.
            'retirement in the year' => [12, 9, 1, '75.00', 3, 1],
            // A = 10 − 5 = 5 → 5; 5 × 55% = 2.75 → rule 1.3 rounds to 3 promotion, 2 direct.
            'share rounded' => [10, 5, 0, '55.00', 3, 2],
            // A = 8 − 5 = 3, C = 2 → 5; all promotion.
            'all promotion' => [8, 5, 2, '100.00', 5, 0],
        ];
    }

    /**
     * A record kept per Pre-DPC (2026-10-30): total = A + B + C, the promotion
     * vacancy the Pre-DPC's share of it, read by the proposal unchanged.
     */
    #[DataProvider('scenarios')]
    public function test_the_proposal_reads_the_records_total_and_the_pre_dpc_share(int $sanctioned, int $working, int $retiring, string $share, int $promotion, int $direct): void
    {
        $master = $this->raise('vacancy_master');
        $this->share($master, $share);

        $anticipated = $retiring > 0 ? [['reason' => 'retirement', 'quota' => 'promotion', 'count' => $retiring]] : [];
        $this->finalize($sanctioned, $working, 0, $anticipated);

        $b = app(VacancyCalculationService::class)->breakdown($master->fresh());

        $this->assertSame($sanctioned, $b->sanctionedStrength);
        $this->assertSame($working, $b->workingStrength);
        $this->assertSame($sanctioned - $working + $retiring, $b->totalVacancy);
        $this->assertSame($retiring, $b->retirementVacancy);
        $this->assertSame($promotion, $b->promotionVacancy);
        $this->assertSame($direct, $b->directRecruitmentVacancy);
    }

    // ===================================================== the AO's proposal

    public function test_the_ao_sees_the_finalized_figures_read_only_and_uploads_only_the_working_officers_list(): void
    {
        $proposal = $this->raise();
        $this->share($proposal, '75.00');
        $this->finalize(12, 7, 2, [['reason' => 'retirement', 'quota' => 'promotion', 'count' => 1]]);

        $this->actingAs($this->ao)->get(route('dpc-proposals.working-officers', $proposal))
            ->assertOk()
            ->assertSee('Vacancy position (Vacancy Management)')
            ->assertSee('data-admin-vacancy="promotion_vacancy">3<', false)
            ->assertSee('data-admin-vacancy="sanctioned">12<', false)
            // Step 1: the list is uploaded, never typed.
            ->assertSee('value="currently_working_us"', false)
            ->assertSee('id="working-list-missing"', false)
            ->assertDontSee('name="officers[', false);

        // The proposal's own page shows the same record in its S16 section, each
        // officer with the EMP ID recorded and the Operational Date (2026-12-16).
        $this->actingAs($this->ao)->get(route('dpc-proposals.show', $proposal))
            ->assertOk()
            ->assertSee('data-admin-vacancy="promotion_vacancy">3<', false)
            ->assertSeeInOrder([__('vacancymaster.proposal.figures.emp_id'), __('ui.count'), 'Operational Date'], false)
            ->assertSee('<td data-emp-id>40001</td>', false);

        config(['dpc.manual_entry.working_officers' => true]);
        $this->actingAs($this->ao)->put(route('dpc-proposals.working-officers.update', $proposal), [
            'officers' => [['sn' => 1, 'status' => 'vacant', 'reservation_category_id' => ReservationCategory::query()->value('id')]],
        ])->assertForbidden();

        $this->assertSame(0, $proposal->workingOfficers()->count());
    }

    /** 2026-11-16: a working strength of zero has no officer to list, so no list is asked for. */
    public function test_a_working_strength_of_zero_asks_for_no_working_officers_list(): void
    {
        $proposal = $this->raise();
        $this->share($proposal, '75.00');
        $this->finalize(4, 0, 0);

        $reconciliation = app(ProposalVacancyPosition::class)->reconcile($proposal->fresh());
        $this->assertTrue($reconciliation['not_needed']);
        $this->assertTrue($reconciliation['matches'], 'The Seniority List is not held back for a list that cannot exist.');

        $this->actingAs($this->ao)->get(route('dpc-proposals.working-officers', $proposal))
            ->assertOk()
            ->assertSee('id="working-list-not-needed"', false)
            ->assertDontSee('id="working-list-missing"', false);

        $section = collect(app(DpcProposalCompletenessService::class)->checklist($proposal->fresh()))->firstWhere('key', 'vacancy_master');
        $this->assertNotSame((string) __('vacancymaster.proposal.working_list.section_missing'), $section['detail']);
    }

    public function test_without_a_finalized_record_the_proposal_says_so_and_cannot_be_submitted(): void
    {
        $proposal = $this->raise();

        // A draft is not authoritative either.
        app(VacancyMasterService::class)->openDraft($this->department, $this->to, self::YEAR, $this->admin);

        $this->actingAs($this->ao)->get(route('dpc-proposals.working-officers', $proposal))
            ->assertOk()
            ->assertSee('Vacancy information for the selected Department, Post and Year has not yet been finalized in Vacancy Management.');

        $section = collect(app(DpcProposalCompletenessService::class)->checklist($proposal))->firstWhere('key', 'vacancy_master');
        $this->assertFalse($section['complete']);

        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $proposal));
        $this->assertSame(DpcProposalStatus::Draft, $proposal->fresh()->status);
    }

    public function test_a_record_of_another_year_or_department_is_never_used(): void
    {
        $proposal = $this->raise();
        $this->share($proposal, '75.00');

        $this->finalize(12, 7, 2, [], null, 2025);
        $other = Department::query()->create(['code' => 'PW', 'name' => 'Public Works', 'status' => 'active']);
        $otherPost = $this->makePost('Deputy Director', $other);
        RecruitmentRule::query()->create([
            'post_id' => $otherPost->id, 'version' => 1, 'government_order_number' => 'GO/RR/2',
            'direct_recruitment_pct' => 25, 'promotion_recruitment_pct' => 75,
            'effective_from' => '2020-01-01', 'status' => MasterStatus::Active->value,
        ]);
        $this->finalize(12, 7, 2, [], $other, self::YEAR, $otherPost);

        $breakdown = app(VacancyCalculationService::class)->breakdown($proposal->fresh());
        $this->assertNull($breakdown->sanctionedStrength);
        $this->assertNull($breakdown->promotionVacancy);
    }

    public function test_submission_pins_the_record_writes_the_vacancy_and_a_later_revision_changes_nothing(): void
    {
        $proposal = $this->raise();
        $this->share($proposal, '75.00');
        $position = $this->finalize(12, 7, 2, [['reason' => 'retirement', 'quota' => 'promotion', 'count' => 1]]);

        $this->makeProposalSubmittable($proposal, $this->ao);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $proposal))->assertSessionHasNoErrors();

        $proposal->refresh();
        $this->assertSame(DpcProposalStatus::Submitted, $proposal->status);
        $this->assertSame($position->id, $proposal->vacancy_position_id);
        $this->assertSame(3, (int) $proposal->vacancies()->sum('count'), 'The promotion vacancy the scoring engine fills.');
        $this->assertSame(1, $proposal->vacancies()->whereHas('vacancyType', fn ($q) => $q->where('code', 'from_promotion'))->sum('count'));
        $this->assertSame(1, DpcVacancyCalculation::query()->where('dpc_proposal_id', $proposal->id)->count());

        // The Administrator revises the year's record afterwards.
        $service = app(VacancyMasterService::class);
        $draft = $service->revise($position->fresh(), 'Strength revised.', $this->admin);
        $service->saveSanctionedStrength($draft, ['sanctioned_total' => 20, 'order_number' => 'SANC/2', 'order_date' => '2026-03-01', 'correction_reason' => 'New order.'], $this->pdf(), $this->admin);
        $service->finalize($draft->fresh(), $this->admin);

        $breakdown = app(VacancyCalculationService::class)->breakdown($proposal->fresh());
        $this->assertSame(12, $breakdown->sanctionedStrength, 'A submitted proposal keeps the revision it was submitted with.');
        $this->assertSame(3, $breakdown->promotionVacancy);
    }

    /**
     * A section revision approved by the AO reaches the DPC raised on the record — one
     * DPC per Pre-DPC — until the CGPSC result. Since the confirmed workflow of
     * 2026-12-16 the section is unlocked only while the DPC is in the AO's hands:
     * with the AH, it is returned first; and the DPC goes to the AH again only once
     * the AO has approved the corrected section.
     */
    public function test_an_approved_section_revision_reaches_the_dpc_returned_by_the_ah(): void
    {
        $proposal = $this->raise();
        $this->share($proposal, '75.00');
        $position = $this->finalize(12, 7, 2, [['reason' => 'retirement', 'quota' => 'promotion', 'count' => 1]]);

        $this->makeProposalSubmittable($proposal, $this->ao);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $proposal))->assertSessionHasNoErrors();
        $this->assertSame($position->id, $proposal->fresh()->vacancy_position_id);

        $service = app(VacancyMasterService::class);

        // With the AH: no unlock.
        try {
            $service->unlockSection($position->fresh(), 'strength', 'New sanction order.', $this->ao);
            $this->fail('A section was unlocked while the DPC was with the AH.');
        } catch (WorkflowException $e) {
            $this->assertStringContainsString((string) $proposal->dpc_code, $e->getMessage());
        }
        $this->assertSame(VacancyPositionStatus::Finalized, $position->fresh()->status);

        // The AH returns it to the AO.
        $ah = User::query()->findOrFail($proposal->fresh()->currentAllotment->ah_user_id);
        $this->actingAs($ah)->post(route('dpc-proposals.return', $proposal), ['return_remarks' => 'Sanctioned strength is wrong.'])->assertSessionHasNoErrors();
        $this->assertSame(DpcProposalStatus::Returned, $proposal->fresh()->status);

        $draft = $service->unlockSection($position->fresh(), 'strength', 'New sanction order.', $this->ao);
        $service->saveSanctionedStrength($draft, ['sanctioned_total' => 20, 'order_number' => 'SANC/2', 'order_date' => '2026-03-01', 'correction_reason' => 'New order.'], $this->pdf(), $this->ao);

        // Not back to the AH while the section is open, nor while it waits for the AO.
        $this->assertNotNull(app(DpcProposalService::class)->correctionBlocker($proposal->fresh()));
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $proposal))->assertSessionHasErrors('workflow');
        $service->submitRevision($draft->fresh(), $this->ao);
        $this->assertNotNull(app(DpcProposalService::class)->correctionBlocker($proposal->fresh()));

        $result = $service->approveRevision($draft->fresh(), $this->ao);

        $proposal->refresh();
        $this->assertSame($draft->id, $proposal->vacancy_position_id);
        $this->assertSame(20, $proposal->sanctioned_post_count);
        $this->assertSame(20, app(VacancyCalculationService::class)->breakdown($proposal)->sanctionedStrength);
        $this->assertSame(1, count($result['updated']));
        $this->assertSame([], $result['kept']);
        $this->assertNull(app(DpcProposalService::class)->correctionBlocker($proposal));
    }

    /**
     * The AH returns the DPC; the AO has the Pre-DPC corrected (here its promotion
     * share). On the AO's Accept the year's record is frozen again under the
     * corrected order as a new revision — the finalized one superseded, never
     * rewritten — and the same DPC is calculated again from it; its number,
     * revision, entered data and past eSigns stay as they were, and it must be
     * submitted to the AH again (2026-12-16).
     */
    public function test_a_corrected_pre_dpc_recalculates_the_returned_dpc_which_goes_to_the_ah_again(): void
    {
        $proposal = $this->raise();
        $this->share($proposal, '75.00');
        $position = $this->finalize(12, 7, 2, [['reason' => 'retirement', 'quota' => 'promotion', 'count' => 1]]);

        $this->makeProposalSubmittable($proposal, $this->ao);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $proposal))->assertSessionHasNoErrors();
        $ah = User::query()->findOrFail($proposal->fresh()->currentAllotment->ah_user_id);
        $this->actingAs($ah)->post(route('dpc-proposals.return', $proposal), ['return_remarks' => 'Promotion share is wrong.'])->assertSessionHasNoErrors();

        $proposal->refresh();
        $this->assertSame(DpcProposalStatus::Returned, $proposal->status);
        $this->assertSame(3, app(VacancyCalculationService::class)->breakdown($proposal)->promotionVacancy);
        $code = $proposal->dpc_code;
        $revision = $proposal->revision_number;
        $working = $proposal->workingOfficers()->count();
        $signatures = Signature::query()->where('signable_type', $proposal->getMorphClass())->where('signable_id', $proposal->id)
            ->orderBy('id')->get()->map(fn (Signature $sig): array => $sig->getRawOriginal())->all();
        $this->assertNotEmpty($signatures, 'The AO eSigned the submission.');
        $calculations = DpcVacancyCalculation::query()->where('dpc_proposal_id', $proposal->id)->count();

        // The corrected order: what the AO's Accept does with it (PreDpcProposalService::approve).
        $preDpc = $proposal->preDpcProposal;
        $amendment = app(PreDpcProposalService::class)->amend($preDpc, $this->ao);
        $amendment->forceFill(['promotion_recruitment_pct' => '100.00', 'direct_recruitment_pct' => '0.00', 'status' => 'approved', 'approved_at' => now()])->save();
        $this->assertNull(app(DpcProposalService::class)->amendmentRefusal($proposal, $amendment));
        $rebased = app(VacancyMasterService::class)->rebaseOnCorrectedPreDpc($amendment->fresh(), $this->ao);
        app(DpcProposalService::class)->adoptAmendedPreDpc($proposal->fresh(), $amendment->fresh(), $this->ao, $rebased?->id);

        // A new revision of the record under the corrected order; the old one superseded, unchanged.
        $this->assertNotNull($rebased);
        $this->assertSame($position->revision + 1, $rebased->revision);
        $this->assertSame($amendment->id, $rebased->pre_dpc_proposal_id);
        $this->assertSame('100.00', number_format((float) $rebased->promotion_percentage, 2, '.', ''));
        $old = $position->fresh();
        $this->assertSame(VacancyPositionStatus::Superseded, $old->status);
        $this->assertSame($position->breakdown, $old->breakdown, 'The superseded record keeps its frozen figures.');

        // The same DPC, calculated again from it.
        $proposal->refresh();
        $this->assertSame($amendment->id, $proposal->pre_dpc_proposal_id);
        $this->assertSame($rebased->id, $proposal->vacancy_position_id);
        $promotion = app(VacancyCalculationService::class)->breakdown($proposal)->promotionVacancy;
        $this->assertSame((int) $rebased->promotion_vacancy, $promotion);
        $this->assertNotSame(3, $promotion, 'The corrected share changes the promotion vacancy.');
        $this->assertSame($calculations + 1, DpcVacancyCalculation::query()->where('dpc_proposal_id', $proposal->id)->count(), 'Calculated again, the earlier calculation kept.');
        $this->assertSame($code, $proposal->dpc_code);
        $this->assertSame($revision, $proposal->revision_number);
        $this->assertSame($working, $proposal->workingOfficers()->count());
        $this->assertSame($signatures, Signature::query()->where('signable_type', $proposal->getMorphClass())->where('signable_id', $proposal->id)
            ->orderBy('id')->get()->map(fn (Signature $sig): array => $sig->getRawOriginal())->all());

        // Still with the AO: the AH acts only once it is submitted again.
        $this->assertSame(DpcProposalStatus::Returned, $proposal->status);
        $this->assertFalse($ah->fresh()->can('approve', $proposal));
        // The returned revision is verified afresh before it goes (existing rule).
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $proposal))->assertSessionHasErrors();
        $this->assertSame(DpcProposalStatus::Returned, $proposal->fresh()->status);
        $this->makeProposalSubmittable($proposal->fresh(), $this->ao);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $proposal))->assertSessionHasNoErrors();
        $proposal->refresh();
        $this->assertSame(DpcProposalStatus::Submitted, $proposal->status);
        $this->assertSame($rebased->id, $proposal->vacancy_position_id);
        $this->assertTrue($ah->fresh()->can('approve', $proposal));
    }

    public function test_the_promotion_vacancy_reaches_the_main_list(): void
    {
        $proposal = $this->raise();
        $this->share($proposal, '100.00');
        $this->finalize(8, 6, 0);

        $this->makeProposalSubmittable($proposal, $this->ao);
        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $proposal))->assertSessionHasNoErrors();

        $this->assertSame(2, (int) DpcVacancy::query()->where('dpc_proposal_id', $proposal->id)->sum('count'));
        $this->assertSame(2, app(VacancyCalculationService::class)->summary($proposal->fresh())['promotion_vacancy']);
    }

    // ===================================================== history is protected

    public function test_a_proposal_raised_on_the_chart_keeps_the_chart(): void
    {
        $chart = $this->raise('chart');
        $this->share($chart, '75.00');
        $this->finalize(12, 7, 2);
        $this->chart($chart->fresh(), 12, 7, 2, 0);

        $this->assertSame('chart', $chart->fresh()->vacancy_source);
        $this->assertFalse($chart->fresh()->usesVacancyMaster());
        $this->assertSame(12, $chart->workingOfficers()->count(), 'Its chart rows are still the source.');
        $this->assertSame(['clear'], $chart->vacancies()->with('vacancyType')->get()->pluck('vacancyType.code')->unique()->values()->all());
    }

    public function test_another_departments_officer_cannot_see_the_figures(): void
    {
        $proposal = $this->raise();
        $other = Department::query()->create(['code' => 'PW', 'name' => 'Public Works', 'status' => 'active']);
        $intruder = User::factory()->assignedTo($other->id, Role::AuthorizedOfficer)->create();

        $this->actingAs($intruder)->get(route('dpc-proposals.working-officers', $proposal))->assertForbidden();
    }
}
