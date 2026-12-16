<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\Dpc\Enums\VacancyEntryKind;
use App\Domain\Dpc\Enums\VacancyPositionStatus;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Dpc\Models\VacancyPosition;
use App\Domain\Dpc\Models\VacancyPositionEntry;
use App\Domain\Dpc\Services\DpcProposalCompletenessService;
use App\Domain\Dpc\Services\VacancyCalculationService;
use App\Domain\Dpc\Services\VacancyEngine;
use App\Domain\Dpc\Services\VacancyMasterService;
use App\Domain\Employee\Models\Employee;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\Master\Models\RecruitmentRule;
use App\Domain\PreDpc\Models\PreDpcProposal;
use App\Domain\Shared\Models\ActivityTimeline;
use App\Enums\MasterStatus;
use App\Enums\Role;
use Database\Seeders\LookupMasterSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CompletesDpcProposals;
use Tests\Concerns\RaisesDpcProposals;
use Tests\TestCase;

/**
 * Vacancy Management: the department's record of a post's vacancies for the year of
 * an approved Pre-DPC (2026-10-30): A clear + B deputation + C anticipated, and the
 * Pre-DPC's share of that total.
 */
class VacancyMasterTest extends TestCase
{
    use CompletesDpcProposals;
    use RaisesDpcProposals;
    use RefreshDatabase;

    private const YEAR = 2026;

    private User $admin;

    /** Reads the records (2026-12-08); the Department Admin keeps them. */
    private User $ao;

    /** The Department Admin, who keeps the department's vacancy records (2026-12-08). */
    private User $da;

    private User $ah;

    private Department $department;

    private DepartmentPost $principal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(LookupMasterSeeder::class);
        Storage::fake((string) config('dpc.documents.disk', 'local'));

        $this->admin = User::factory()->create();
        $this->admin->assignRole(Role::Admin->value);

        $this->department = Department::query()->create(['code' => 'SE', 'name' => 'School Education', 'status' => 'active']);
        $this->ao = User::factory()->assignedTo($this->department->id, Role::AuthorizedOfficer)->create();
        $this->da = User::factory()->assignedTo($this->department->id, Role::DepartmentAdmin)->create();
        $this->ah = User::factory()->assignedTo($this->department->id, Role::AdministrativeHead)->create();

        $this->principal = $this->makePost($this->department, 'Principal', 100);
        $this->rule($this->principal, '50.00');
        $this->feeder = $this->makePost($this->department, 'Vice Principal', 200);
        $this->preDpc = $this->approvedPreDpc($this->principal, self::YEAR);
    }

    private DepartmentPost $feeder;

    private PreDpcProposal $preDpc;

    /**
     * The approved Pre-DPC a record is kept for (2026-10-30), at a 50 % promotion share.
     */
    private function approvedPreDpc(DepartmentPost $post, int $year, string $promotion = '50.00'): PreDpcProposal
    {
        $order = $this->sanctioningPreDpc($this->feeder, $post, $year);
        $order->forceFill(['promotion_recruitment_pct' => $promotion, 'direct_recruitment_pct' => 100 - (float) $promotion])->save();

        return $order;
    }

    // ------------------------------------------------------------- fixtures

    private function makePost(Department $department, string $name, ?int $sanctioned, string $from = '2020-01-01'): DepartmentPost
    {
        $post = new DepartmentPost([
            'department_id' => $department->id,
            'name' => $name,
            'class_level' => 'II',
            'effective_from' => $from,
        ]);
        $post->status = MasterStatus::Active;
        $post->active_flag = 1;
        // The retired mapping column, written directly: these tests prove the
        // Vacancy Master never reads it.
        $post->forceFill(['sanctioned_strength' => $sanctioned, 'retirement_age' => 60]);
        $post->save();

        return $post;
    }

    private function rule(DepartmentPost $post, string $promotion): RecruitmentRule
    {
        return RecruitmentRule::query()->create([
            'post_id' => $post->id,
            'version' => 1,
            'government_order_number' => 'GO/RR/'.$post->id,
            'direct_recruitment_pct' => 100 - (float) $promotion,
            'promotion_recruitment_pct' => $promotion,
            'effective_from' => '2020-01-01',
            'status' => MasterStatus::Active->value,
        ]);
    }

    private function pdf(string $name = 'order.pdf'): UploadedFile
    {
        return UploadedFile::fake()->create($name, 50, 'application/pdf');
    }

    private function url(string $name, array $extra = [], ?DepartmentPost $post = null): string
    {
        return route("vacancy-records.{$name}", [$this->department, self::YEAR, $post ?? $this->principal, ...$extra]);
    }

    /**
     * Open the draft and, unless told not to, record the year's sanctioned strength
     * (step 1) — 100, the figure these tests reason from.
     */
    private function openDraft(?int $sanctioned = 100): VacancyPosition
    {
        $this->actingAs($this->da)->post($this->url('open'))->assertSessionHasNoErrors();

        if ($sanctioned !== null) {
            $this->saveSanctioned(['sanctioned_total' => (string) $sanctioned])->assertSessionHasNoErrors();
        }

        return VacancyPosition::query()->latest('id')->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function saveSanctioned(array $overrides = []): TestResponse
    {
        return $this->actingAs($this->da)->post($this->url('sanctioned-strength'), array_replace([
            'sanctioned_total' => '100',
            'order_number' => 'SE/SANC/2026/01',
            'order_date' => '2026-01-02',
            'document' => $this->pdf('sanction.pdf'),
        ], $overrides));
    }

    /**
     * Step 2: our own officers on the post — 75 unless told otherwise.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function saveWorking(array $overrides = []): TestResponse
    {
        return $this->actingAs($this->da)->post($this->url('working-strength'), $this->withSplit(array_replace([
            'working_total' => '75',
            'order_number' => 'SE/EST/2026/01',
            'order_date' => '2026-01-05',
            'document' => $this->pdf('working-strength.pdf'),
        ], $overrides)));
    }

    /**
     * The Working Officers split as the form now asks for it (2026-12-16): all by
     * promotion unless a test says otherwise. Its rules are tested on their own.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withSplit(array $data): array
    {
        if (isset($data['working_total']) && ! array_key_exists('working_direct', $data) && ! array_key_exists('working_promotion', $data)) {
            $data['working_direct'] = '0';
            $data['working_promotion'] = $data['working_total'];
        }

        return $data;
    }

    /**
     * Step 3: one row. A retirement on 1 June unless told otherwise.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function addEntry(array $overrides = []): TestResponse
    {
        $data = array_replace([
            'kind' => 'anticipated',
            'reason' => 'retirement',
            'officer_name' => 'R. Sharma',
            'effective_date' => '2026-06-01',
        ], $overrides);
        // A retirement's date is calculated from the date of birth (2026-11-12): a
        // fixture that names only the date is born in that month, at the age of 60.
        if (($data['reason'] ?? null) === 'retirement' && ! array_key_exists('date_of_birth', $data) && ! empty($data['effective_date'])) {
            $on = Carbon::parse((string) $data['effective_date']);
            $data['date_of_birth'] = sprintf('%04d-%02d-15', $on->year - 60, $on->month);
        }
        // Every officer has an Employee ID (2026-11-02); one per name unless given.
        $data['employee_number'] ??= '100'.sprintf('%u', crc32((string) ($data['officer_name'] ?? '')));
        // B1 asks whether the post is only for deputation (2026-11-02); a usual post unless said.
        if (($data['kind'] ?? null) === 'deputation_in') {
            $data['deputation_only_post'] ??= '0';
        }

        return $this->actingAs($this->da)->post($this->url('entries.store'), $data);
    }

    /**
     * The page the redirect lands on, rendered with what the refused request flashed.
     *
     * The test client keeps no session cookie between requests, so the flashed bag is
     * handed on here — in the stored form, because with `session.serialization=json`
     * the store rebuilds the bag from that form and turns a live object into an empty
     * bag. A browser's session goes through exactly that round trip.
     */
    private function revisit(string $url): TestResponse
    {
        $errors = session('errors');
        $stored = $errors === null ? [] : array_map(
            fn ($bag): array => ['messages' => $bag->getMessages(), 'format' => $bag->getFormat()],
            $errors->getBags(),
        );

        return $this->actingAs($this->da)->withSession([
            'errors' => $stored,
            '_old_input' => session('_old_input', []),
        ])->get($url);
    }

    private function breakdown(): array
    {
        $position = app(VacancyMasterService::class)->current($this->department->id, 'Principal', self::YEAR);

        return app(VacancyMasterService::class)->breakdown($position->fresh());
    }

    // ------------------------------------------------------------ navigation

    /**
     * Since 2026-11-02 Vacancy Management is in neither the top menu nor the
     * Administrator's area: a record is reached from its approved Pre-DPC.
     */
    public function test_department_management_leads_to_the_departments_vacancy_master(): void
    {
        $other = Department::query()->create(['code' => 'HE', 'name' => 'Higher Education', 'status' => 'active']);
        $this->makePost($other, 'Professor', 40);

        $this->assertFalse(Route::has('admin.vacancy-management.index'));
        $this->assertFalse(Route::has('admin.departments.vacancy-master.index'));
        $this->actingAs($this->admin)->get(route('admin.departments.index'))
            ->assertOk()
            ->assertDontSee('/vacancy-master', false);
        $this->actingAs($this->admin)->get(route('vacancy-records.index', [$this->department, 'year' => self::YEAR]))->assertForbidden();

        $this->actingAs($this->ao)->get(route('pre-dpc.index'))
            ->assertOk()
            ->assertDontSee('href="'.route('vacancy-management.index').'"', false);
        // The Administrative Head has no Pre-DPC access at all (2026-12-16).
        $this->actingAs($this->ah)->get(route('pre-dpc.index'))->assertForbidden();

        // The department's own officer reaches them.
        $this->actingAs($this->da)->get(route('vacancy-records.index', [$this->department, 'year' => self::YEAR]))
            ->assertOk()
            ->assertSee('Principal')
            ->assertDontSee('Professor');
    }

    /**
     * Since 2026-12-08 the department's Department Admin keeps the records (the
     * Authorized Officer from 2026-10-19); the Authorized Officer and the
     * Administrative Head read them; another department's officer does neither.
     */
    public function test_only_the_departments_department_admin_may_open_or_write(): void
    {
        $other = Department::query()->create(['code' => 'HE', 'name' => 'Higher Education', 'status' => 'active']);
        $outsider = User::factory()->assignedTo($other->id, Role::AuthorizedOfficer)->create();

        $this->actingAs($outsider)->get(route('vacancy-records.index', $this->department))->assertForbidden();
        $this->actingAs($outsider)->get($this->url('show'))->assertForbidden();
        $this->actingAs($outsider)->post($this->url('open'))->assertForbidden();
        $this->actingAs($this->ah)->post($this->url('open'))->assertForbidden();
        $this->actingAs($this->ao)->post($this->url('open'))->assertForbidden();
        $this->actingAs($this->admin)->post($this->url('open'))->assertForbidden();
        $this->actingAs($outsider)->post(route('vacancy-management.pre-dpc', $this->preDpc))->assertForbidden();

        $this->assertSame(0, VacancyPosition::query()->count());

        $this->openDraft();

        foreach ([$this->ah, $this->ao, $outsider] as $user) {
            $this->actingAs($user)->post($this->url('working-strength'), ['working_total' => '75'])->assertForbidden();
            $this->actingAs($user)->post($this->url('entries.store'), ['kind' => 'anticipated', 'reason' => 'retirement', 'officer_name' => 'X', 'employee_number' => '1001', 'effective_date' => '2026-05-01'])->assertForbidden();
            $this->actingAs($user)->post($this->url('finalize'))->assertForbidden();
        }

        $this->actingAs($this->admin)->post($this->url('finalize'))->assertForbidden();
        $this->assertNull(VacancyPosition::query()->sole()->working_strength_id);

        // Reading: the Authorized Officer — without forms. Not the Administrator, and
        // not the Administrative Head, who has no Pre-DPC access (2026-12-16).
        $this->actingAs($this->ao)->get($this->url('show', ['section' => 'sanctioned']))
            ->assertOk()
            ->assertSee('id="vacancy-read-only"', false)
            ->assertDontSee('name="sanctioned_total"', false);
        $this->actingAs($this->ah)->get($this->url('show', ['section' => 'sanctioned']))->assertForbidden();
        $this->actingAs($this->ah)->get(route('vacancy-records.index', [$this->department, 'year' => self::YEAR]))->assertForbidden();
        $this->actingAs($this->admin)->get($this->url('show'))->assertForbidden();
        $this->actingAs($this->da)->get($this->url('show', ['section' => 'sanctioned']))
            ->assertOk()
            ->assertSee('name="sanctioned_total"', false);
    }

    public function test_a_post_of_another_department_is_not_reachable_through_this_department(): void
    {
        $other = Department::query()->create(['code' => 'HE', 'name' => 'Higher Education', 'status' => 'active']);
        $professor = $this->makePost($other, 'Professor', 40);

        $this->actingAs($this->da)->get($this->url('show', post: $professor))->assertNotFound();
        $this->actingAs($this->da)->post($this->url('open', post: $professor))->assertNotFound();
    }

    public function test_vacancy_years_are_isolated(): void
    {
        $this->openDraft();
        $this->saveWorking()->assertSessionHasNoErrors();

        $rows = app(VacancyMasterService::class)->postsFor($this->department, 2025);
        $this->assertNull(collect($rows)->firstWhere('name', 'Principal')['position']);

        $this->actingAs($this->da)->get(route('vacancy-records.index', [$this->department, 'year' => 2025]))
            ->assertOk()
            ->assertSee(__('vacancymaster.list_status.not_started'));
    }

    // ------------------------------------------------------ one per Pre-DPC

    /**
     * A record is kept for an approved Pre-DPC: its post and year are the record's,
     * and so is the promotion share. Without one there is nothing to open.
     */
    public function test_a_record_opens_only_from_an_approved_pre_dpc_of_the_post_and_year(): void
    {
        $this->actingAs($this->da)->post($this->url('open', post: $this->feeder))->assertSessionHasErrors('workflow');
        $this->assertSame(0, VacancyPosition::query()->count());

        // Reached from the Pre-DPC's own tab only (2026-12-14): no "Proceed with Vacancy
        // Management" button on the Pre-DPC, nor on the AO's or AH's list.
        $this->actingAs($this->da)->get(route('pre-dpc.show', $this->preDpc))->assertOk()
            ->assertSee('id="pre-dpc-tabs"', false)->assertSee('data-pre-dpc-tab="vacancy"', false)
            ->assertDontSee('id="pre-dpc-vacancy"', false)
            ->assertDontSee(__('vacancymaster.pm.proceed', ['post' => 'Principal']));
        $this->actingAs($this->ao)->get(route('pre-dpc.index'))->assertOk()
            ->assertSee($this->preDpc->pre_dpc_number)
            ->assertDontSee('data-pre-dpc-vacancy', false);
        $this->get(route('pre-dpc.show', $this->preDpc))->assertOk()->assertDontSee('id="pre-dpc-vacancy"', false);
        // The AH reaches no Pre-DPC, by list or by URL (2026-12-16).
        $this->actingAs($this->ah)->get(route('pre-dpc.index'))->assertForbidden();
        $this->get(route('pre-dpc.show', $this->preDpc))->assertForbidden();

        $this->actingAs($this->da)->post(route('vacancy-management.pre-dpc', $this->preDpc))
            ->assertRedirect($this->url('show', ['section' => 'sanctioned']));

        $position = VacancyPosition::query()->sole();
        $this->assertSame($this->preDpc->id, $position->pre_dpc_proposal_id);
        $this->assertSame('Principal', $position->post_name);
        $this->assertSame(self::YEAR, $position->vacancy_year);

        // Again: the same record, not a second one.
        $this->actingAs($this->da)->post(route('vacancy-management.pre-dpc', $this->preDpc))->assertRedirect();
        $this->assertSame(1, VacancyPosition::query()->count());

        $this->actingAs($this->da)->get($this->url('show'))->assertOk()->assertSee('id="vacancy-pre-dpc"', false)->assertSee($this->preDpc->pre_dpc_number);

        // The Authorized Officer reads it; the button does not open one. The AH has no
        // Pre-DPC access (2026-12-16).
        $this->actingAs($this->ah)->post(route('vacancy-management.pre-dpc', $this->preDpc))->assertForbidden();
        $this->actingAs($this->ao)->post(route('vacancy-management.pre-dpc', $this->preDpc))->assertRedirect();
        $this->assertSame(1, VacancyPosition::query()->count());
    }

    /**
     * From the Pre-DPC in progress too (2026-11-04): the AO starts Vacancy
     * Management before submitting for approval; it is finalized only after the
     * approval. A cancelled Pre-DPC has none.
     */
    public function test_a_pre_dpc_in_progress_opens_vacancy_management_finalized_after_approval(): void
    {
        $this->preDpc->forceFill(['status' => 'submitted', 'active_flag' => null])->save();

        $this->actingAs($this->da)->get(route('pre-dpc.show', $this->preDpc))->assertOk()->assertSee('data-pre-dpc-tab="vacancy"', false);
        $this->actingAs($this->da)->post(route('vacancy-management.pre-dpc', $this->preDpc))->assertRedirect();
        $position = VacancyPosition::query()->sole();
        $this->assertSame($this->preDpc->id, $position->pre_dpc_proposal_id);
        $this->assertContains('pre_dpc_not_approved', array_column(app(VacancyMasterService::class)->breakdown($position)['issues'], 'key'));

        $this->preDpc->forceFill(['status' => 'approved', 'active_flag' => 1])->save();
        $this->assertNotContains('pre_dpc_not_approved', array_column(app(VacancyMasterService::class)->breakdown($position->fresh())['issues'], 'key'));

        $this->preDpc->forceFill(['status' => 'cancelled', 'active_flag' => null])->save();
        $this->actingAs($this->da)->get(route('pre-dpc.show', $this->preDpc))->assertOk()->assertDontSee('data-pre-dpc-tab="vacancy"', false);
        $this->actingAs($this->da)->post(route('vacancy-management.pre-dpc', $this->preDpc))->assertForbidden();
    }

    // ------------------------------------------- step 1: sanctioned strength

    /**
     * The sanctioned strength is entered for each Vacancy Year with its order — it can
     * change from year to year, so it is not read from the Department Post Mapping.
     */
    public function test_the_sanctioned_strength_is_entered_for_each_year_not_taken_from_the_post_mapping(): void
    {
        // The mapping says 100; the sanctioning order for 2026 says 80.
        $this->openDraft(80);
        $this->saveWorking()->assertSessionHasNoErrors();

        $b = $this->breakdown();
        $this->assertSame(80, $b['sanctioned']);
        $this->assertSame(5, $b['clear_vacancy'], 'The clear vacancy is reckoned from the year\'s own sanctioned strength.');
        $this->assertSame('SE/SANC/2026/01', $b['sanctioned_order']['order_number']);

        // A change to the mapping does not reach the year's figure.
        $this->principal->forceFill(['sanctioned_strength' => 500])->save();
        $this->assertSame(80, $this->breakdown()['sanctioned']);

        $this->assertDatabaseHas('activity_timelines', ['event' => 'vacancy_position.sanctioned_strength_recorded']);
    }

    public function test_each_year_needs_its_own_sanctioned_strength(): void
    {
        $this->openDraft(100);
        $this->approvedPreDpc($this->principal, self::YEAR + 1);

        // 2027 starts with nothing, whatever 2026 or the mapping say.
        $next = app(VacancyMasterService::class)->openDraft($this->department, $this->principal, self::YEAR + 1, $this->da);
        $b = app(VacancyMasterService::class)->breakdown($next->fresh());

        $this->assertNull($b['sanctioned']);
        $this->assertContains('sanctioned_not_entered', array_column($b['issues'], 'key'));
    }

    public function test_a_missing_sanctioned_strength_is_not_zero_and_blocks_finalization(): void
    {
        $position = $this->openDraft(null);
        $this->saveWorking()->assertSessionHasNoErrors();

        $b = $this->breakdown();
        $this->assertNull($b['sanctioned']);
        $this->assertNull($b['clear_vacancy']);
        $this->assertNull($b['total_vacancy']);
        $this->assertContains('sanctioned_not_entered', array_column($b['issues'], 'key'));

        $this->actingAs($this->da)->post($this->url('finalize'))->assertSessionHasErrors('workflow');
        $this->assertSame(VacancyPositionStatus::Draft, $position->fresh()->status);
    }

    public function test_a_sanctioned_correction_needs_a_reason_and_keeps_the_history(): void
    {
        $position = $this->openDraft(100);

        $this->saveSanctioned(['sanctioned_total' => '110', 'order_number' => 'SE/SANC/2026/02'])->assertSessionHasErrors('correction_reason');
        $this->assertSame(100, $position->fresh()->sanctionedStrength->sanctioned_total);

        $this->saveSanctioned(['sanctioned_total' => '110', 'order_number' => 'SE/SANC/2026/02', 'correction_reason' => 'Ten posts created by the March order.'])
            ->assertSessionHasNoErrors();

        $position->refresh();
        $this->assertSame(110, $position->sanctionedStrength->sanctioned_total);
        $this->assertSame([100, 110], $position->sanctionedStrengthHistory->pluck('sanctioned_total')->all());
        $this->assertDatabaseHas('activity_timelines', ['event' => 'vacancy_position.sanctioned_strength_corrected']);
    }

    public function test_the_sanctioning_order_is_mandatory_and_downloadable(): void
    {
        $this->actingAs($this->da)->post($this->url('open'))->assertSessionHasNoErrors();

        $this->saveSanctioned(['document' => null])->assertSessionHasErrors('document');
        $this->saveSanctioned(['document' => UploadedFile::fake()->create('sanction.docx', 10)])->assertSessionHasErrors('document');
        $this->saveSanctioned()->assertSessionHasNoErrors();

        $record = VacancyPosition::query()->latest('id')->firstOrFail()->sanctionedStrength;
        Storage::disk($record->disk)->assertExists($record->path);
        $this->assertSame(64, strlen($record->sha256));

        $this->actingAs($this->da)
            ->get($this->url('sanctioned-strength.document', [$record]))
            ->assertOk();
    }

    public function test_the_sanctioned_strength_cannot_be_lowered_below_what_is_counted(): void
    {
        $position = $this->openDraft(100);
        $this->saveWorking()->assertSessionHasNoErrors();   // 75 working

        $this->saveSanctioned(['sanctioned_total' => '70', 'correction_reason' => 'Posts surrendered.'])->assertSessionHasErrors('sanctioned_total');

        $this->assertSame(100, $position->fresh()->sanctionedStrength->sanctioned_total, 'The refused correction is not kept.');
        $this->assertSame(1, $position->fresh()->sanctionedStrengthHistory()->count());
    }

    public function test_a_revision_carries_the_sanctioned_strength_forward(): void
    {
        $first = $this->openDraft(100);
        $this->saveWorking()->assertSessionHasNoErrors();
        // The pop-up says the matter is now with the AH (MoM of 12 November 2026).
        $this->actingAs($this->da)->post($this->url('finalize'))->assertSessionHasNoErrors()
            ->assertSessionHas('next_step', __('ui.next_step.after.vacancy_finalized'));

        // The AO's Edit on the section opens the revision (the AH's from 2026-11-13
        // until 2026-12-16).
        $this->actingAs($this->ao)->post($this->url('sections.unlock', ['strength']), ['revision_reason' => 'Order re-read.'])->assertSessionHasNoErrors();

        $draft = VacancyPosition::query()->where('revision', 2)->firstOrFail();
        $this->assertSame(['strength'], $draft->unlocked_sections);
        $this->assertSame(100, $draft->sanctionedStrength->sanctioned_total);
        $this->assertSame($this->preDpc->id, $draft->pre_dpc_proposal_id, 'The revision belongs to the same Pre-DPC.');
        $this->assertNotSame($first->sanctioned_strength_id, $draft->sanctioned_strength_id, 'The copy belongs to the new revision.');
    }

    // ---------------------------------------------------- the three steps

    public function test_each_step_has_its_own_screen(): void
    {
        $this->openDraft(null);

        $screen = fn (string $section) => $this->actingAs($this->da)->get($this->url('show', ['section' => $section]))->assertOk();

        // Sanctioned and working strength on one screen, with one order (2026-10-31).
        $screen('sanctioned')->assertSee(__('vacancymaster.pm.strength_heading', ['year' => self::YEAR]))
            ->assertSee('name="sanctioned_total"', false)
            ->assertSee('name="working_total"', false)
            ->assertSee('id="strength-form"', false)
            ->assertDontSee('id="vacancy-b1"', false)
            ->assertSee(__('vacancymaster.steps.strength'))
            ->assertDontSee('section=working', false);

        // The old step key lands on the same screen.
        $screen('working')->assertSee('id="strength-form"', false);

        // Closed until the strength is saved (2026-11-02): both land on step 1.
        $screen('vacancies')->assertSee('id="strength-form"', false)->assertDontSee('id="vacancy-b1"', false);
        $screen('summary')->assertSee('id="strength-form"', false)->assertDontSee(__('vacancymaster.finalize'));

        $this->saveStrength([
            'sanctioned_total' => '10', 'working_total' => '6', 'working_direct' => '0', 'working_promotion' => '6',
            'order_number' => 'SE/SANC/1', 'order_date' => '2026-01-02', 'document' => $this->pdf('sanction.pdf'),
        ])->assertSessionHasNoErrors();

        $screen('vacancies')->assertSee('id="vacancy-b1"', false)
            ->assertSee('id="vacancy-b2"', false)
            ->assertSee('id="vacancy-c"', false)
            ->assertDontSee('name="working_total"', false);

        // The vacancies step has nothing it must save, so the summary opens too.
        $screen('summary')->assertSee(__('vacancymaster.finalize'));
    }

    // ------------------------------- step 1: sanctioned and working together

    private function saveStrength(array $data): TestResponse
    {
        return $this->actingAs($this->da)->from($this->url('show', ['section' => 'sanctioned']))->post($this->url('strength'), $this->withSplit($data));
    }

    private function position(): VacancyPosition
    {
        return app(VacancyMasterService::class)->current($this->department->id, 'Principal', self::YEAR)->fresh();
    }

    public function test_both_figures_are_saved_once_with_one_order_and_a_working_change_needs_no_new_document(): void
    {
        $this->openDraft(null);

        $this->saveStrength([
            'sanctioned_total' => '10', 'working_total' => '6', 'working_direct' => '0', 'working_promotion' => '6',
            'order_number' => 'SE/SANC/1', 'order_date' => '2026-01-02', 'document' => $this->pdf('sanction.pdf'),
        ])->assertSessionHasNoErrors()->assertRedirect($this->url('show', ['section' => 'vacancies']));

        $position = $this->position();
        $this->assertSame(10, $position->sanctionedStrength->sanctioned_total);
        $this->assertSame(6, $position->workingStrength->working_total);
        $this->assertSame('SE/SANC/1', $position->workingStrength->order_number, 'Certified by the same order.');
        $this->assertNull($position->workingStrength->path, 'One PDF, kept once.');

        // Later only the working figure changes: a reason, no order, no PDF.
        $this->saveStrength(['sanctioned_total' => '10', 'working_total' => '7'])->assertSessionHasErrors('correction_reason');
        $this->saveStrength(['sanctioned_total' => '10', 'working_total' => '7', 'correction_reason' => 'One more officer joined.'])->assertSessionHasNoErrors();

        $position = $this->position();
        $this->assertSame(7, $position->workingStrength->working_total);
        $this->assertCount(1, $position->sanctionedStrengthHistory, 'The sanctioned figure did not change, so it is not written again.');

        // A changed sanctioned figure needs its order again.
        $this->saveStrength(['sanctioned_total' => '12', 'working_total' => '7', 'correction_reason' => 'New order.'])->assertSessionHasErrors('order_number');
        $this->saveStrength(['sanctioned_total' => '12', 'working_total' => '7', 'working_direct' => '0', 'working_promotion' => '7', 'order_number' => 'SE/SANC/2', 'order_date' => '2026-02-01', 'correction_reason' => 'New order.'])
            ->assertSessionHasErrors('document');

        // Nothing changed: said so, nothing written.
        $this->saveStrength(['sanctioned_total' => '10', 'working_total' => '7', 'correction_reason' => 'x'])->assertSessionHasErrors('sanctioned_total');
        $this->assertCount(2, $this->position()->workingStrengthHistory);
    }

    public function test_lowering_both_figures_together_is_judged_on_the_new_pair_and_a_refusal_writes_nothing(): void
    {
        $this->openDraft(null);
        $this->saveStrength([
            'sanctioned_total' => '10', 'working_total' => '8', 'working_direct' => '0', 'working_promotion' => '8',
            'order_number' => 'SE/SANC/1', 'order_date' => '2026-01-02', 'document' => $this->pdf(),
        ])->assertSessionHasNoErrors();

        $disk = Storage::disk((string) config('dpc.documents.disk', 'local'));
        $files = count($disk->allFiles());

        // Sanctioned below the working figure: refused, and the new PDF is not left behind.
        $this->saveStrength(['sanctioned_total' => '6', 'working_total' => '8', 'working_direct' => '0', 'working_promotion' => '8', 'order_number' => 'SE/SANC/2', 'order_date' => '2026-02-01', 'document' => $this->pdf(), 'correction_reason' => 'Posts reduced.'])
            ->assertSessionHasErrors();
        $this->assertSame(10, $this->position()->sanctionedStrength->sanctioned_total);
        $this->assertSame($files, count($disk->allFiles()));

        // Both lowered together: allowed.
        $this->saveStrength(['sanctioned_total' => '6', 'working_total' => '5', 'working_direct' => '0', 'working_promotion' => '5', 'order_number' => 'SE/SANC/2', 'order_date' => '2026-02-01', 'document' => $this->pdf(), 'correction_reason' => 'Posts reduced.'])
            ->assertSessionHasNoErrors();
        $position = $this->position();
        $this->assertSame([6, 5], [$position->sanctionedStrength->sanctioned_total, $position->workingStrength->working_total]);
    }

    /**
     * UAT, 2026-11-02: without saving a step there is no going on. Until the strength
     * is saved the later steps are closed — the tab, the Next button and the URL.
     */
    public function test_a_step_opens_only_after_the_one_before_is_saved(): void
    {
        $this->openDraft();

        $this->actingAs($this->da)->get($this->url('show', ['section' => 'vacancies']))
            ->assertOk()
            ->assertSee('name="sanctioned_total"', false)
            ->assertSee('id="vacancy-save-first"', false)
            ->assertSee('aria-disabled="true"', false)
            ->assertDontSee('name="officer_name"', false);

        $this->saveWorking()->assertSessionHasNoErrors();

        $this->actingAs($this->da)->get($this->url('show', ['section' => 'vacancies']))
            ->assertOk()
            ->assertSee('name="officer_name"', false)
            ->assertDontSee('id="vacancy-save-first"', false);
    }

    /**
     * UAT, 2026-11-02: Employee ID comes before the name, and an officer of the
     * department's employee database fills the name in. Another department's
     * officer is not found; the Administrator has no lookup.
     */
    public function test_the_employee_id_comes_first_and_finds_the_departments_officer(): void
    {
        $this->openDraft();
        $this->saveWorking()->assertSessionHasNoErrors();

        $this->actingAs($this->da)->get($this->url('show', ['section' => 'vacancies']))
            ->assertOk()
            ->assertSeeInOrder(['name="employee_number"', 'name="officer_name"'], false)
            ->assertSee('data-employee-lookup', false)
            ->assertSee('data-employee-field="name"', false);

        Employee::query()->create([
            'employee_number' => 'SE/42', 'name' => 'Shri R. Sharma', 'mobile' => '9876543210', 'date_of_birth' => '1975-04-01',
            'qualification' => 'M.Sc.', 'department_id' => $this->department->id, 'source' => Employee::SOURCE_WORKING_LIST,
        ]);
        $other = Department::query()->create(['code' => 'HE', 'name' => 'Higher Education', 'status' => 'active']);
        Employee::query()->create(['employee_number' => 'HE/1', 'name' => 'Someone Else', 'department_id' => $other->id, 'source' => Employee::SOURCE_WORKING_LIST]);

        $this->actingAs($this->da)->getJson(route('vacancy-management.employee', ['employee_number' => ' se/42 ']))
            ->assertOk()->assertExactJson([
                'found' => true, 'employee_number' => 'SE/42', 'name' => 'Shri R. Sharma', 'mobile' => '9876543210',
                'date_of_birth' => '1975-04-01', 'qualification' => 'M.Sc.', 'date_of_joining_service' => null, 'date_of_retirement' => null,
            ]);
        $this->actingAs($this->ah)->getJson(route('vacancy-management.employee', ['employee_number' => 'SE/42']))->assertJson(['found' => true]);
        $this->actingAs($this->da)->getJson(route('vacancy-management.employee', ['employee_number' => 'HE/1']))->assertExactJson(['found' => false]);
        $this->actingAs($this->admin)->getJson(route('vacancy-management.employee', ['employee_number' => 'SE/42']))->assertForbidden();
    }

    public function test_after_a_row_is_added_the_screen_returns_to_its_part(): void
    {
        $this->openDraft(null);
        $this->saveStrength([
            'sanctioned_total' => '10', 'working_total' => '6', 'working_direct' => '0', 'working_promotion' => '6',
            'order_number' => 'SE/SANC/1', 'order_date' => '2026-01-02', 'document' => $this->pdf(),
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->da)->post($this->url('entries.store'), ['kind' => 'deputation', 'officer_name' => 'C. Patel', 'employee_number' => '1003', 'deputation_from' => '2025-03-01', 'promotion_made' => '0'])
            ->assertSessionHasNoErrors()
            ->assertRedirect($this->url('show', ['section' => 'vacancies', 'part' => 'b2']));

        $html = $this->actingAs($this->da)->get($this->url('show', ['section' => 'vacancies', 'part' => 'b2']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/class="tab-pane show active" id="pane-b2"/', $html);
        $this->assertMatchesRegularExpression('/class="tab-pane" id="pane-b1"/', $html);
        $this->assertStringContainsString('aria-selected="true"', substr($html, (int) strpos($html, 'id="tab-b2"'), 400));
    }

    public function test_the_screen_opens_on_the_first_step_still_to_do_and_moves_on_after_a_save(): void
    {
        $this->openDraft(null);

        $this->actingAs($this->da)->get($this->url('show'))->assertOk()->assertSee('name="sanctioned_total"', false);

        $this->saveSanctioned()->assertRedirect($this->url('show', ['section' => 'working']));
        $this->actingAs($this->da)->get($this->url('show'))->assertOk()->assertSee('name="working_total"', false);

        $this->saveWorking()->assertRedirect($this->url('show', ['section' => 'vacancies']));
        $this->actingAs($this->da)->get($this->url('show'))->assertOk()->assertSee('id="add-b1"', false)->assertSee('id="add-c"', false);

        // A refused save stays on its own step.
        $this->saveWorking(['working_total' => '70', 'correction_reason' => ''])->assertRedirect($this->url('show', ['section' => 'working']));
    }

    public function test_a_refused_save_shows_its_message_beside_the_field_it_is_about(): void
    {
        $this->openDraft();
        $here = $this->url('show', ['section' => 'working']);

        // A business rule (the sanctioned ceiling), refused by the service.
        $this->from($here)->saveWorking(['working_total' => '101', 'working_direct' => '0', 'working_promotion' => '101'])
            ->assertRedirect($here)
            ->assertSessionHasErrors('working_total');
        $html = $this->revisit($here)->assertOk()->getContent();
        $message = e(__('vacancymaster.errors.working_over_sanctioned', ['working' => 101, 'sanctioned' => 100]));

        $this->assertSame(1, substr_count($html, $message), 'The message appears once, beside the field, not again at the top.');
        $this->assertStringContainsString(e(__('vacancymaster.errors.fix_highlighted')), $html);
        $this->assertMatchesRegularExpression('/name="working_total"[^>]*autofocus/', $html);
        $this->assertMatchesRegularExpression('/class="[^"]*is-invalid[^"]*"[^>]*name="working_total"/', $html);

        // A field rule (the form request), named the way the form labels it.
        $this->from($here)->saveWorking(['order_date' => 'not a date'])->assertRedirect($here)->assertSessionHasErrors('order_date');
        $html = $this->revisit($here)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/name="order_date"[^>]*autofocus/', $html);
        $this->assertStringContainsString(__('vacancymaster.order_date'), $html);
    }

    public function test_a_rows_message_stays_with_that_row_and_its_form(): void
    {
        $this->openDraft();
        $this->saveWorking()->assertSessionHasNoErrors();
        $this->addEntry()->assertSessionHasNoErrors();
        $entry = VacancyPositionEntry::query()->latest('id')->firstOrFail();
        $here = $this->url('show', ['section' => 'vacancies']);

        $this->actingAs($this->da)->from($here)
            ->post($this->url('entries.withdraw', [$entry]), ['_entry' => (string) $entry->id, 'withdrawal_reason' => ''])
            ->assertRedirect($here)
            ->assertSessionHasErrors('withdrawal_reason', null, 'entry_'.$entry->id);

        $html = $this->revisit($here)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/is-invalid[^"]*"[^>]*name="withdrawal_reason"|name="withdrawal_reason"[^>]*is-invalid/', $html);
        // The refused row's reason opens again, folded rows stay folded.
        $this->assertStringContainsString('class="collapse vm-withdraw show" id="withdraw-'.$entry->id.'"', $html);

        // The add forms are untouched.
        $this->assertStringNotContainsString('is-invalid', substr($html, (int) strpos($html, 'id="add-b1"'), (int) strpos($html, 'id="vacancy-b2"') - (int) strpos($html, 'id="add-b1"')));

        // A refused B2 row marks the B2 form only.
        // Without the date there is nothing yet to ask the declaration of (2026-11-05).
        $this->actingAs($this->da)->from($here)->post($this->url('entries.store'), ['kind' => 'deputation', 'officer_name' => 'K. Verma', 'employee_number' => '10011'])
            ->assertSessionHasErrors('deputation_from')->assertSessionDoesntHaveErrors('promotion_made');
        $html = $this->revisit($here)->assertOk()->getContent();
        $b2 = substr($html, (int) strpos($html, 'id="add-b2"'), (int) strpos($html, 'id="vacancy-c"') - (int) strpos($html, 'id="add-b2"'));
        $this->assertStringContainsString('is-invalid', $b2);
        // Its panel opens by itself; the others stay folded.
        $this->assertStringContainsString('class="collapse border-top show" id="add-b2-panel"', $html);
        $this->assertStringContainsString('class="collapse border-top" id="add-b1-panel"', $html);
        $this->assertStringNotContainsString('is-invalid', substr($html, (int) strpos($html, 'id="add-c"')));
    }

    // -------------------------------------------- step 2: working strength

    public function test_missing_working_strength_is_not_treated_as_zero(): void
    {
        $this->openDraft();
        $b = $this->breakdown();

        $this->assertNull($b['working']);
        $this->assertNull($b['clear_vacancy']);
        $this->assertFalse($b['complete']);
        $this->assertContains('working_not_entered', array_column($b['issues'], 'key'));
    }

    public function test_working_strength_is_one_figure_with_an_optional_order(): void
    {
        $position = $this->openDraft();
        $this->saveWorking()->assertSessionHasNoErrors();

        $working = $position->fresh()->workingStrength;
        $this->assertSame(75, $working->working_total);
        $this->assertSame('SE/EST/2026/01', $working->order_number);
        Storage::disk($working->disk)->assertExists($working->path);
        $this->actingAs($this->da)->get($this->url('working-strength.document', [$working]))->assertOk();

        $this->assertSame(25, $this->breakdown()['clear_vacancy']);

        // Without the order and PDF it is still saved.
        $this->saveWorking(['working_total' => '74', 'working_direct' => '0', 'working_promotion' => '74', 'order_number' => '', 'order_date' => '', 'document' => null, 'correction_reason' => 'One relieved.'])
            ->assertSessionHasNoErrors();
        $this->assertNull($position->fresh()->workingStrength->order_number);
        $this->assertNull($position->fresh()->workingStrength->path);
        $this->assertSame(26, $this->breakdown()['clear_vacancy']);
    }

    public function test_a_correction_needs_a_reason_and_keeps_the_history(): void
    {
        $position = $this->openDraft();
        $this->saveWorking()->assertSessionHasNoErrors();

        $this->saveWorking(['working_total' => '74'])->assertSessionHasErrors('correction_reason');
        $this->saveWorking(['working_total' => '74', 'correction_reason' => 'One officer was relieved on 31-12-2025.'])->assertSessionHasNoErrors();

        $history = $position->fresh()->workingStrengthHistory;
        $this->assertSame([75, 74], $history->pluck('working_total')->all());
        $this->assertSame('One officer was relieved on 31-12-2025.', $history->last()->correction_reason);
        $this->assertTrue(ActivityTimeline::query()->where('event', 'vacancy_position.working_strength_corrected')->exists());
    }

    /**
     * The working strength entered is every officer on the post, B1, B2 and C among
     * them (2026-11-04): never above the sanctioned strength, and step 2 can never
     * name more officers than it.
     */
    public function test_working_strength_includes_the_named_officers_and_never_exceeds_sanctioned(): void
    {
        $this->openDraft(100);
        $this->saveWorking(['working_total' => '101'])->assertSessionHasErrors('working_total');
        $this->saveWorking(['working_total' => '2'])->assertSessionHasNoErrors();

        $this->addEntry(['kind' => 'deputation_in', 'officer_name' => 'A. Khan', 'deputation_from' => '2024-04-01', 'deputation_to' => '2027-03-31'])->assertSessionHasNoErrors();
        $this->addEntry(['kind' => 'deputation', 'officer_name' => 'C. Patel', 'deputation_from' => '2025-03-01', 'promotion_made' => '0'])->assertSessionHasNoErrors();
        $this->assertSame(2, $this->breakdown()['working']['total'], 'The rows are among the working officers, not added to them.');
        $this->assertSame(0, $this->breakdown()['working']['own']);

        $this->addEntry(['officer_name' => 'F. Gupta', 'effective_date' => '2026-04-30'])
            ->assertSessionHasErrors(['kind' => __('vacancymaster.errors.named_over_working', ['named' => 3, 'working' => 2])]);
        $this->assertSame(2, VacancyPositionEntry::query()->count(), 'The refused row is not kept.');

        // Nor can the working strength be lowered below the officers named.
        $this->saveWorking(['working_total' => '1', 'correction_reason' => 'Recount.'])->assertSessionHasErrors('working_total');
        $this->assertSame(2, $this->breakdown()['working']['total']);
    }

    // -------------------------------------------- step 3: A + B1 + B2 + C

    /**
     * The worked example of 2026-10-30: sanctioned 10, our officers 6, two here on
     * deputation → working 8 entered, clear 2. The figure entered includes everyone
     * named in step 2 (2026-11-04); one deputation here ends in the year, one of
     * ours has been away more than a year with no promotion made, two retire and one
     * is promoted to a higher post → total 7; 7 × 50 % = 3.5 → 4 promotion, 3 direct.
     */
    public function test_the_total_is_clear_plus_deputation_plus_anticipated_and_the_pre_dpc_share_of_it(): void
    {
        $higher = $this->makePost($this->department, 'Joint Director', 5);
        $this->openDraft(10);
        $this->saveWorking(['working_total' => '8'])->assertSessionHasNoErrors();

        // B1: in the working strength; the post falls vacant when the deputation ends in the year.
        $this->addEntry(['kind' => 'deputation_in', 'officer_name' => 'A. Khan', 'deputation_from' => '2024-07-01', 'deputation_to' => '2026-06-30'])->assertSessionHasNoErrors();
        $this->addEntry(['kind' => 'deputation_in', 'officer_name' => 'B. Rao', 'deputation_from' => '2025-07-01', 'deputation_to' => '2028-06-30'])->assertSessionHasNoErrors();

        // B2 (rule 2.3): more than a year by 31 December and no promotion made.
        $this->addEntry(['kind' => 'deputation', 'officer_name' => 'C. Patel', 'deputation_from' => '2025-03-01', 'promotion_made' => '0'])->assertSessionHasNoErrors();
        $this->addEntry(['kind' => 'deputation', 'officer_name' => 'D. Singh', 'deputation_from' => '2026-02-01', 'promotion_made' => '0'])->assertSessionHasNoErrors();
        $this->addEntry(['kind' => 'deputation', 'officer_name' => 'E. Das', 'deputation_from' => '2024-01-01', 'promotion_made' => '1'])->assertSessionHasNoErrors();

        // C: two retirements on their own dates, one promotion to a higher post.
        $this->addEntry(['officer_name' => 'F. Gupta', 'effective_date' => '2026-04-30'])->assertSessionHasNoErrors();
        $this->addEntry(['officer_name' => 'G. Mishra', 'effective_date' => '2026-11-30'])->assertSessionHasNoErrors();
        // A promotion to a higher post: a total with its PDF since 2026-12-16.
        $this->addEntry(['reason' => 'higher_post_promotion', 'higher_post_count' => '1', 'document' => $this->pdf('promotion.pdf')])->assertSessionHasNoErrors();

        $b = $this->breakdown();
        $this->assertSame(8, $b['working']['total']);
        $this->assertSame(2, $b['clear_vacancy']);
        $this->assertSame(1, $b['deputation_in_vacancy']);
        $this->assertSame(1, $b['deputation_out_vacancy']);
        $this->assertSame(3, $b['anticipated_vacancy']);
        $this->assertSame(2, $b['retirement_vacancy']);
        $this->assertSame(7, $b['total_vacancy']);
        $this->assertSame('50.00', $b['promotion_percentage']);
        $this->assertSame(4, $b['final_quota']['promotion_vacancy']);
        $this->assertSame(3, $b['final_quota']['direct_vacancy']);
        $this->assertSame([], $b['issues']);

        // Each row says whether it counts, and why.
        $this->actingAs($this->da)->get($this->url('show', ['section' => 'vacancies']))
            ->assertOk()
            ->assertSee(__('vacancymaster.notes.deputation_in_continues', ['date' => '30-06-2028', 'year' => 2026]))
            ->assertSee(__('vacancymaster.notes.deputation_out_within_a_year', ['date' => '31-12-2026']))
            ->assertSee(__('vacancymaster.notes.deputation_out_promotion_made'));

        $this->actingAs($this->da)->get($this->url('show', ['section' => 'summary']))
            ->assertOk()
            ->assertSee('data-figure="total">7<', false)
            ->assertSee('data-figure="promotion">', false);

        $this->actingAs($this->da)->post($this->url('finalize'))->assertSessionHasNoErrors();
        $position = VacancyPosition::query()->sole();
        $this->assertSame(4, $position->promotion_vacancy);
        $this->assertSame(3, $position->direct_vacancy);
        $this->assertSame(2, $position->opening_vacancy);
    }

    public function test_a_deputation_here_must_end_after_it_began_and_not_before_the_year_if_its_end_is_given(): void
    {
        $this->openDraft();
        $this->saveWorking()->assertSessionHasNoErrors();
        $row = ['kind' => 'deputation_in', 'officer_name' => 'A. Khan', 'deputation_from' => '2024-07-01'];

        // No end date (optional since 2026-11-02): it continues, and is not counted.
        $this->addEntry([...$row, 'officer_name' => 'D. Open', 'deputation_to' => null])->assertSessionHasNoErrors();
        $this->assertSame(__('vacancymaster.notes.deputation_in_no_end'), VacancyPositionEntry::query()->where('officer_name', 'D. Open')->sole()->eligibility_note);
        $this->addEntry([...$row, 'deputation_to' => '2024-06-30'])->assertSessionHasErrors('deputation_to');
        // Already over before 1 January: not working here, so refused.
        $this->addEntry([...$row, 'deputation_to' => '2025-12-31'])->assertSessionHasErrors('deputation_to');
        $this->addEntry([...$row, 'deputation_to' => '2026-01-01'])->assertSessionHasNoErrors();
        $this->addEntry([...$row, 'officer_name' => 'B. Rao', 'deputation_to' => '2026-12-31'])->assertSessionHasNoErrors();
        $this->addEntry([...$row, 'officer_name' => 'C. Patel', 'deputation_to' => '2027-01-01'])->assertSessionHasNoErrors();

        // A post only for deputation is never counted, even ending inside the year (2026-11-02).
        $this->addEntry([...$row, 'officer_name' => 'E. Deputation Post', 'deputation_to' => '2026-06-30', 'deputation_only_post' => '1'])->assertSessionHasNoErrors();
        $this->addEntry([...$row, 'officer_name' => 'F. Unanswered', 'deputation_to' => '2026-06-30', 'deputation_only_post' => ''])->assertSessionHasErrors('deputation_only_post');
        $this->assertSame(__('vacancymaster.notes.deputation_only_post'), VacancyPositionEntry::query()->where('officer_name', 'E. Deputation Post')->sole()->eligibility_note);

        $this->assertSame(2, $this->breakdown()['deputation_in_vacancy'], 'Ending on 1 January and on 31 December both count; 1 January next year, no end date and a deputation-only post do not.');
    }

    public function test_our_officer_on_deputation_counts_after_more_than_a_year_with_no_promotion_made(): void
    {
        $this->openDraft();
        $this->saveWorking()->assertSessionHasNoErrors();
        $row = ['kind' => 'deputation', 'promotion_made' => '0'];

        $this->addEntry([...$row, 'officer_name' => 'X', 'promotion_made' => null, 'deputation_from' => '2025-01-01'])->assertSessionHasErrors('promotion_made');
        $this->addEntry([...$row, 'officer_name' => 'X', 'deputation_from' => '2027-01-01'])->assertSessionHasErrors('deputation_from');

        // Exactly one year by 31 December is not more than a year.
        $this->addEntry([...$row, 'officer_name' => 'One year', 'deputation_from' => '2025-12-31'])->assertSessionHasNoErrors();
        $this->addEntry([...$row, 'officer_name' => 'A day more', 'deputation_from' => '2025-12-30'])->assertSessionHasNoErrors();
        $this->addEntry([...$row, 'officer_name' => 'Promoted against', 'deputation_from' => '2023-01-01', 'promotion_made' => '1'])->assertSessionHasNoErrors();

        $counted = VacancyPositionEntry::query()->orderBy('id')->get()->mapWithKeys(fn ($e) => [$e->officer_name => $e->isCounted()])->all();
        $this->assertSame(['One year' => false, 'A day more' => true, 'Promoted against' => false], $counted);
        $this->assertTrue(VacancyPositionEntry::query()->where('officer_name', 'Promoted against')->sole()->promotion_made);
        $this->assertSame(1, $this->breakdown()['deputation_out_vacancy']);
    }

    /**
     * 2026-11-02: one officer is one vacancy. An Employee ID already on the record —
     * in B1, B2 or C — is refused in every section, whatever its case or spacing; a
     * withdrawn row frees it.
     */
    public function test_one_employee_id_is_counted_once_across_b1_b2_and_c(): void
    {
        $this->openDraft();
        $this->saveWorking()->assertSessionHasNoErrors();

        $this->addEntry(['kind' => 'deputation', 'officer_name' => 'C. Patel', 'employee_number' => '1009', 'deputation_from' => '2025-03-01', 'promotion_made' => '0'])->assertSessionHasNoErrors();

        $this->addEntry(['officer_name' => 'C. Patel', 'employee_number' => ' 1009 ', 'effective_date' => '2026-06-30'])
            ->assertSessionHasErrors(['employee_number' => __('vacancymaster.errors.duplicate_employee', ['number' => '1009', 'name' => 'C. Patel', 'section' => VacancyEntryKind::Deputation->label()])]);
        $this->addEntry(['kind' => 'deputation_in', 'officer_name' => 'Someone Else', 'employee_number' => '1009', 'deputation_from' => '2024-07-01', 'deputation_to' => '2026-06-30'])
            ->assertSessionHasErrors('employee_number');
        $this->addEntry(['kind' => 'deputation', 'officer_name' => 'Another Name', 'employee_number' => '100 9', 'deputation_from' => '2025-03-01', 'promotion_made' => '0'])
            ->assertSessionHasErrors('employee_number');
        $this->assertSame(1, VacancyPositionEntry::query()->count());

        $entry = VacancyPositionEntry::query()->sole();
        $this->actingAs($this->da)->post($this->url('entries.withdraw', [$entry]), ['withdrawal_reason' => 'Entered under the wrong section.'])->assertSessionHasNoErrors();
        $this->addEntry(['officer_name' => 'C. Patel', 'employee_number' => '1009', 'effective_date' => '2026-06-30'])->assertSessionHasNoErrors();
    }

    public function test_anticipated_rows_are_retirements_or_promotions_inside_the_year_one_officer_each(): void
    {
        [$from, $to] = app(VacancyEngine::class)->periodForYear(self::YEAR);
        $this->assertSame('2026-01-01', $from->toDateString());
        $this->assertSame('2026-12-31', $to->toDateString());

        $this->openDraft();
        $this->saveWorking()->assertSessionHasNoErrors();

        $this->addEntry(['officer_name' => 'A', 'effective_date' => '2026-01-01'])->assertSessionHasNoErrors();
        // A retirement's date is calculated (2026-11-12): outside the year, the date of birth is wrong.
        $this->addEntry(['officer_name' => 'C', 'effective_date' => '2027-01-01'])->assertSessionHasErrors('date_of_birth');
        // The year is the one the post falls vacant in, the day after (item 5, 2026-12-06):
        // retiring on 31-12-2026 is a vacancy of 2027. Retiring on 31-12-2025 the officer
        // is not in the working strength of 1 January 2026, so the post is already in A:
        // a C row would count it twice (safety audit of 2026-12-06).
        $this->addEntry(['officer_name' => 'B', 'effective_date' => '2026-12-31'])->assertSessionHasErrors('date_of_birth');
        $this->addEntry(['officer_name' => 'D', 'effective_date' => '2025-12-31'])->assertSessionHasErrors('date_of_birth');
        $this->addEntry(['officer_name' => 'E', 'reason' => 'death'])->assertSessionHasErrors('reason');
        $this->addEntry(['officer_name' => 'F', 'kind' => 'existing'])->assertSessionHasErrors('kind');
        $this->addEntry(['officer_name' => ''])->assertSessionHasErrors('officer_name');
        // The Employee ID decides a duplicate, never the name (2026-11-04).
        $this->addEntry(['officer_name' => ' a ', 'employee_number' => '1999', 'effective_date' => '2026-05-01'])->assertSessionHasNoErrors();
        $this->addEntry(['officer_name' => 'Z', 'employee_number' => '1999', 'effective_date' => '2026-06-01'])->assertSessionHasErrors('employee_number');

        $this->assertSame(2, VacancyPositionEntry::query()->count());
        $this->assertSame(2, $this->breakdown()['anticipated_vacancy']);
        $this->assertNull(VacancyPositionEntry::query()->first()->order_number, 'A retirement needs no order.');
    }

    /**
     * A promotion to a higher post is one total with a supporting PDF (business
     * decision, 2026-12-16): no officer, higher post, DPC, undertaking or order. It
     * counts in C as that many officers did, and only one total stands per record.
     */
    public function test_a_promotion_to_a_higher_post_is_a_total_with_its_pdf(): void
    {
        $this->openDraft();
        $this->saveWorking()->assertSessionHasNoErrors();

        $this->actingAs($this->da)->get($this->url('show', ['section' => 'vacancies']))->assertOk()
            ->assertSee('name="higher_post_count"', false)
            ->assertSee(__('vacancymaster.entries.higher_post_count'))
            ->assertDontSee('name="higher_post_id"', false)
            ->assertDontSee('name="higher_dpc_reference"', false)
            ->assertDontSee('name="higher_post_undertaking"', false);

        $row = ['reason' => 'higher_post_promotion', 'officer_name' => '', 'employee_number' => ''];
        $this->addEntry([...$row, 'document' => $this->pdf()])->assertSessionHasErrors('higher_post_count');
        $this->addEntry([...$row, 'higher_post_count' => '0', 'document' => $this->pdf()])->assertSessionHasErrors('higher_post_count');
        $this->addEntry([...$row, 'higher_post_count' => '3'])->assertSessionHasErrors('document');
        $this->addEntry([...$row, 'higher_post_count' => '3', 'document' => $this->pdf()])->assertSessionHasNoErrors();

        $entry = VacancyPositionEntry::query()->sole();
        $this->assertSame(3, $entry->vacancy_count);
        $this->assertNull($entry->officer_name);
        $this->assertNull($entry->employee_number);
        $this->assertNotNull($entry->sha256, 'The supporting PDF is kept.');
        $this->assertTrue($entry->isCounted());
        $this->assertSame(3, $this->breakdown()['anticipated_vacancy']);

        // One total per record: a second is refused, not added on top.
        $this->addEntry([...$row, 'higher_post_count' => '2', 'document' => $this->pdf()])->assertSessionHasErrors('higher_post_count');
        $this->assertSame(3, $this->breakdown()['anticipated_vacancy']);

        // No promotion date is shown for a total: its stored date is only the year's first day.
        $this->actingAs($this->da)->get($this->url('show', ['section' => 'vacancies']))->assertOk()
            ->assertSee('data-higher-total="3"', false)
            ->assertSee(__('vacancymaster.entries.no_date_total'));
        $this->assertTrue($entry->isHigherPostTotal());
    }

    /**
     * An entry made officer-wise before 2026-12-16 keeps its details and still counts,
     * alongside the new total.
     */
    public function test_an_older_officer_wise_higher_post_entry_still_counts(): void
    {
        $higher = $this->makePost($this->department, 'Joint Director', 10);
        $position = $this->openDraft();
        $this->saveWorking()->assertSessionHasNoErrors();

        VacancyPositionEntry::query()->create([
            'vacancy_position_id' => $position->id, 'kind' => 'anticipated', 'reason' => 'higher_post_promotion',
            'officer_name' => 'H. Joshi', 'employee_number' => '4242', 'vacancy_count' => 1, 'effective_date' => '2026-08-01',
            'higher_post_id' => $higher->id, 'higher_dpc_reference' => 'DPC-2026-SE-0007',
            'promotion_order_number' => 'SE/PROM/2026/9', 'promotion_order_date' => '2026-01-20',
            'eligibility' => 'eligible', 'status' => VacancyPositionEntry::STATUS_ACTIVE,
        ]);
        $this->assertSame(1, $this->breakdown()['anticipated_vacancy']);

        // The total is the new way; the older officer-wise row is not one, so it is allowed.
        $this->addEntry(['reason' => 'higher_post_promotion', 'higher_post_count' => '2', 'document' => $this->pdf()])->assertSessionHasNoErrors();
        $this->assertSame(3, $this->breakdown()['anticipated_vacancy']);

        $this->actingAs($this->da)->get($this->url('show', ['section' => 'vacancies']))->assertOk()
            ->assertSee('H. Joshi')
            ->assertSee(__('vacancymaster.entries.higher_summary', ['post' => 'Joint Director', 'reference' => 'DPC-2026-SE-0007']));
    }

    /**
     * The total vacancy never exceeds the sanctioned strength: the rows counted are
     * among the working officers (2026-11-04), so clear + B + C is at most the
     * sanctioned strength, and a row past the working strength is refused.
     */
    public function test_the_total_can_never_exceed_the_sanctioned_strength(): void
    {
        $this->openDraft(10);
        $this->saveWorking(['working_total' => '6'])->assertSessionHasNoErrors();   // clear 4

        foreach (range(1, 6) as $n) {
            $this->addEntry(['officer_name' => 'Officer '.$n, 'effective_date' => '2026-0'.$n.'-15'])->assertSessionHasNoErrors();
        }

        $b = $this->breakdown();
        $this->assertSame([6, 4, 10], [$b['working']['total'], $b['clear_vacancy'], $b['total_vacancy']]);
        $this->addEntry(['officer_name' => 'Officer 7', 'effective_date' => '2026-07-15'])->assertSessionHasErrors('kind');
        $this->assertSame(6, VacancyPositionEntry::query()->count());
    }

    /**
     * The worked example of 2026-11-04: working strength 7 entered, of whom one is
     * retiring (C), one of ours is on deputation elsewhere (B2) and one is here on
     * deputation ending in the year (B1), 4 others; sanctioned 10 → clear 3, total
     * 3 + 1 + 1 + 1 = 6.
     */
    public function test_deputation_and_leaving_officers_count_in_the_working_strength(): void
    {
        $this->openDraft(10);
        $this->saveWorking(['working_total' => '7'])->assertSessionHasNoErrors();
        $this->addEntry(['officer_name' => 'C. Retiring', 'effective_date' => '2026-06-30'])->assertSessionHasNoErrors();
        $this->addEntry(['kind' => 'deputation', 'officer_name' => 'B2. Away', 'deputation_from' => '2024-01-01', 'promotion_made' => '0'])->assertSessionHasNoErrors();
        $this->addEntry(['kind' => 'deputation_in', 'officer_name' => 'B1. Here', 'deputation_from' => '2024-07-01', 'deputation_to' => '2026-06-30'])->assertSessionHasNoErrors();

        $b = $this->breakdown();
        $this->assertSame(['total' => 7, 'own' => 4, 'deputation_in' => 1, 'deputation_out' => 1, 'anticipated' => 1],
            array_intersect_key($b['working'], array_flip(['total', 'own', 'deputation_in', 'deputation_out', 'anticipated'])));
        $this->assertSame([3, 6], [$b['clear_vacancy'], $b['total_vacancy']]);

        $this->actingAs($this->da)->get($this->url('show', ['section' => 'summary']))->assertOk()
            ->assertSee(__('vacancymaster.pm.working_total_calc', ['own' => 4, 'incoming' => 1, 'outgoing' => 1, 'anticipated' => 1]));
    }

    public function test_rounding_follows_rule_one_three_and_stays_switchable(): void
    {
        $engine = app(VacancyEngine::class);

        // 5 × 50% = 2.5: half up gives promotion the post (DR .5 dropped, rule 1.3).
        $this->assertSame(3, $engine->quotaPosition(5, '50.00', 0, 0)['promotion_chairs']);
        $this->assertSame(2, $engine->quotaPosition(5, '50.00', 0, 0)['direct_chairs']);
        $this->assertSame(2, $engine->quotaPosition(7, '33.33', 0, 0)['promotion_chairs']);

        config(['dpc.vacancy.promotion_rounding' => 'floor']);
        $this->assertSame(2, $engine->quotaPosition(5, '50.00', 0, 0)['promotion_chairs']);
    }

    // ---------------------------------------------------- finalize & history

    /**
     * Working Officers by Direct Recruitment and by Promotion (2026-12-16): entered by
     * the Department Admin, deputation and retiring officers counted inside them, and
     * the two add up to the working strength — no more, no less.
     */
    public function test_the_working_officers_split_must_add_up_to_the_working_strength(): void
    {
        $this->openDraft(null);
        $order = ['sanctioned_total' => '10', 'working_total' => '10', 'order_number' => 'SE/SANC/1', 'order_date' => '2026-01-02', 'document' => $this->pdf('sanction.pdf')];

        // 7 + 2 is not 10: refused, nothing written.
        $this->saveStrength([...$order, 'working_direct' => '7', 'working_promotion' => '2'])
            ->assertSessionHasErrors(['working_direct' => __('vacancymaster.errors.working_split_mismatch', ['direct' => 7, 'promotion' => 2, 'sum' => 9, 'total' => 10])]);
        $this->assertNull(app(VacancyMasterService::class)->current($this->department->id, 'Principal', self::YEAR)?->fresh()->workingStrength);

        // Both are asked for.
        $this->saveStrength([...$order, 'working_direct' => '7'])->assertSessionHasErrors('working_promotion');
        $this->saveStrength([...$order, 'working_promotion' => '3'])->assertSessionHasErrors('working_direct');

        // 7 + 3 = 10.
        $this->saveStrength([...$order, 'working_direct' => '7', 'working_promotion' => '3'])->assertSessionHasNoErrors();
        $working = $this->position()->workingStrength;
        $this->assertSame([10, 7, 3], [$working->working_total, $working->working_direct, $working->working_promotion]);

        $b = $this->breakdown();
        $this->assertSame([10, 7, 3], [$b['working']['total'], $b['working']['direct'], $b['working']['promotion']]);
        $this->assertNotContains('working_split_not_entered', array_column($b['issues'], 'key'));
        $this->assertNotContains('working_split_mismatch', array_column($b['issues'], 'key'));

        $page = (string) $this->actingAs($this->da)->get($this->url('show', ['section' => 'sanctioned']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#id="working-direct">\s*<td>[^<]*'.preg_quote(e(__('vacancymaster.pm.working_direct')), '#').'</td>\s*<td class="text-end">7</td>#', $page);
        $this->assertMatchesRegularExpression('#id="working-promotion">\s*<td>[^<]*'.preg_quote(e(__('vacancymaster.pm.working_promotion')), '#').'</td>\s*<td class="text-end">3</td>#', $page);
        $this->assertStringContainsString('name="working_direct" value="7" required', $page);

        // Only the split changes: a correction like any other, with its reason.
        $this->saveStrength(['sanctioned_total' => '10', 'working_total' => '10', 'working_direct' => '6', 'working_promotion' => '4'])->assertSessionHasErrors('correction_reason');
        $this->saveStrength(['sanctioned_total' => '10', 'working_total' => '10', 'working_direct' => '6', 'working_promotion' => '4', 'correction_reason' => 'One officer was a promotee.'])->assertSessionHasNoErrors();
        $this->assertSame([6, 4], [$this->position()->workingStrength->working_direct, $this->position()->workingStrength->working_promotion]);
    }

    /**
     * The vacancy is still calculated as before and split by the Pre-DPC's share
     * (2026-12-16): at 0 % direct / 100 % promotion all 7 go to promotion, whichever
     * officers' posts they arose from. The Working Officers split changes nothing.
     */
    public function test_the_vacancy_is_split_by_the_pre_dpc_share_whatever_the_working_split(): void
    {
        $this->openDraft(null);
        // Sanctioned 17, working 10 (7 direct + 3 promotion): 7 clear vacancies.
        $this->saveStrength(['sanctioned_total' => '17', 'working_total' => '10', 'working_direct' => '7', 'working_promotion' => '3',
            'order_number' => 'SE/SANC/1', 'order_date' => '2026-01-02', 'document' => $this->pdf('sanction.pdf')])->assertSessionHasNoErrors();

        $this->preDpc->forceFill(['promotion_recruitment_pct' => '100.00', 'direct_recruitment_pct' => '0.00'])->save();
        $b = $this->breakdown();
        $this->assertSame(7, $b['total_vacancy']);
        $this->assertSame([7, 0], [$b['final_quota']['promotion_vacancy'], $b['final_quota']['direct_vacancy']]);

        // The other way round among the working officers: the same vacancy.
        $this->saveStrength(['sanctioned_total' => '17', 'working_total' => '10', 'working_direct' => '0', 'working_promotion' => '10', 'correction_reason' => 'Recounted.'])->assertSessionHasNoErrors();
        $b = $this->breakdown();
        $this->assertSame([7, 7, 0], [$b['total_vacancy'], $b['final_quota']['promotion_vacancy'], $b['final_quota']['direct_vacancy']]);

        // At 50 % the rule in force is unchanged: 7 x 50 % = 3.5 -> 4 promotion, 3 direct.
        $this->preDpc->forceFill(['promotion_recruitment_pct' => '50.00', 'direct_recruitment_pct' => '50.00'])->save();
        $b = $this->breakdown();
        $this->assertSame([4, 3], [$b['final_quota']['promotion_vacancy'], $b['final_quota']['direct_vacancy']]);
    }

    /**
     * A working strength recorded before the split (2026-12-16) shows it blank, never
     * as 0, and is not finalized until it is entered; a record finalized before keeps
     * its frozen figures and is not made invalid by the new rule.
     */
    public function test_an_older_record_without_the_split_shows_it_blank_and_is_finalized_only_once_it_is_entered(): void
    {
        $service = app(VacancyMasterService::class);
        $position = $this->openDraft(10);
        // As saved before 2026-12-16: the total alone.
        $service->saveWorkingStrength($position->fresh(), ['working_total' => 8], null, $this->da);

        $b = $this->breakdown();
        $this->assertNull($b['working']['direct'], 'Blank, not zero.');
        $this->assertNull($b['working']['promotion']);
        $this->assertContains('working_split_not_entered', array_column($b['issues'], 'key'));
        $this->assertSame(2, $b['total_vacancy'], 'The vacancy itself is calculated as before.');

        $this->actingAs($this->da)->post($this->url('finalize'))->assertSessionHasErrors('workflow');
        $this->assertSame(VacancyPositionStatus::Draft, $position->fresh()->status);

        // The screen shows it not entered and keeps the form open to enter it.
        $page = (string) $this->actingAs($this->da)->get($this->url('show', ['section' => 'sanctioned']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#id="working-direct">\s*<td>[^<]*</td>\s*<td class="text-end">'.preg_quote(e(__('vacancymaster.not_entered')), '#').'</td>#', $page);
        $this->assertStringContainsString('class="collapse show" id="strength-edit"', $page);
        $this->assertStringContainsString('name="working_direct" value="" required', $page);

        // A split kept on the old screen that does not add up (deputation was a third
        // figure then) is named, not passed.
        $position->fresh()->workingStrength->forceFill(['working_direct' => 3, 'working_promotion' => 4])->save();
        $this->assertContains(['key' => 'working_split_mismatch', 'params' => ['direct' => 3, 'promotion' => 4, 'sum' => 7, 'total' => 8]], $this->breakdown()['issues']);

        // Entering it for the first time, the total unchanged, needs no correction reason.
        $position->fresh()->workingStrength->forceFill(['working_direct' => null, 'working_promotion' => null])->save();
        $this->saveStrength(['sanctioned_total' => '10', 'working_total' => '8', 'working_direct' => '3', 'working_promotion' => '5'])->assertSessionHasNoErrors();
        $this->assertNull($this->position()->workingStrength->correction_reason);
        // Changing an entered split is a correction, with its reason.
        $this->saveStrength(['sanctioned_total' => '10', 'working_total' => '8', 'working_direct' => '4', 'working_promotion' => '4'])->assertSessionHasErrors('correction_reason');
        $this->assertNotContains('working_split_not_entered', array_column($this->breakdown()['issues'], 'key'));
        $this->actingAs($this->da)->post($this->url('finalize'))->assertSessionHasNoErrors();
        $this->assertSame(VacancyPositionStatus::Finalized, $position->fresh()->status);

        // Finalized before the rule: its snapshot is read as it is, not judged again.
        $frozen = $position->fresh();
        $snapshot = $frozen->breakdown;
        $snapshot['working']['direct'] = null;
        $snapshot['working']['promotion'] = null;
        $frozen->forceFill(['breakdown' => $snapshot])->save();
        $frozen->workingStrength->forceFill(['working_direct' => null, 'working_promotion' => null])->save();
        $read = $service->breakdown($frozen->fresh());
        $this->assertTrue($read['complete']);
        $this->assertSame([], $read['issues']);
        $this->assertSame(VacancyPositionStatus::Finalized, $frozen->fresh()->status);
    }

    public function test_finalization_requires_a_complete_position(): void
    {
        $position = $this->openDraft();

        $this->actingAs($this->da)->post($this->url('finalize'))->assertSessionHasErrors('workflow');
        $this->assertSame(VacancyPositionStatus::Draft, $position->fresh()->status);

        $this->saveWorking()->assertSessionHasNoErrors();
        $this->actingAs($this->da)->post($this->url('finalize'))->assertSessionHasNoErrors();

        $position->refresh();
        $this->assertSame(VacancyPositionStatus::Finalized, $position->status);
        $this->assertSame(100, $position->sanctioned_strength);
        $this->assertSame(25, $position->opening_vacancy);
        // 25 × 50 % = 12.5 → 13 (rule 1.3), 12 direct.
        $this->assertSame(13, $position->promotion_vacancy);
        $this->assertSame(12, $position->direct_vacancy);
        $this->assertSame('50.00', $position->promotion_percentage);
        $this->assertSame('round', $position->rounding_rule);

        // Frozen: no further edit reaches it.
        $this->saveWorking(['working_total' => '70', 'correction_reason' => 'late'])->assertSessionHasErrors('workflow');
        $this->addEntry()->assertSessionHasErrors('workflow');
        $this->assertSame(75, $position->fresh()->workingStrength->working_total);
    }

    public function test_a_finalized_position_keeps_its_snapshot_when_the_pre_dpc_or_master_changes(): void
    {
        $position = $this->openDraft();
        $this->saveWorking()->assertSessionHasNoErrors();
        $this->actingAs($this->da)->post($this->url('finalize'))->assertSessionHasNoErrors();

        $this->principal->forceFill(['sanctioned_strength' => 120])->save();
        $this->preDpc->forceFill(['promotion_recruitment_pct' => '70.00'])->save();

        $b = app(VacancyMasterService::class)->breakdown($position->fresh());
        $this->assertSame(100, $b['sanctioned']);
        $this->assertSame('50.00', $b['promotion_percentage']);
        $this->assertSame(13, $b['final_quota']['promotion_vacancy']);
    }

    public function test_a_correction_after_finalization_is_a_new_revision(): void
    {
        $first = $this->openDraft();
        $this->saveWorking()->assertSessionHasNoErrors();
        $this->addEntry(['officer_name' => 'A'])->assertSessionHasNoErrors();
        $this->addEntry(['officer_name' => 'B'])->assertSessionHasNoErrors();
        $this->actingAs($this->da)->post($this->url('finalize'))->assertSessionHasNoErrors();

        $this->actingAs($this->ao)->post($this->url('sections.unlock', ['anticipated']), [])->assertSessionHasErrors('revision_reason');
        $this->actingAs($this->ao)->post($this->url('sections.unlock', ['anticipated']), ['revision_reason' => 'Retirement order corrected.'])->assertSessionHasNoErrors();

        $second = app(VacancyMasterService::class)->current($this->department->id, 'Principal', self::YEAR);
        $this->assertSame(2, $second->revision);
        $this->assertTrue($second->isDraft());
        $this->assertSame(75, $second->workingStrength->working_total, 'The working strength is carried forward.');
        $this->assertSame(2, $second->entries()->count(), 'Active rows are carried forward.');

        // Until the revision is finalized the first stays the authoritative one.
        $this->assertSame($first->id, app(VacancyMasterService::class)->finalized($this->department->id, 'Principal', self::YEAR)->id);

        $entry = $second->entries()->where('officer_name', 'B')->sole();
        $this->actingAs($this->da)->post($this->url('entries.withdraw', [$entry]), ['withdrawal_reason' => 'Order cancelled.'])->assertSessionHasNoErrors();
        // A section revision is finalized by the AH's approval, not by the AO.
        $this->actingAs($this->da)->post($this->url('submit-revision'))->assertSessionHasNoErrors();
        $this->actingAs($this->ao)->post($this->url('approve-revision'))->assertSessionHasNoErrors();

        $this->assertSame(VacancyPositionStatus::Superseded, $first->fresh()->status);
        // Working 75 of 100, two of them retiring → clear 25 + 2 = 27 × 50 % = 13.5 → 14.
        // Withdrawing a retirement leaves 25 + 1 = 26 → 13.
        $this->assertSame(14, $first->fresh()->promotion_vacancy);
        $this->assertSame(2, $first->fresh()->breakdown['anticipated_vacancy'], 'The first revision keeps its own figures.');
        $this->assertSame(13, $second->fresh()->promotion_vacancy);
        $this->assertSame(1, $second->fresh()->breakdown['anticipated_vacancy']);
        $this->assertSame($second->id, app(VacancyMasterService::class)->finalized($this->department->id, 'Principal', self::YEAR)->id);
        $this->assertSame(VacancyPositionEntry::STATUS_WITHDRAWN, $entry->fresh()->status);

        $this->actingAs($this->da)->get($this->url('show'))
            ->assertOk()
            ->assertSee('Retirement order corrected.');
    }

    public function test_a_revision_does_not_carry_a_retirement_outside_the_year_unnoticed(): void
    {
        // Finalized while 31-12-2025 was still accepted in C (9ac6afc): the record
        // keeps its frozen figures, but a revision copies the row into a live draft.
        $first = $this->finalizedRecord();
        $stale = $first->entries()->sole()->replicate(['uuid']);
        $stale->forceFill(['officer_name' => 'Retired Last Year End', 'employee_number' => null, 'effective_date' => '2025-12-31', 'date_of_birth' => '1963-12-15'])->save();
        $frozen = $first->fresh()->breakdown;

        $this->actingAs($this->ao)->post($this->url('sections.unlock', ['anticipated']), ['revision_reason' => 'Retirement order corrected.'])->assertSessionHasNoErrors();
        $second = app(VacancyMasterService::class)->current($this->department->id, 'Principal', self::YEAR);
        $this->assertSame(2, $second->entries()->count(), 'Carried as it was: nothing is deleted.');

        $issues = array_column($this->breakdown()['issues'], 'key');
        $this->assertContains('retirement_outside_year', $issues);
        $this->actingAs($this->da)->post($this->url('submit-revision'));
        $this->actingAs($this->ao)->post($this->url('approve-revision'))->assertSessionHasErrors();
        $this->assertTrue($second->fresh()->isDraft());

        // Withdrawn with a reason, the revision goes through.
        $row = $second->entries()->where('officer_name', 'Retired Last Year End')->sole();
        $this->actingAs($this->da)->post($this->url('entries.withdraw', [$row]), ['withdrawal_reason' => 'Retired before 1 January: already in A.'])->assertSessionHasNoErrors();
        $this->assertNotContains('retirement_outside_year', array_column($this->breakdown()['issues'], 'key'));

        $this->assertSame($frozen, $first->fresh()->breakdown, 'The finalized record is untouched.');
    }

    // ------------------------------------------- section-wise revision (2026-11-13)

    private function finalizedRecord(): VacancyPosition
    {
        $first = $this->openDraft();
        $this->saveWorking()->assertSessionHasNoErrors();
        $this->addEntry(['officer_name' => 'A'])->assertSessionHasNoErrors();
        $this->actingAs($this->da)->post($this->url('finalize'))->assertSessionHasNoErrors();

        return $first->fresh();
    }

    public function test_the_da_does_not_open_a_revision_and_the_ao_sees_an_edit_on_each_section(): void
    {
        $this->finalizedRecord();

        $this->actingAs($this->da)->post($this->url('revise'), ['revision_reason' => 'x'])->assertForbidden();
        $this->actingAs($this->da)->post($this->url('sections.unlock', ['strength']), ['revision_reason' => 'x'])->assertForbidden();

        $this->actingAs($this->ao)->get($this->url('show', ['section' => 'sanctioned']))->assertOk()
            ->assertSee('data-section-unlock="strength"', false);
        $this->actingAs($this->ao)->get($this->url('show', ['section' => 'vacancies']))->assertOk()
            ->assertSee('data-section-unlock="deputation_in"', false)
            ->assertSee('data-section-unlock="deputation"', false)
            ->assertSee('data-section-unlock="anticipated"', false);
        $this->actingAs($this->da)->get($this->url('show', ['section' => 'vacancies']))->assertOk()
            ->assertDontSee('data-section-unlock=', false);
    }

    public function test_the_da_edits_only_the_sections_the_ao_unlocked(): void
    {
        $this->finalizedRecord();
        $this->actingAs($this->ao)->post($this->url('sections.unlock', ['anticipated']), ['revision_reason' => 'Retirement order corrected.'])->assertSessionHasNoErrors();

        // C is open; strength and B1 are not.
        $this->addEntry(['officer_name' => 'C1'])->assertSessionHasNoErrors();
        $this->saveWorking(['working_total' => '70', 'correction_reason' => 'Recount.'])->assertSessionHasErrors();
        $this->addEntry(['kind' => 'deputation_in', 'officer_name' => 'Visitor', 'reason' => null, 'deputation_from' => '2025-01-01', 'deputation_to' => '2026-09-30'])->assertSessionHasErrors();
        $this->assertSame(75, $this->position()->workingStrength->working_total);

        // The screen says so, and offers no form for a locked section.
        $this->actingAs($this->da)->get($this->url('show', ['section' => 'sanctioned']))->assertOk()
            ->assertSee('id="section-revision-banner"', false)
            ->assertSee('data-section-state="strength"', false)
            ->assertDontSee('name="working_total"', false);

        // The AH may unlock one more on the same revision.
        $this->actingAs($this->ao)->post($this->url('sections.unlock', ['strength']), ['revision_reason' => 'Recount ordered.'])->assertSessionHasNoErrors();
        $this->assertSame(['anticipated', 'strength'], $this->position()->unlocked_sections);
        $this->assertSame(2, VacancyPosition::query()->count(), 'Still one revision.');
    }

    public function test_the_ao_approves_or_returns_the_submitted_revision(): void
    {
        $first = $this->finalizedRecord();
        $this->actingAs($this->ao)->post($this->url('sections.unlock', ['anticipated']), ['revision_reason' => 'One more retirement.'])->assertSessionHasNoErrors();
        $this->addEntry(['officer_name' => 'B'])->assertSessionHasNoErrors();

        // The AO's finalize is refused on a section revision; it is submitted instead.
        $this->actingAs($this->da)->post($this->url('finalize'))->assertSessionHasErrors();
        $this->actingAs($this->ao)->post($this->url('submit-revision'))->assertForbidden();
        $this->actingAs($this->da)->post($this->url('submit-revision'))->assertSessionHasNoErrors();
        $this->assertSame(VacancyPositionStatus::PendingApproval, $this->position()->status);

        // Nothing can be edited while it is pending; only the AH decides.
        $this->addEntry(['officer_name' => 'Late'])->assertSessionHasErrors();
        $this->actingAs($this->da)->post($this->url('approve-revision'))->assertForbidden();
        // The AH no longer approves, returns or unlocks (2026-12-16).
        $this->actingAs($this->ah)->post($this->url('approve-revision'))->assertForbidden();
        $this->actingAs($this->ah)->post($this->url('return-revision'), ['return_remarks' => 'No.'])->assertForbidden();
        $this->actingAs($this->ah)->post($this->url('sections.unlock', ['strength']), ['revision_reason' => 'x'])->assertForbidden();
        $this->actingAs($this->ao)->get($this->url('show'))->assertOk()->assertSee('id="section-revision-decision"', false);

        // Returned with remarks: back to the AO, who sees them.
        $this->actingAs($this->ao)->post($this->url('return-revision'), [])->assertSessionHasErrors('return_remarks');
        $this->actingAs($this->ao)->post($this->url('return-revision'), ['return_remarks' => 'Attach the retirement order.'])->assertSessionHasNoErrors();
        $this->assertTrue($this->position()->isDraft());
        $this->actingAs($this->da)->get($this->url('show'))->assertOk()->assertSee('Attach the retirement order.');

        // Resubmitted and approved: the revision is the record in force.
        $this->actingAs($this->da)->post($this->url('submit-revision'))->assertSessionHasNoErrors();
        $this->actingAs($this->ao)->post($this->url('approve-revision'))->assertSessionHasNoErrors();

        $second = $this->position();
        $this->assertSame(VacancyPositionStatus::Finalized, $second->status);
        $this->assertSame($this->ao->id, $second->finalized_by);
        $this->assertSame(VacancyPositionStatus::Superseded, $first->fresh()->status);
        $this->assertSame(2, $second->breakdown['anticipated_vacancy']);
    }

    // ------------------------------------------------- seniority & proposals

    public function test_the_seniority_reference_date_is_first_april_of_the_previous_year(): void
    {
        $this->assertSame('2025-04-01', app(VacancyMasterService::class)->seniorityReferenceDate(2026)->toDateString());

        $this->actingAs($this->da)->get($this->url('show'))
            ->assertOk()
            ->assertSee(__('vacancymaster.seniority_reference', ['date' => '01-04-2025']));
    }

    public function test_a_dpc_proposal_is_reconciled_against_the_finalized_position_only(): void
    {
        $from = $this->makePost($this->department, 'Lecturer', 200);
        $to = $this->makePost($this->department, 'Deputy Director', null, '2026-01-01');
        $proposal = $this->raiseDpc($this->ao, $from, $to);
        $this->makeProposalSubmittable($proposal, $this->ao);

        $completeness = app(DpcProposalCompletenessService::class);
        $keys = fn (): array => array_column($completeness->checklist($proposal->fresh()), 'key');

        // No position: the proposal works as before.
        $this->assertNotContains('vacancy_master', $keys());

        $sums = app(VacancyCalculationService::class)->summary($proposal->fresh());
        $service = app(VacancyMasterService::class);
        $position = $service->openDraft($this->department, $to->fresh(), self::YEAR, $this->da);

        // A draft is never authoritative.
        $this->assertNotContains('vacancy_master', $keys());

        $service->saveSanctionedStrength($position, [
            'sanctioned_total' => $sums['sanctioned'], 'order_number' => 'S', 'order_date' => '2026-01-02',
            // The proposal's fixture recorded the department's figure first.
            'correction_reason' => 'Confirmed.',
        ], $this->pdf(), $this->da);

        $service->saveWorkingStrength($position->fresh(), ['working_total' => $sums['working'] + 1, 'working_direct' => 0, 'working_promotion' => $sums['working'] + 1], null, $this->da);
        $service->finalize($position->fresh(), $this->da);

        $section = collect($completeness->checklist($proposal->fresh()))->firstWhere('key', 'vacancy_master');
        $this->assertFalse($section['complete']);
        $this->assertStringContainsString('Working officers differ', $section['detail']);

        // Corrected by revision to agree with the chart: the proposal may now go.
        $draft = $service->revise($position->fresh(), 'Count corrected.', $this->da);
        $service->saveWorkingStrength($draft, ['working_total' => $sums['working'], 'working_direct' => 0, 'working_promotion' => $sums['working'], 'correction_reason' => 'One officer fewer.'], null, $this->da);
        $service->finalize($draft->fresh(), $this->da);

        $this->assertTrue(collect($completeness->checklist($proposal->fresh()))->firstWhere('key', 'vacancy_master')['complete']);

        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $proposal))->assertSessionHasNoErrors();
        $this->assertSame($draft->id, DpcProposal::query()->find($proposal->id)->vacancy_position_id);
    }

    public function test_the_master_can_be_made_mandatory_for_submission(): void
    {
        $from = $this->makePost($this->department, 'Lecturer', 200);
        $to = $this->makePost($this->department, 'Deputy Director', null);
        $proposal = $this->raiseDpc($this->ao, $from, $to);
        $this->makeProposalSubmittable($proposal, $this->ao);

        config(['dpc.vacancy_master.required_for_submission' => true]);

        $this->actingAs($this->ao)->post(route('dpc-proposals.submit', $proposal))->assertSessionHasErrors('workflow');
        $this->assertSame('draft', $proposal->fresh()->status->value);
    }

    // ------------------------------------------------ old drafts on UAT

    public function test_old_drafts_are_listed_by_default_and_deleted_only_with_apply(): void
    {
        $kept = $this->openDraft();
        // A draft kept before 2026-10-30: no Pre-DPC.
        $old = VacancyPosition::query()->create([
            'department_id' => $this->department->id, 'post_name' => 'Vice Principal', 'vacancy_year' => self::YEAR,
            'revision' => 1, 'status' => VacancyPositionStatus::Draft->value, 'period_from' => '2026-01-01', 'period_to' => '2026-12-31',
        ]);
        $finalized = VacancyPosition::query()->create([
            'department_id' => $this->department->id, 'post_name' => 'Vice Principal', 'vacancy_year' => 2025,
            'revision' => 1, 'status' => VacancyPositionStatus::Finalized->value, 'period_from' => '2025-01-01', 'period_to' => '2025-12-31',
        ]);

        // The old draft carries its figures and a row, which go with it.
        $service = app(VacancyMasterService::class);
        $service->saveSanctionedStrength($old, ['sanctioned_total' => 10, 'order_number' => 'SANC/1', 'order_date' => '2026-01-02'], $this->pdf(), $this->da);
        $service->saveWorkingStrength($old->fresh(), ['working_total' => 8, 'working_direct' => 0, 'working_promotion' => 8], null, $this->da);
        $service->addEntry($old->fresh(), ['kind' => 'anticipated', 'reason' => 'retirement', 'officer_name' => 'R. Sharma', 'date_of_birth' => '1966-06-15'], null, $this->da);
        $this->assertSame(1, VacancyPositionEntry::query()->where('vacancy_position_id', $old->id)->count());

        $this->artisan('dpc:purge-old-vacancy-drafts')->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->assertSame(3, VacancyPosition::query()->count());
        $this->assertSame(1, VacancyPositionEntry::query()->where('vacancy_position_id', $old->id)->count());

        $this->artisan('dpc:purge-old-vacancy-drafts', ['--apply' => true])->expectsOutputToContain('1 old draft(s) deleted')->assertSuccessful();

        $this->assertNull(VacancyPosition::query()->find($old->id));
        $this->assertSame(0, VacancyPositionEntry::query()->where('vacancy_position_id', $old->id)->count());
        $this->assertSame(0, DB::table('vacancy_position_sanctioned_strengths')->where('vacancy_position_id', $old->id)->count());
        $this->assertSame(0, DB::table('vacancy_position_working_strengths')->where('vacancy_position_id', $old->id)->count());
        $this->assertNotNull(VacancyPosition::query()->find($kept->id)?->sanctioned_strength_id, "The kept draft's figures are untouched.");
        $this->assertNotNull(VacancyPosition::query()->find($kept->id), 'A draft of a Pre-DPC is kept.');
        $this->assertNotNull(VacancyPosition::query()->find($finalized->id), 'A finalized record is history and is kept.');
    }

    /**
     * Section C keeps the actual event date (2026-11-04): the officer is in the
     * working strength on 1 January and the vacancy arises on the retirement date.
     */
    public function test_section_c_keeps_the_actual_event_date(): void
    {
        $this->openDraft(10);
        $this->saveWorking(['working_total' => '4'])->assertSessionHasNoErrors();
        $this->addEntry(['officer_name' => 'C. Retiring', 'effective_date' => '2026-09-30'])->assertSessionHasNoErrors();

        $this->assertSame('2026-09-30', VacancyPositionEntry::query()->sole()->effective_date->toDateString());
        $this->assertSame(4, $this->breakdown()['working']['total'], 'The retiring officer is among the four working.');
    }

    /**
     * The review of drafts entered before 2026-11-04: a draft with B1, B2 or C rows is
     * listed for its working figure to be checked; nothing is changed.
     */
    public function test_drafts_with_named_rows_are_listed_for_review_and_left_unchanged(): void
    {
        $this->artisan('vacancy:review-draft-working')->expectsOutputToContain('nothing to check')->assertSuccessful();

        $this->openDraft(10);
        $this->saveWorking(['working_total' => '6'])->assertSessionHasNoErrors();
        $this->addEntry(['officer_name' => 'C. Retiring'])->assertSessionHasNoErrors();
        $before = VacancyPosition::query()->sole()->workingStrength->working_total;

        $this->artisan('vacancy:review-draft-working')->expectsOutputToContain('1 draft record(s) to review')->assertSuccessful();
        $this->assertSame($before, VacancyPosition::query()->sole()->workingStrength->working_total);
    }

    /**
     * The retirement date: the last calendar day of the officer's birth month in the
     * year of birth plus the retirement age; for a birthday on the 1st, the last day
     * of the month before (MoM of 12 November 2026, rule 3).
     */
    public function test_the_retirement_date_is_the_last_day_of_the_birth_month_in_the_retirement_year(): void
    {
        $on = fn (string $dob, int $age = 60): string => VacancyMasterService::retirementDate(Carbon::parse($dob), $age)->toDateString();

        // The confirmed examples, at 60.
        $this->assertSame('2030-03-31', $on('1970-03-15'));
        $this->assertSame('2030-06-30', $on('1970-07-01'), 'Born on the 1st: the month before.');
        $this->assertSame('2029-12-31', $on('1970-01-01'), 'Born on 1 January: 31 December of the year before.');
        $this->assertSame('2030-02-28', $on('1970-03-01'), 'Born on 1 March: the end of February …');
        $this->assertSame('2032-02-29', $on('1972-03-01'), '… the 29th in a leap year.');
        $this->assertSame('2030-02-28', $on('1970-02-28'));
        $this->assertSame('2030-11-30', $on('1970-11-10'));

        // Month ends.
        $this->assertSame('2030-01-31', $on('1970-01-31'));
        $this->assertSame('2030-04-30', $on('1970-04-30'));
        $this->assertSame('2030-12-31', $on('1970-12-31'));
        $this->assertSame('2030-05-31', $on('1970-06-01'));

        // February and leap years: born on 29 February 1972 (leap) …
        $this->assertSame('2032-02-29', $on('1972-02-29'), 'retiring in a leap year …');
        $this->assertSame('2034-02-28', $on('1972-02-29', 62), '… or not.');
        $this->assertSame('2028-02-29', $on('1968-02-10'));
        $this->assertSame('2026-02-28', $on('1964-02-29', 62));
    }

    /**
     * Section C (2026-11-12): a retirement's date is calculated from the date of
     * birth and the Retirement Age of the post mapping in force on 1 January of the
     * Vacancy Year; the date posted is ignored, a date of birth is required, and a
     * retirement outside the year is refused. The date is shown in a read-only field.
     */
    public function test_a_retirement_is_calculated_from_the_date_of_birth_at_the_posts_retirement_age(): void
    {
        $this->principal->forceFill(['retirement_age' => 62])->save();
        $this->openDraft(10);
        $this->saveWorking(['working_total' => '6'])->assertSessionHasNoErrors();

        $this->actingAs($this->da)->get($this->url('show', ['section' => 'vacancies', 'part' => 'c']))->assertOk()
            ->assertSee('name="date_of_birth"', false)
            ->assertSee(__('vacancymaster.pm.retirement_date_calculated'))
            ->assertSee('id="c_retirement_date"', false)
            ->assertSee('data-retirement-age="62"', false)
            ->assertSee('js/forms/retirement-date.js', false)
            ->assertDontSee('id="c_retirement_age_missing"', false);

        // The calculated date is read-only and carries no name: nothing to post.
        $page = $this->actingAs($this->da)->get($this->url('show', ['section' => 'vacancies', 'part' => 'c']))->getContent();
        $this->assertMatchesRegularExpression('/<input type="text"[^>]*id="c_retirement_date"[^>]*readonly/s', (string) $page);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*name="[^"]*retirement[^"]*"/', (string) $page);

        $this->addEntry(['officer_name' => 'No Birth Date', 'date_of_birth' => '', 'effective_date' => '2026-06-01'])
            ->assertSessionHasErrors(['date_of_birth' => __('vacancymaster.errors.date_of_birth_required')]);

        $this->addEntry(['officer_name' => 'Retires Later', 'date_of_birth' => '1965-03-10'])
            ->assertSessionHasErrors(['date_of_birth' => __('vacancymaster.errors.retires_outside_year', ['date' => '31-03-2027', 'vacant' => '01-04-2027', 'age' => 62, 'year' => 2026])]);

        // CGPSC correction list, item 5 (2026-12-06): retiring on 31-12-2026 leaves
        // the post vacant on 01-01-2027, a vacancy of 2027 and not of 2026.
        $this->addEntry(['officer_name' => 'Retires Year End', 'date_of_birth' => '1964-12-15'])
            ->assertSessionHasErrors(['date_of_birth' => __('vacancymaster.errors.retires_outside_year', ['date' => '31-12-2026', 'vacant' => '01-01-2027', 'age' => 62, 'year' => 2026])]);

        // The date typed is not the one kept.
        $this->addEntry(['officer_name' => 'R. Sharma', 'date_of_birth' => '1964-09-01', 'effective_date' => '2026-01-15'])->assertSessionHasNoErrors();
        $entry = VacancyPositionEntry::query()->sole();
        $this->assertSame(['2026-08-31', '1964-09-01'], [$entry->effective_date->toDateString(), $entry->date_of_birth?->toDateString()]);
        $this->assertSame(1, $this->breakdown()['retirement_vacancy']);

        // Retiring on 31-12-2025 the post is vacant on 01-01-2026 — but the officer is
        // not in the working strength of 1 January 2026, so that vacancy is already in
        // A (sanctioned − working). A C row too would count it twice (safety audit of
        // 2026-12-06).
        $this->addEntry(['officer_name' => 'Retired Last Year End', 'date_of_birth' => '1963-12-15'])
            ->assertSessionHasErrors(['date_of_birth' => __('vacancymaster.errors.retired_before_year', ['date' => '31-12-2025', 'year' => 2026])]);
        $this->assertSame(0, VacancyPositionEntry::query()->where('officer_name', 'Retired Last Year End')->count());
        $this->assertSame(1, $this->breakdown()['retirement_vacancy']);

        // Born on 1 January 1964: retires on 31-12-2025, the month before — the same.
        $this->addEntry(['officer_name' => 'Born New Year', 'date_of_birth' => '1964-01-01'])
            ->assertSessionHasErrors(['date_of_birth' => __('vacancymaster.errors.retired_before_year', ['date' => '31-12-2025', 'year' => 2026])]);

        // Born on 2 January 1964: retires on 31-01-2026, the first retirement of the
        // year, while in the working strength of 1 January: C.
        $this->addEntry(['officer_name' => 'Retires In January', 'date_of_birth' => '1964-01-02'])->assertSessionHasNoErrors();
        $this->assertSame('2026-01-31', VacancyPositionEntry::query()->where('officer_name', 'Retires In January')->sole()->effective_date->toDateString());
        $this->assertSame(2, $this->breakdown()['retirement_vacancy']);
    }

    /**
     * Without a Retirement Age on the mapping a retirement is refused with the reason
     * (2026-11-12): the date is never typed, and never guessed.
     */
    public function test_without_a_retirement_age_a_retirement_is_refused_with_the_reason(): void
    {
        $this->principal->forceFill(['retirement_age' => null])->save();
        $this->openDraft(10);
        $this->saveWorking(['working_total' => '6'])->assertSessionHasNoErrors();

        $this->actingAs($this->da)->get($this->url('show', ['section' => 'vacancies', 'part' => 'c']))->assertOk()
            ->assertSee('id="c_retirement_age_missing"', false)
            ->assertSee(__('vacancymaster.pm.retirement_manual'))
            ->assertDontSee('data-retirement-age=', false);

        $this->addEntry(['officer_name' => 'R. Sharma', 'date_of_birth' => '1966-06-15', 'effective_date' => '2026-06-30'])
            ->assertSessionHasErrors(['reason' => __('vacancymaster.errors.retirement_age_missing', ['post' => 'Principal', 'year' => 2026])]);
        $this->assertSame(0, VacancyPositionEntry::query()->count());
    }

    /**
     * Effective On is 1 January of the DPC year on Vacancy Management as on the
     * Pre-DPC (2026-11-05): shown, never entered.
     */
    public function test_effective_on_is_fixed_at_1_january_of_the_dpc_year(): void
    {
        $this->openDraft(10);

        $page = $this->actingAs($this->da)->get($this->url('show', ['section' => 'sanctioned']))->assertOk();
        $page->assertSee('data-effective-on>01-01-'.self::YEAR.'<', false)
            ->assertSee('id="vm_effective_on" value="01-01-'.self::YEAR.'" readonly disabled', false)
            ->assertDontSee('name="effective_from"', false);
    }

    /**
     * B2's declaration is asked only of a deputation more than one year long by
     * 31 December (2026-11-05): within a year, or exactly a year, none is asked, and
     * one posted is not kept; over a year it is required.
     */
    public function test_the_b2_promotion_question_is_asked_only_over_a_year(): void
    {
        $this->openDraft(10);
        $this->saveWorking(['working_total' => '6'])->assertSessionHasNoErrors();

        $this->actingAs($this->da)->get($this->url('show', ['section' => 'vacancies', 'part' => 'b2']))->assertOk()
            ->assertSee('data-b2-promotion', false)
            ->assertSee('data-year-end="'.self::YEAR.'-12-31"', false);

        // Within a year, and exactly a year: no question, not counted, nothing kept.
        $this->addEntry(['kind' => 'deputation', 'officer_name' => 'Within', 'deputation_from' => '2026-02-01'])->assertSessionHasNoErrors();
        $this->addEntry(['kind' => 'deputation', 'officer_name' => 'Exactly', 'deputation_from' => '2025-12-31', 'promotion_made' => '0'])->assertSessionHasNoErrors();
        foreach (['Within', 'Exactly'] as $name) {
            $entry = VacancyPositionEntry::query()->where('officer_name', $name)->sole();
            $this->assertNull($entry->promotion_made, $name);
            $this->assertFalse($entry->isCounted(), $name);
        }

        // Over a year: the declaration is required, and "no promotion" counts.
        $this->addEntry(['kind' => 'deputation', 'officer_name' => 'Over', 'deputation_from' => '2025-12-30'])
            ->assertSessionHasErrors(['promotion_made' => __('vacancymaster.errors.promotion_made_required')]);
        $this->addEntry(['kind' => 'deputation', 'officer_name' => 'Over', 'deputation_from' => '2025-12-30', 'promotion_made' => '0'])->assertSessionHasNoErrors();
        $this->assertTrue(VacancyPositionEntry::query()->where('officer_name', 'Over')->sole()->isCounted());
        $this->assertSame(1, $this->breakdown()['deputation_out_vacancy']);
    }
}
