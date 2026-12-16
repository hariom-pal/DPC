<?php

declare(strict_types=1);

namespace Tests\Feature\EndToEnd;

use App\Domain\Authentication\Models\User;
use App\Domain\Committee\Models\CgpscChairman;
use App\Domain\Department\Models\Department;
use App\Domain\Dpc\Models\DpcCommitteeMember;
use App\Domain\Dpc\Models\DpcEvaluationRow;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Dpc\Models\VacancyPosition;
use App\Domain\Dpc\Services\DpcCompletionService;
use App\Domain\Dpc\Services\DpcProposalCompletenessService;
use App\Domain\Dpc\Services\DpcProposalService;
use App\Domain\Dpc\Services\EmployeeDetailsService;
use App\Domain\Import\Models\ImportBatch;
use App\Domain\Master\Models\ClassMaster;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\Master\Models\DepartmentPostChange;
use App\Domain\Master\Models\Designation;
use App\Domain\Master\Models\District;
use App\Domain\Master\Models\DpcType;
use App\Domain\Master\Models\IntegrityOption;
use App\Domain\Master\Models\PayScale;
use App\Domain\Master\Models\ProceedingInstruction;
use App\Domain\Master\Models\Qualification;
use App\Domain\Master\Models\RecruitmentRule;
use App\Domain\PreDpc\Models\PreDpcProposal;
use App\Domain\Proceeding\Models\DpcProceeding;
use App\Domain\Proceeding\Services\CirRemarkService;
use App\Domain\Proceeding\Services\CommitteeSittingService;
use App\Domain\Proceeding\Services\ProceedingCalculationService;
use App\Domain\Proceeding\Services\ResultDocumentService;
use App\Domain\PromotionOrder\Models\DpcPromotionOrder;
use App\Enums\Role;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ApprovesAsSecretary;
use Tests\Concerns\ReadsSentMail;
use Tests\Concerns\SignsAsDepartmentAdmin;
use Tests\TestCase;
use Throwable;

/**
 * The whole first DPC of a new department, from a fresh installation, through the
 * real routes (regression, 2026-10-27):
 *
 * master-only seed → Portal Super Admin (bootstrap command) → department, posts,
 * Class Master promotion rule, CGPSC Member → Department Admin by invitation →
 * Department Admin creates the AO and AH → their first login (e-mail OTP, password
 * change) → Pre-DPC (Recruitment Rule generated) → Vacancy record → DPC Proposal →
 * committee → both CSV uploads → Employee Details for every officer, Loyalty, Rule
 * 1.1 → submit → AH verification and approval → CGPSC allotment, schedule,
 * proceeding, calculation, result approval → promotion order.
 *
 * Each step names itself when it fails.
 */
class FreshInstallToPromotionOrderTest extends TestCase
{
    use ApprovesAsSecretary;
    use ReadsSentMail;
    use RefreshDatabase;
    use SignsAsDepartmentAdmin;

    private const FIXTURES = __DIR__.'/../../Fixtures/dpc/';

    private const PASSWORD = 'Dpc@Test2026';

    private int $pdfSerial = 0;

    private function step(string $name, callable $body): mixed
    {
        try {
            return $body();
        } catch (Throwable $e) {
            $this->fail("Step [{$name}] failed: ".$e->getMessage());
        }
    }

    /** @return list<string> */
    private function errors(): array
    {
        $bag = session('errors');

        return match (true) {
            $bag instanceof ViewErrorBag => $bag->getBag('default')->all(),
            is_array($bag) => array_map('strval', Arr::flatten($bag)),
            default => [],
        };
    }

    private function ok(TestResponse $response): TestResponse
    {
        $this->assertSame([], $this->errors(), 'Errors: '.implode(' | ', $this->errors()));
        $this->assertTrue($response->isRedirect() || $response->isOk(), 'HTTP '.$response->status());

        return $response;
    }

    /** A Fit Integrity answer (2026-11-14). */
    private function fitIntegrity(): int
    {
        return (int) IntegrityOption::query()->where('code', 'certified')->value('id'); // the Certified answer (2026-11-30)
    }

    /**
     * No case ongoing, no punishment in effect, each with its document (2026-11-14).
     *
     * @return array<string, mixed>
     */
    private function vigilanceAnswers(DpcEvaluationRow $row): array
    {
        return [
            'enquiry_ongoing' => '0', 'punishment_effective' => '0', 'vigilance_verified' => '1',
            'enquiry_document' => $this->pdf("enq{$row->sn}.pdf"), 'punishment_document' => $this->pdf("pun{$row->sn}.pdf"),
        ];
    }

    private function pdf(string $name): UploadedFile
    {
        $this->pdfSerial++;

        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n% dummy {$this->pdfSerial} {$name}\n%%EOF");
    }

    private function shownPassword(TestResponse $page): string
    {
        preg_match('#id="issued-password">([^<]+)<#', (string) $page->getContent(), $m);
        $this->assertNotEmpty($m, 'password page');

        return html_entity_decode($m[1], ENT_QUOTES);
    }

    /** Sign in with a temporary password: e-mail OTP, then the forced change. */
    private function firstLogin(string $email, string $temporary): User
    {
        auth()->logout();
        $login = $this->post(route('login.store'), ['login' => $email, 'password' => $temporary]);

        // An AO, AH or Department Admin verifies identity (simulated DigiLocker) and
        // gives the mobile declaration first (2026-10-27); a Commission member does not.
        if ($login->headers->get('Location') === route('identity.show')) {
            $this->passIdentityAndDeclaration(User::query()->where('email', $email)->sole())->assertRedirect(route('verify.show'));
        } else {
            $login->assertRedirect(route('verify.show'));
        }

        $this->post(route('verify.store'), ['email_code' => '123456', 'mobile_code' => '123456'])->assertRedirect(route('dashboard'));
        $this->ok($this->post(route('password.change.update'), ['current_password' => $temporary, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD]));
        auth()->logout();

        return User::query()->where('email', $email)->sole();
    }

    public function test_a_new_department_runs_its_first_dpc_from_a_fresh_installation(): void
    {
        // Every step through the screens a user has (2026-12-01): nothing is attached
        // behind the screens — the seniority lists are uploaded on the Pre-DPC form.
        $this->autoSeniorityLists = false;

        Storage::fake((string) config('dpc.documents.disk', 'local'));
        Storage::fake((string) config('dpc.imports.disk', 'local'));
        config(['dpc.reservation.category_wise' => false, 'dpc.vacancy_master.source_for_new_proposals' => 'vacancy_master']);

        // Fresh installation: master-only seed; the TestCase Chairman fixture removed.
        CgpscChairman::query()->delete();
        $this->seed(DatabaseSeeder::class);
        $this->assertSame(0, User::query()->count());

        $admin = $this->step('0 Portal Super Admin bootstrapped and signed in', function (): User {
            $this->artisan('dpc:bootstrap-super-admin', ['--name' => 'Portal Admin', '--email' => 'superadmin@cgpsc.gov.in', '--mobile' => '9000000001'])->assertSuccessful();
            $user = User::query()->sole();
            $user->forceFill(['email_verified_at' => now(), 'must_change_password' => false])->save();

            return $user;
        });

        $chairman = $this->step('0b Chairman account created and linked to the seeded Chairman record', function () use ($admin): User {
            $page = $this->actingAs($admin)->post(route('admin.users.store'), [
                'name' => 'Dr. Ajay Kumar Shrivastava', 'email' => 'chairman@cgpsc.gov.in', 'mobile' => '9000000002', 'role' => Role::Chairman->value,
            ]);
            $page->assertOk();
            $user = User::query()->where('email', 'chairman@cgpsc.gov.in')->sole();
            $user->forceFill(['email_verified_at' => now(), 'must_change_password' => false])->save();
            CgpscChairman::query()->serving()->sole()->forceFill(['user_id' => $user->id])->save();

            return $user;
        });

        // A department the master does not hold: the seeded ones (PHE among them)
        // already exist, and adding one is the Administrator's own step.
        $department = $this->step('1.1 Admin creates the department', function () use ($admin): Department {
            $this->ok($this->actingAs($admin)->post(route('admin.departments.store'), [
                'code' => 'PHEX', 'name' => 'Public Health Engineering Department (End-to-End)', 'status' => 'unregistered',
                'district_id' => District::query()->where('name_en', 'Raipur')->value('id'),
                'place' => 'Nava Raipur Atal Nagar', 'pin' => '492002', 'email' => 'phex.dpc@cg.gov.in',
            ]));

            return Department::query()->where('code', 'PHEX')->sole();
        });

        $this->step('1.2 designations', function () use ($admin): void {
            foreach (['Assistant Engineer', 'Executive Engineer'] as $name) {
                $this->ok($this->actingAs($admin)->post(route('admin.designations.store'), ['name' => $name, 'status' => 'active']));
            }
        });

        $this->step('1.5 Promotion CR rule II -> I 2026', function () use ($admin): void {
            // One line for every CR year; the Pre-DPC states how many (2026-12-08).
            $this->ok($this->actingAs($admin)->post(route('admin.service-classes.promotion-rules.store', ClassMaster::query()->where('code', 'I')->value('id')), [
                'from_class' => 'II', 'effective_from_year' => 2026,
                'cr_min_marks' => 5, 'cr_mandatory' => '1', 'loyalty_mandatory' => '0', 'property_mandatory' => '1',
                'qualifying_total' => 25, 'super_seat_grade' => 9, 'tribal_bonus' => 0, 'tribal_bonus_skips_extremes' => '1',
            ]));
        });

        $member = $this->step('1.8 CGPSC Member account (password shown on screen)', function () use ($admin): User {
            $page = $this->actingAs($admin)->post(route('admin.users.store'), [
                'name' => 'Shri R. K. Member', 'email' => 'member.test@cgpsc.gov.in', 'mobile' => '9000000301', 'role' => 'member',
            ]);

            return $this->firstLogin('member.test@cgpsc.gov.in', $this->shownPassword($page));
        });

        [$ao, $ah, $deptAdmin, $preDpc, $from, $to] = $this->step('2 Invitation (department + e-mail) -> Department Admin (OTP + DigiLocker); AO maps the posts -> Department Admin opens and fills the Pre-DPC, then allots AO and AH', function () use ($admin, $department): array {
            $designation = fn (string $name): int => (int) Designation::query()->where('name', $name)->value('id');
            // The department and its own e-mail (2026-10-28); both OTPs, the mobile
            // proved with the fixed code as on the local environment.
            config(['dpc.otp.fixed.mobile' => true]);
            $this->ok($this->actingAs($admin)->post(route('admin.department-invitations.store'), [
                'department_id' => $department->id, 'email' => 'phex.dpc@cg.gov.in',
            ]));
            $mail = collect($this->sentMail())->last(fn (array $m): bool => str_contains($m['body'], '/register/'));
            preg_match('#/register/([A-Za-z0-9]{64})#', $mail['body'], $m);
            $token = $m[1];

            // Mobile, both OTPs, DigiLocker, password.
            auth()->logout();
            $this->ok($this->post(route('register.invitation.start', ['token' => $token]), ['mobile' => '9000000401']));
            $this->ok($this->post(route('register.invitation.verify.store', ['token' => $token]), ['email_code' => '123456', 'mobile_code' => '123456']));
            $start = $this->post(route('register.invitation.identity.start', ['token' => $token]));
            parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);
            $callback = $this->post(route('identity.simulator.submit'), [
                'state' => (string) $query['state'], 'decision' => 'allow',
                'name' => 'Shri D. Admin', 'date_of_birth' => '1972-08-01', 'gender' => 'M', 'aadhaar_verified' => '1',
            ]);
            $this->get((string) $callback->headers->get('Location'))->assertRedirect(route('register.invitation.password', ['token' => $token]));
            $this->ok($this->post(route('register.invitation.complete', ['token' => $token]), ['password' => 'Dept@Admin2026', 'password_confirmation' => 'Dept@Admin2026', 'designation_id' => (string) (Designation::query()->mappedIn($department->id)->value('id') ?? Designation::query()->firstOrCreate(['name' => 'Deputy Secretary'], ['status' => 'active'])->id)]));
            $deptAdmin = User::query()->where('email', 'phex.dpc@cg.gov.in')->sole();
            $this->assertSame('registered', $department->fresh()->status->value);
            $this->assertSame('digilocker_simulated', $deptAdmin->identity_verification_method);

            // The Department Admin's first sign-in: the mobile OTP.
            $this->post(route('login.store'), ['login' => 'phex.dpc@cg.gov.in', 'password' => 'Dept@Admin2026'])->assertRedirect(route('verify.show'));
            $this->passSignInChallenge()->assertRedirect(route('dashboard'));
            auth()->logout();

            // The officers who will be the AO and AH, created by the Department Admin
            // with personal details only — no role and no department (2026-12-08);
            // the CGPSC Administrator can no longer give an AO/AH role. No DigiLocker
            // for an AO/AH.
            // The invitation's OTP and identity steps above used up the minute's
            // anonymous otp-verify attempts from this address; a real Department
            // Admin adds officers minutes later.
            RateLimiter::clear(md5('otp-verify'.'otp-verify|anonymous|127.0.0.1'));
            $officers = [];
            foreach ([['ah.phe@cg.gov.in', 'Shri P. K. Head', '9000000302', 'Secretary', '3021', 'ah'], ['ao.phe@cg.gov.in', 'Shri S. K. Officer', '9000000303', 'Deputy Secretary', '3031', 'ao']] as [$email, $name, $mobile, $des, $code, $key]) {
                $this->actingAs($deptAdmin->fresh())->postJson(route('department.officers.otp'), ['email' => $email, 'mobile' => $mobile])->assertOk();
                $added = $this->postJson(route('department.officers.store'), [
                    'employee_number' => $code, 'name' => $name, 'gender' => 'M', 'date_of_birth' => '1975-04-01',
                    'email' => $email, 'mobile' => $mobile,
                    'email_code' => '123456', 'mobile_code' => '123456',
                ])->assertOk();
                $officers[$key] = (string) $added->json('password');
                $this->assertNotSame('', $officers[$key]);
            }
            $ao = User::query()->where('email', 'ao.phe@cg.gov.in')->sole();
            $ah = User::query()->where('email', 'ah.phe@cg.gov.in')->sole();
            $aoReady = $this->firstLogin('ao.phe@cg.gov.in', $officers['ao']);
            $ahReady = $this->firstLogin('ah.phe@cg.gov.in', $officers['ah']);

            // The Department Admin maps the posts before the Pre-DPC. An AO allotted
            // nowhere yet has no department's screens (2026-12-08), so the mapping is
            // the Department Admin's own, with no approval step.
            $this->actingAs($aoReady)->get(route('post-mapping.index'))->assertForbidden();
            foreach ([['Assistant Engineer', 'II', 'L12', 5], ['Executive Engineer', 'I', 'L13', null]] as [$name, $class, $scale, $duration]) {
                $this->ok($this->actingAs($deptAdmin->fresh())->post(route('department.posts.store'), [
                    'department_id' => $department->id, 'designation_id' => Designation::query()->where('name', $name)->value('id'),
                    'class_level' => $class, 'pay_scale_id' => PayScale::query()->where('code', $scale)->value('id'),
                    'promotion_duration_years' => $duration, 'retirement_age' => 62, 'status' => 'active', 'effective_from' => '2026-01-01',
                ]));
            }
            $this->assertSame(0, DepartmentPostChange::query()->pending()->count());
            $from = DepartmentPost::query()->where('department_id', $department->id)->where('name', 'Assistant Engineer')->sole();
            $to = DepartmentPost::query()->where('department_id', $department->id)->where('name', 'Executive Engineer')->sole();
            // The Department Admin opens the Pre-DPC, fills all of it in, and
            // assigns its AO and AH as the last step (2026-10-28).
            $this->ok($this->actingAs($deptAdmin->fresh())->post(route('department.allotments.pre-dpc.store'), [
                'dpc_year' => 2026, 'promotion_to_post_id' => $to->id,
            ]));
            $preDpc = PreDpcProposal::query()->sole();
            $this->ok($this->put(route('pre-dpc.update', $preDpc), [
                'cr_channel_count' => '3', // officers in the CR channel (2026-11-30)
                'declaration' => '1',
                'dpc_year' => 2026, 'promotion_to_post_id' => $to->id,
                'promotion_sources' => [['promotion_from_post_id' => $from->id, 'promotion_percentage' => 100, 'min_experience_years' => 5,
                    'cr_years' => 5, 'qualifying_total' => 25, 'qualification_ids' => [Qualification::query()->where('name_en', 'B.E.')->value('id')]]],
                'direct_recruitment_pct' => 0, 'promotion_recruitment_pct' => 100,
                'government_order_number' => 'F-1/2026/PHE/RR', 'effective_from' => '2026-01-01',
            ]));
            // Without the seniority lists the AO and AH are not assigned, and the form
            // itself offers the uploads (MoM 27-11-2026, point 1).
            $this->signedAllot($preDpc, ['ao_user_id' => $ao->id, 'ah_user_id' => $ah->id])->assertSessionHasErrors();
            $this->get(route('pre-dpc.edit', $preDpc))->assertOk()
                ->assertSee('name="seniority_to"', false)->assertSee('name="promotion_sources[0][seniority_list]"', false);
            $this->ok($this->put(route('pre-dpc.update', $preDpc), [
                'cr_channel_count' => '3',
                'declaration' => '1',
                'dpc_year' => 2026, 'promotion_to_post_id' => $to->id,
                'seniority_to' => UploadedFile::fake()->create('seniority-to-post.pdf', 40, 'application/pdf'),
                'promotion_sources' => [['promotion_from_post_id' => $from->id, 'promotion_percentage' => 100, 'min_experience_years' => 5,
                    'cr_years' => 5, 'qualifying_total' => 25, 'qualification_ids' => [Qualification::query()->where('name_en', 'B.E.')->value('id')],
                    'seniority_list' => UploadedFile::fake()->create('seniority-from-post.pdf', 40, 'application/pdf')]],
                'direct_recruitment_pct' => 0, 'promotion_recruitment_pct' => 100,
                'government_order_number' => 'F-1/2026/PHE/RR', 'effective_from' => '2026-01-01',
            ]));
            $this->assertSame(2, $preDpc->seniorityLists()->count());
            // The allotment is a tab of the Pre-DPC, beside Vacancy Management (2026-12-09).
            $tab = 'href="'.route('department.allotments.pre-dpc.edit', $preDpc).'" data-pre-dpc-tab="allotment"';
            $this->actingAs($deptAdmin->fresh())->get(route('pre-dpc.edit', $preDpc))->assertOk()
                ->assertSee($tab, false)->assertSeeInOrder([__('predpc.tabs.vacancy'), __('predpc.tabs.allotment'), __('predpc.tabs.not_allotted')]);
            $allotPage = (string) $this->get(route('department.allotments.pre-dpc.edit', $preDpc))->assertOk()->assertSee('data-pre-dpc-tab="details"', false)->getContent();
            $this->assertMatchesRegularExpression('/class="nav-link\s+active\s*"\s+aria-current="page"\s+href="[^"]+"\s+data-pre-dpc-tab="allotment"/', $allotPage);
            $this->ok($this->signedAllot($preDpc, ['ao_user_id' => $ao->id, 'ah_user_id' => $ah->id]));
            $this->assertSame([$ao->id, $ah->id], [$preDpc->fresh()->currentAllotment->ao_user_id, $preDpc->fresh()->currentAllotment->ah_user_id]);
            $this->actingAs($deptAdmin->fresh())->get(route('pre-dpc.edit', $preDpc))->assertOk()->assertSeeInOrder([__('predpc.tabs.allotment'), __('predpc.tabs.allotted')]);
            // Allotted, not yet sent (2026-12-15): nothing of it reaches the AO.
            $this->actingAs($aoReady)->get(route('pre-dpc.show', $preDpc))->assertForbidden();

            return [$aoReady, $ahReady, $deptAdmin, $preDpc, $from, $to];
        });

        $this->step('3 Vacancy Management prepared with the Pre-DPC by the Department Admin: 8 sanctioned, 5 + 1 working, total 3', function () use ($ao, $deptAdmin, $department, $to, $preDpc): void {
            // The AO reads it; the Department Admin keeps it (2026-12-08).
            $this->actingAs($ao)->post(route('vacancy-records.open', [$department, 2026, $to]))->assertForbidden();
            $keeper = $deptAdmin->fresh();
            // The button on the Pre-DPC opens the record for its post and year, while it is a draft.
            $this->ok($this->actingAs($keeper)->post(route('vacancy-management.pre-dpc', $preDpc)));
            $params = [$department, 2026, $to];

            // Step 1: both figures and the one sanctioning order.
            $this->ok($this->actingAs($keeper)->post(route('vacancy-records.strength', $params), [
                // Our 5 working officers, one of them away on deputation (B2), and the
                // one here on deputation (B1): all 6 are the working strength (2026-11-04).
                'sanctioned_total' => 8, 'working_total' => 6, 'working_direct' => 0, 'working_promotion' => 6,
                'order_number' => 'PHE/SANC/2026', 'order_date' => '2026-01-01', 'document' => $this->pdf('s.pdf'),
            ]));

            // Step 2: B1 — an officer of another department here on deputation ending
            // in 2026 (among the 6 working); B2 — one of ours away since March 2026, under a
            // year by 31 December, so not counted; C — none.
            $this->ok($this->actingAs($keeper)->post(route('vacancy-records.entries.store', $params), [
                'kind' => 'deputation_in', 'officer_name' => 'Shri D. Deputationist', 'employee_number' => '506', 'deputation_from' => '2024-07-01', 'deputation_to' => '2026-06-30', 'deputation_only_post' => '0',
            ]));
            $this->ok($this->actingAs($keeper)->post(route('vacancy-records.entries.store', $params), [
                'kind' => 'deputation', 'officer_name' => 'Smt. E. Away', 'employee_number' => '505', 'deputation_from' => '2026-03-01', 'promotion_made' => '0',
            ]));

            $this->assertSame('draft', VacancyPosition::query()->sole()->status->value, 'Prepared, not finalized: it goes to the AO with the Pre-DPC (2026-11-19; the AH until 2026-12-08).');
            // After the last step, the way on is the Pre-DPC's send (2026-12-09); only the
            // Department Admin, who keeps the record, is shown it.
            $summary = route('vacancy-records.show', [...$params, 'section' => 'summary']);
            $this->actingAs($keeper)->get($summary)->assertOk()
                // Allotted in step 2, so the next step is the send (2026-12-09).
                ->assertSee('id="vacancy-next-pre-dpc" data-next="send" href="'.route('pre-dpc.send', $preDpc).'#pre-dpc-declaration"', false)
                ->assertSee(__('vacancymaster.steps.next_send'))
                ->assertSee(__('vacancymaster.combined.finalize_with_pre_dpc', ['number' => $preDpc->pre_dpc_number]))
                ->assertDontSee('id="vacancy-issues"', false); // the Pre-DPC not yet approved is not "missing": they go together
            $this->actingAs($ao)->get($summary)->assertForbidden(); // not sent yet (2026-12-15)
        });

        $preDpc = $this->step('4 Department Admin sends the Pre-DPC and its Vacancy record with one eSign, the AO accepts both with one eSign; Recruitment Rule created', function () use ($ao, $ah, $deptAdmin, $preDpc, $to): PreDpcProposal {
            $this->actingAs($ao)->get(route('pre-dpc.edit', $preDpc))->assertForbidden();
            $this->actingAs($deptAdmin->fresh())->get(route('pre-dpc.edit', $preDpc))->assertOk();
            $this->ok($this->actingAs($deptAdmin->fresh())->post(route('pre-dpc.submit', $preDpc), ['declaration' => '1']));
            $this->assertSame('pending_approval', VacancyPosition::query()->sole()->status->value);
            // Sent, it reaches the AO; only the Department Admin allots: the AO is shown no such tab.
            $this->actingAs($ao)->get(route('pre-dpc.show', $preDpc))->assertOk()->assertDontSee('data-pre-dpc-tab="allotment"', false);
            // The AH no longer approves a Pre-DPC (2026-12-08), nor reaches one (2026-12-16); the AO accepts it.
            $this->actingAs($ah)->post(route('pre-dpc.approve', $preDpc))->assertForbidden();
            $this->agreePreDpc($preDpc, $ao);
            $this->ok($this->actingAs($ao)->post(route('pre-dpc.approve', $preDpc)));
            $this->assertSame('approved', $preDpc->fresh()->status->value);
            $this->assertSame(100.0, (float) RecruitmentRule::query()->where('post_id', $to->id)->sole()->promotion_recruitment_pct);

            $position = VacancyPosition::query()->sole();
            $this->assertSame('finalized', $position->status->value);
            // A = 8 − 6 = 2, B1 = 1: total 3, all of it promotion (the Pre-DPC's 100%).
            $this->assertSame([2, 1, 3], [$position->breakdown['clear_vacancy'], $position->breakdown['deputation_in_vacancy'], $position->breakdown['total_vacancy']]);
            $this->assertSame(3, (int) $position->promotion_vacancy);

            return $preDpc->fresh();
        });

        $proposal = $this->step('5.1 DPC Proposal', function () use ($ao, $preDpc): DpcProposal {
            $this->ok($this->actingAs($ao)->post(route('dpc-proposals.store'), [
                'pre_dpc_proposal_id' => $preDpc->id, 'dpc_type_id' => DpcType::query()->where('code', 'fresh')->value('id'), 'legal_stay' => '0',
            ]));

            return DpcProposal::query()->sole();
        });

        // 5.2 Committee: the AH's, at review (MoM of 27 November 2026, point 4) — see step 8.

        $this->step('6 CSV uploads', function () use ($ao, $proposal): void {
            // The simple Working Officers list, downloaded from this DPC and filled in:
            // 5 of our officers (one of them away, B2) and the one here on deputation (B1),
            // both matched by Employee ID, which every row of the record carries (2026-11-02).
            $template = $this->actingAs($ao)->get(route('dpc-import-templates.download-for', [$proposal, 'currently_working_us']))->assertOk()->getContent();
            $lines = array_values(array_filter(explode("\n", str_replace("\xEF\xBB\xBF", '', (string) $template)), fn (string $line): bool => trim($line) !== ''));
            $this->assertSame('SN,"EMPLOYEE ID",NAME,DOB,MOBILE,EMAIL,"HERE ON DEPUTATION","OUT ON DEPUTATION","RECRUITMENT TYPE","CANDIDATE CATEGORY","SELECTION CATEGORY"', trim($lines[0]));
            $working = $lines[0]."\n";
            for ($sn = 1; $sn <= 6; $sn++) {
                $name = match ($sn) {
                    5 => 'E. Away', 6 => 'D. Deputationist (PHE)', default => 'Working Officer '.$sn
                };
                $working .= implode(',', [$sn, '50'.$sn, $name, '01-01-1975', '', $sn === 1 ? 'officer1@example.gov.in' : '', $sn === 6 ? 'Y' : 'N', $sn === 5 ? 'Y' : 'N', $sn === 2 ? 'Direct' : 'Promotion'])."\n";
            }

            foreach ([['currently_working_us', 'working.csv', [], $working], ['final_seniority_list_us', 'seniority_list_10_officers.csv', ['seniority_list_as_on' => '2025-04-01'], null]] as [$template, $name, $extra, $contents]) {
                $copy = tempnam(sys_get_temp_dir(), 'e2e').'.csv';
                $contents === null ? copy(self::FIXTURES.$name, $copy) : file_put_contents($copy, $contents);
                $this->ok($this->actingAs($ao)->post(route('dpc-proposals.imports.store', $proposal), ['template' => $template, 'file' => new UploadedFile($copy, $name, 'text/csv', null, true)] + $extra));
                $batch = ImportBatch::query()->latest('id')->firstOrFail();
                $this->assertSame(0, (int) $batch->rejected_count);
                $this->ok($this->actingAs($ao)->post(route('dpc-proposals.imports.commit', [$proposal, $batch])));
            }
        });

        $this->step('7 Employee Details x10 + Loyalty + Rule 1.1', function () use ($ao, $proposal): void {
            $route = fn (string $n, DpcEvaluationRow $r): string => route('dpc-proposals.employees.'.$n, [$proposal, $r]);
            foreach ($proposal->evaluationRows()->orderBy('sn')->get() as $row) {
                $this->ok($this->actingAs($ao)->put($route('basic', $row), ['dob_order_number' => 'SR/'.$row->sn, 'dob_order_date' => '1997-03-03', 'joining_order_number' => 'J/'.$row->sn, 'joining_order_date' => '1997-03-03', 'service_record_undertaking' => '1']));
                foreach ([2021, 2022, 2023, 2024, 2025] as $year) {
                    $this->ok($this->actingAs($ao)->post($route('cr.save', $row), ['year' => $year, 'put_up' => '1', 'has_grading' => '1', 'integrity_option_id' => $this->fitIntegrity(), 'integrity_departmental_view' => 'certified', 'authorities' => ['reporter', 'reviewer', 'accepting'], 'grade' => 'क']));
                    $this->ok($this->actingAs($ao)->post($route('documents.store', $row), ['verified' => '1', 'kind' => 'cr_report', 'year' => $year, 'undertaking' => '1', 'document' => $this->pdf("cr{$row->sn}{$year}.pdf")]));
                    $this->ok($this->actingAs($ao)->post($route('property.save', $row), ['year' => $year, 'submitted' => '1', 'submitted_on' => $year.'-01-15', 'next_increment_date' => ($year + 1).'-07-01']));
                    $this->ok($this->actingAs($ao)->post($route('documents.store', $row), ['verified' => '1', 'kind' => 'property_return', 'year' => $year, 'undertaking' => '1', 'document' => $this->pdf("ipr{$row->sn}{$year}.pdf")]));
                }
                $this->ok($this->actingAs($ao)->post($route('documents.store', $row), ['verified' => '1', 'kind' => 'cr_channel', 'undertaking' => '1', 'document' => $this->pdf("ch{$row->sn}.pdf")]));
                $this->ok($this->actingAs($ao)->put($route('vigilance', $row), ['vigilance_pending' => '0'] + $this->vigilanceAnswers($row)));
                $this->ok($this->actingAs($ao)->put($route('ph', $row), ['is_ph' => '0']));
                $this->ok($this->actingAs($ao)->put($route('declarations', $row), ['unsanctioned_deputation' => '0', 'refused_promotion' => '0']));
                $this->assertSame([], array_filter(app(EmployeeDetailsService::class)->status($row->fresh())['sections']));
            }

            $rows = [];
            foreach ($proposal->evaluationRows()->with(['crGrades', 'propertyFlags'])->orderBy('sn')->get() as $row) {
                $rows[] = ['sn' => $row->sn,
                    'cr_grades' => $row->crGrades->map(fn ($c): array => ['year' => $c->year, 'grade' => $c->grade])->values()->all(),
                    'property_flags' => $row->propertyFlags->map(fn ($p): array => ['year' => $p->year, 'flag' => $p->flag ? '1' : '0'])->values()->all(),
                    'loyalty_flags' => array_map(fn (int $y): array => ['year' => $y, 'flag' => '1'], [2021, 2022, 2023, 2024, 2025])];
            }
            $this->ok($this->actingAs($ao)->put(route('dpc-proposals.evaluation-chart.update', $proposal), ['rows' => $rows]));

            foreach (['sanctioned_strength', 'recruitment_rule', 'seniority_list', 'original_documents', 'representations'] as $item) {
                $this->ok($this->actingAs($ao)->post(route('dpc-proposals.verification.store', [$proposal, $item]), ['confirm' => '1']));
            }
            $this->ok($this->actingAs($ao)->post(route('dpc-proposals.verification.store', [$proposal, 'previous_dpc_reconciliation']), ['confirm' => '1', 'previous_dpc_basis' => 'none', 'remarks' => 'No previous DPC for this post.']));
            $this->ok($this->actingAs($ao)->post(route('dpc-proposals.verification.store', [$proposal, 'recruitment_rule_conformity']), ['confirm' => '1', 'rr_notified_on' => '2026-01-01']));
            $this->assertSame([], app(DpcProposalCompletenessService::class)->missingSections($proposal->fresh()));
        });

        $this->step('8 Submit; AH verifies and approves', function () use ($ao, $ah, $proposal): void {
            $this->ok($this->actingAs($ao)->post(route('dpc-proposals.submit', $proposal)));
            // The AH composes the committee at review (MoM of 27 November 2026, point 4).
            $designation = fn (string $name): int => (int) Designation::query()->where('name', $name)->value('id');
            $this->ok($this->actingAs($ah)->put(route('dpc-proposals.committee.update', $proposal), ['members' => [
                ['name' => 'Shri R. K. Member', 'email' => 'member.test@cgpsc.gov.in', 'mobile' => '9000000301', 'designation_id' => $designation('Member, CGPSC'), 'capacity' => 'member', 'is_sc' => '1'],
                ['name' => 'Smt. A. Test', 'email' => 'a.test@cg.gov.in', 'mobile' => '9000000311', 'designation_id' => $designation('Joint Secretary'), 'capacity' => 'member', 'is_st' => '1', 'is_female' => '1'],
                ['name' => 'Shri B. Test', 'email' => 'b.test@cg.gov.in', 'mobile' => '9000000312', 'designation_id' => $designation('Deputy Secretary'), 'capacity' => 'member', 'is_obc' => '1', 'is_bhar_sadhak_sachiv' => '1'],
                ['name' => 'Shri C. Test', 'email' => 'c.test@cg.gov.in', 'mobile' => '9000000313', 'designation_id' => $designation('Under Secretary'), 'capacity' => 'member', 'is_vibhag_sachiv' => '1'],
            ]]));
            foreach ($proposal->evaluationRows()->get() as $row) {
                $this->ok($this->actingAs($ah)->post(route('dpc-proposals.employees.documents.verify-all', [$proposal, $row])));
            }
            $this->acceptAdministratively($proposal); // the AH's Administrative Acceptance (2026-11-30)
            $this->ok($this->actingAs($ah)->post(route('dpc-proposals.approve', $proposal)));
            $this->approveAsSecretary($proposal);
            $this->assertSame('approved', $proposal->fresh()->status->value);
            // With CGPSC now: the AO/AH part is done (blue).
            $this->assertSame(DpcCompletionService::WITH_CGPSC, app(DpcCompletionService::class)->phase($proposal->fresh()));
        });

        // MoM of 12 November 2026: the AO may take the DPC back from CGPSC until the result.
        $this->step('8b The AO takes the approved DPC back to correct it; the AH approves it again', function () use ($ao, $ah, $proposal): void {
            $revision = (int) $proposal->fresh()->revision_number;
            $this->actingAs($ah)->post(route('dpc-proposals.recall', $proposal), ['recall_remarks' => 'x'])
                ->assertSessionHasErrors(['recall' => __('dpc.completion.errors.not_ao')]);
            $this->actingAs($ao)->get(route('dpc-proposals.show', $proposal))->assertOk()->assertSee('id="dpc-recall"', false);
            $this->actingAs($ao)->post(route('dpc-proposals.recall', $proposal), [])->assertSessionHasErrors('recall_remarks');

            $this->ok($this->actingAs($ao)->post(route('dpc-proposals.recall', $proposal), ['recall_remarks' => 'Correct one officer\'s CR.']));
            $this->assertSame('returned', $proposal->fresh()->status->value);
            $this->assertStringContainsString('Correct one officer\'s CR.', (string) $proposal->fresh()->return_remarks);
            $this->assertGreaterThan($revision, (int) $proposal->fresh()->revision_number);

            // Rule 1.1 is confirmed again for the new revision, as after any return.
            foreach (['sanctioned_strength', 'recruitment_rule', 'seniority_list', 'original_documents', 'representations'] as $item) {
                $this->ok($this->actingAs($ao)->post(route('dpc-proposals.verification.store', [$proposal, $item]), ['confirm' => '1']));
            }
            $this->ok($this->actingAs($ao)->post(route('dpc-proposals.verification.store', [$proposal, 'previous_dpc_reconciliation']), ['confirm' => '1', 'previous_dpc_basis' => 'none', 'remarks' => 'No previous DPC for this post.']));
            $this->ok($this->actingAs($ao)->post(route('dpc-proposals.verification.store', [$proposal, 'recruitment_rule_conformity']), ['confirm' => '1', 'rr_notified_on' => '2026-01-01']));
            $this->ok($this->actingAs($ao)->post(route('dpc-proposals.submit', $proposal)));
            $this->acceptAdministratively($proposal); // the AH's Administrative Acceptance (2026-11-30)
            $this->ok($this->actingAs($ah)->post(route('dpc-proposals.approve', $proposal)));
            $this->approveAsSecretary($proposal);
            $this->assertSame('approved', $proposal->fresh()->status->value);
        });

        $this->step('9 CGPSC: allot, accept, schedule, open, calculate, approve', function () use ($ao, $admin, $chairman, $member, $proposal): void {
            $seat = DpcCommitteeMember::query()->where('dpc_proposal_id', $proposal->id)->where('user_id', $member->id)->sole();
            $this->ok($this->actingAs($chairman)->post(route('cgpsc.allotments.store', $proposal), ['allotted_to' => $member->id, 'dpc_chairman_member_id' => $seat->id]));
            $this->ok($this->actingAs($member)->post(route('cgpsc.schedules.accept', $proposal)));
            $this->ok($this->actingAs($member)->post(route('cgpsc.schedules.store', $proposal), ['dpc_at' => now()->addDays(2)->format('Y-m-d\TH:i')]));
            // The DPC Chairman accepts the DPC; on the sitting's day and hour every
            // member joins and agrees with the DPC (2026-11-18; one Agree, 2026-11-25).
            $member->forceFill(['must_change_password' => false, 'email_verified_at' => now()])->save();
            $this->ok($this->actingAs($member)->post(route('sitting.decision', $proposal), ['decision' => 'agreed']));
            $this->travelTo(app(CommitteeSittingService::class)->schedule($proposal)->scheduledFor());
            foreach (DpcCommitteeMember::query()->where('dpc_proposal_id', $proposal->id)->serving()->where('capacity', 'member')->whereNotNull('user_id')->with('user')->get() as $seat) {
                $seat->user->forceFill(['must_change_password' => false, 'email_verified_at' => now()])->save();
                // One Agree on the whole DPC (2026-11-25).
                $this->ok($this->actingAs($seat->user)->post(route('sitting.agree', $proposal)));
            }
            // Generate Proceeding on the sitting, in Calculate's place: it opens the
            // sitting's proceeding and calculates in it (MoM 27-11-2026, point 12).
            $this->actingAs($member)->get(route('sitting.show', $proposal))->assertOk()->assertSee(__('proceeding.generate.button'));
            $this->actingAs($member)->post(route('dpc-proposals.calculate', $proposal))->assertRedirect(route('sitting.proceeding', $proposal));
            $proceeding = DpcProceeding::query()->sole();
            $run = app(ProceedingCalculationService::class)->latestRun($proceeding);
            $this->assertNotNull($run);

            // No instructions configured: Karyawahi Vivran says so; the CGPSC Admin adds them.
            $this->actingAs($member)->get(route('sitting.proceeding', $proposal))->assertOk()->assertSee('id="instructions-not-configured"', false);
            $this->ok($this->actingAs($admin)->post(route('admin.proceeding-instructions.store'), ['sort_order' => 1, 'text_en' => 'Instruction one', 'text_hi' => 'निर्देश एक', 'status' => 'active']));

            // Each CIR candidate's remark (point 10), then Karyawahi Vivran.
            foreach (app(CirRemarkService::class)->cirResults($run) as $cir) {
                $this->ok($this->actingAs($member)->post(route('dpc-proposals.calculations.cir-remark', [$proposal, $run->uuid, $cir->sn]), ['cir_remarks' => 'Held.']));
            }
            $this->actingAs($member)->get(route('sitting.proceeding', $proposal))->assertOk()->assertSee('Instruction one');
            $this->ok($this->actingAs($member)->post(route('sitting.karyavahi', $proposal), ['instructions' => [ProceedingInstruction::query()->sole()->id]]));
            // Not yet approvable: the Karyawahi comes first (point 13).
            $this->actingAs($member)->post(route('cgpsc.proceedings.approve', $proceeding), ['promotion_as_on_year' => 2026])->assertSessionHasErrors('result');

            // The Secretary, CGPSC sees it on their screen and generates it.
            $this->actingAs($this->secretary())->get(route('secretary.index'))->assertOk()->assertSee('id="secretary-generate-'.$proceeding->uuid.'"', false);
            $this->ok($this->actingAs($this->secretary())->post(route('result-documents.generate', $proceeding)));

            // Every signer signs from the sitting, through the eSign screen.
            foreach (array_filter(array_column(app(ResultDocumentService::class)->signers($proceeding->fresh()), 'user_id')) as $signerId) {
                $signer = User::query()->findOrFail($signerId);
                $signer->forceFill(['must_change_password' => false, 'email_verified_at' => now()])->save();
                $this->actingAs($signer)->get(route('sitting.show', $proposal))->assertOk()->assertSee('id="sign-result-documents"', false);
                $this->travel(2)->minutes();
                $this->actingAs($signer)->from(route('sitting.show', $proposal))->post(route('result-documents.sign', $proceeding));
                if (session('esign.pending') !== null) {
                    $this->post(route('esign.simulator.submit'), ['reference' => (string) session('esign.pending')['reference'], 'decision' => 'sign', 'name' => $signer->name])->assertSessionHasNoErrors();
                }
            }
            $this->assertTrue(app(ResultDocumentService::class)->isFinal($proceeding->fresh()), 'Every member has signed.');

            $this->ok($this->actingAs($member)->post(route('cgpsc.proceedings.approve', $proceeding), ['promotion_as_on_year' => 2026]));
            $this->assertSame('result_approved', $proceeding->fresh()->status->value);
            // The result approved: no more taking back.
            $this->assertSame(__('dpc.recall.errors.result_approved'), app(DpcProposalService::class)->recallRefusal($proposal->fresh(), $ao));
            // Result approved: the promotion order and the mark are the department's (green).
            $this->assertSame(DpcCompletionService::PENDING, app(DpcCompletionService::class)->phase($proposal->fresh()));
        });

        $this->step('10 AH issues the promotion order', function () use ($ah, $proposal): void {
            $this->ok($this->actingAs($ah)->post(route('dpc-proposals.promotion-orders.store', $proposal), ['order_number' => 'F-2/2026/PHE/PROMO', 'order_date' => now()->toDateString(), 'confirm' => '1']));
            $order = DpcPromotionOrder::query()->sole();
            $this->assertStringStartsWith('%PDF', (string) Storage::disk((string) $order->disk)->get((string) $order->path));
            $this->assertCount(3, (array) $order->officers, 'Three promotion vacancies: three officers promoted.');
        });

        // MoM of 12 November 2026, points 2 and 4: the colours, and the AO's mark.
        $this->step('11 The DPC is running until the AO marks the DPC Proceeding Complete; then it is Closed for good', function () use ($ao, $ah, $deptAdmin, $proposal): void {
            $this->actingAs($deptAdmin)->get(route('department.allotments.index'))->assertOk()
                ->assertSee('data-proposal="'.$proposal->uuid.'"', false)->assertSee('data-dpc-phase="pending"', false);
            $this->actingAs($deptAdmin)->get(route('department.allotments.index', ['view' => 'closed']))->assertOk()
                ->assertDontSee('data-proposal="'.$proposal->uuid.'"', false);

            // The AH sees no mark; the AO does.
            $this->actingAs($ah)->get(route('dpc-proposals.show', $proposal))->assertOk()->assertDontSee('id="dpc-complete"', false);
            $this->actingAs($ah)->post(route('dpc-proposals.complete', $proposal), ['confirm' => '1'])
                ->assertSessionHasErrors(['complete' => __('dpc.completion.errors.not_ao')]);
            // The next step is the AO's, and it is flagged (MoM of 12 November 2026, point 1).
            $this->actingAs($ao)->get(route('dpc-proposals.show', $proposal))->assertOk()->assertSee('id="dpc-complete"', false)
                ->assertSee('data-next-step-target="dpc-complete"', false)->assertSee(__('dpc.next_step.mark_complete'))
                ->assertSee('js/next-step.js', false);
            $this->actingAs($ah)->get(route('dpc-proposals.show', $proposal))->assertSee(__('dpc.next_step.with_ao_complete'));
            $this->actingAs($ao)->post(route('dpc-proposals.complete', $proposal), [])->assertSessionHasErrors('confirm');

            $this->ok($this->actingAs($ao)->post(route('dpc-proposals.complete', $proposal), ['confirm' => '1']));
            $this->assertNotNull($proposal->fresh()->proceeding_completed_at);
            $this->assertSame($ao->id, $proposal->fresh()->proceeding_completed_by);

            $this->actingAs($ao)->get(route('dpc-proposals.show', $proposal))->assertOk()
                ->assertSee('id="dpc-completed"', false)->assertDontSee('id="dpc-complete"', false)->assertSee('data-dpc-phase="closed"', false);
            $this->actingAs($ao)->post(route('dpc-proposals.complete', $proposal), ['confirm' => '1'])
                ->assertSessionHasErrors(['complete' => __('dpc.completion.errors.already')]);

            // Closed: on the closed list, and no longer reassigned.
            $this->actingAs($deptAdmin)->get(route('department.allotments.index', ['view' => 'closed']))->assertOk()
                ->assertSee('data-proposal="'.$proposal->uuid.'"', false)->assertSee('data-dpc-phase="closed"', false)
                ->assertDontSee(route('department.allotments.dpc.edit', $proposal), false);
            $this->actingAs($deptAdmin)->get(route('department.allotments.index'))->assertOk()
                ->assertDontSee('data-proposal="'.$proposal->uuid.'"', false);
        });
    }
}
