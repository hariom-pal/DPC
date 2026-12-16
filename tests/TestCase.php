<?php

declare(strict_types=1);

namespace Tests;

use App\Domain\Authentication\Models\User;
use App\Domain\Authentication\Services\AccountSessions;
use App\Domain\Authentication\Services\SessionSignIn;
use App\Domain\Committee\Models\CgpscChairman;
use App\Domain\Dpc\Models\DpcAdministrativeAcceptance;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Master\Models\ClassMaster;
use App\Domain\Master\Models\ProceedingInstruction;
use App\Domain\PreDpc\Models\PreDpcPromotionSource;
use App\Domain\PreDpc\Models\PreDpcProposal;
use App\Domain\PreDpc\Models\PreDpcSectionAgreement;
use App\Domain\PreDpc\Models\PreDpcSeniorityList;
use App\Domain\PreDpc\Services\PreDpcAgreementService;
use App\Domain\Proceeding\Models\DpcProceeding;
use App\Domain\Proceeding\Services\CirRemarkService;
use App\Domain\Proceeding\Services\GenerateProceedingService;
use App\Domain\Proceeding\Services\ProceedingCalculationService;
use App\Domain\Proceeding\Services\ResultDocumentService;
use App\Enums\Role;
use App\Http\Controllers\Auth\ProfileController;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    /**
     * Give every test its own disk, clear the Class Master's memo, and make sure
     * the Commission has a Chairman.
     *
     * **The disk had to move here, and for the same reason the memo is here.**
     * Ten test files faked `local` and six did not, so a document or signature
     * test wrote **real files into `storage/app/private`** — a hundred of them per
     * run of one test class. Two consequences, and the second is the serious one:
     * a developer's storage directory filled with orphans after every run, and a
     * test asserting that a document exists could be satisfied by a file the
     * *previous* run left behind. An evidence-integrity test that passes on
     * yesterday's evidence is not testing anything.
     *
     * `local` is the only disk the application writes to — documents, signatures,
     * import batches and Government Order PDFs all land there — so faking it once
     * isolates all of them. Laravel clears the faked directory itself.
     *
     * The same argument covers the memo below: a cache that has to be remembered
     * per test is a cache that will be forgotten, and so is a faked disk.
     */
    /**
     * Signing in as another user in a test is a fresh sign-in, as it is in a browser.
     *
     * `AuthenticateSession` (2026-10-26) keeps the signed-in account's password hash
     * in the session and logs the session out when it no longer matches. A real
     * login records the new account's hash; `actingAs()` does not go through login,
     * so without this a test that switches from one account to another would be
     * signed out for carrying the previous account's hash.
     */
    public function be(Authenticatable $user, $guard = null)
    {
        parent::be($user, $guard);

        if ($this->app->bound('session.store')) {
            $this->app['session.store']->forget('password_hash_'.($guard ?? $this->app['auth']->getDefaultDriver()));

            // `actingAs` stands for a completed sign-in, the OTP challenge included
            // (Phase 1, 2026-10-27); tests of the challenge itself sign in over HTTP.
            $this->app['session.store']->put(SessionSignIn::MFA_SESSION_KEY, $user->getAuthIdentifier());
            $this->app['session.store']->put(AccountSessions::EPOCH_SESSION_KEY, (int) ($user->session_epoch ?? 0));
            // …and the AO's / AH's profile confirmed for the session (2026-10-28).
            $this->app['session.store']->put(ProfileController::SESSION_KEY, true);
        }

        return $this;
    }

    /**
     * Pass the sign-in OTP challenge with the fixed test code, after a password
     * step that redirected to it (Phase 1, 2026-10-27: every sign-in is challenged).
     */
    protected function passSignInChallenge(): TestResponse
    {
        return $this->post(route('verify.store'), ['email_code' => '123456', 'mobile_code' => '123456']);
    }

    /**
     * From the identity step of a pending sign-in, through the simulated DigiLocker
     * (with the officer's own recorded details unless `$as` overrides them) to the
     * OTP challenge (2026-10-27). Returns the last
     * response — a redirect to the OTP screen when the identity matched.
     *
     * @param  array<string, string>  $as
     */
    protected function passIdentityAndDeclaration(User $user, array $as = []): TestResponse
    {
        $start = $this->post(route('identity.start'));
        parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);
        $user = $user->fresh() ?? $user;

        $callback = $this->post(route('identity.simulator.submit'), array_replace([
            'state' => (string) ($query['state'] ?? ''),
            'decision' => 'allow',
            'name' => (string) $user->name,
            'date_of_birth' => (string) $user->date_of_birth?->toDateString(),
            'gender' => (string) $user->gender,
            'aadhaar_verified' => '1',
        ], $as));

        return $this->get((string) $callback->headers->get('Location'));
    }

    /**
     * Stand in for a completed first sign-in on an account created by a service or
     * seeder (2026-10-27): identity verified through the simulated DigiLocker.
     */
    protected function markIdentityVerified(User $user): User
    {
        $user->forceFill(['identity_verified_at' => now(), 'identity_verification_method' => 'digilocker_simulated'])->save();

        return $user;
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        ClassMaster::flushCache();

        $this->ensureCgpscChairman();
        $this->attachSeniorityListsAutomatically();
    }

    /**
     * Whether every Pre-DPC post is given a seniority list on its own. Set false in a
     * test of the requirement itself (MoM of 27 November 2026, point 1).
     */
    protected bool $autoSeniorityLists = true;

    /**
     * The seniority lists every Pre-DPC requires before it is submitted (MoM of
     * 27 November 2026, point 1): one of the post promoted to and one of each post
     * promoted from. Some fifty tests submit a Pre-DPC through half a dozen fixtures
     * and the eSign screen; for the reason given above for the CGPSC Chairman, a
     * precondition every one of them would have to remember is attached here, as a
     * row naming a file on the faked disk, whenever a Pre-DPC names a post. A test of
     * the requirement turns it off with `$autoSeniorityLists = false`.
     */
    private function attachSeniorityListsAutomatically(): void
    {
        if (! Schema::hasTable('pre_dpc_seniority_lists')) {
            return;
        }

        $attach = function (int $proposalId, string $kind, ?int $postId): void {
            if (! $this->autoSeniorityLists || $postId === null) {
                return;
            }
            PreDpcSeniorityList::query()->firstOrCreate(
                ['pre_dpc_proposal_id' => $proposalId, 'kind' => $kind, 'department_post_id' => $postId],
                ['disk' => 'local', 'path' => 'pre-dpc-seniority/test-'.$kind.'-'.$postId.'.pdf', 'original_name' => 'seniority-'.$kind.'-'.$postId.'.pdf', 'sha256' => hash('sha256', $kind.$postId)],
            );
        };

        PreDpcProposal::saved(fn (PreDpcProposal $p) => $attach($p->id, PreDpcSeniorityList::TO, $p->promotion_to_post_id));
        PreDpcPromotionSource::created(fn (PreDpcPromotionSource $s) => $attach((int) $s->pre_dpc_proposal_id, PreDpcSeniorityList::FROM, (int) $s->promotion_from_post_id));
    }

    /**
     * Record a CGPSC Chairman, because item 9 makes one a precondition for
     * everything downstream.
     *
     * The change register of 2026-08-26 requires every DPC committee to include the
     * CGPSC Chairman, and `DpcCommitteeService` refuses to compose a committee when
     * no Chairman is on record. That turns "a Chairman exists" into a precondition
     * of the *whole* DPC workflow — not of the committee screen alone — so a fixture
     * that omits it fails at submission with a message about a master nobody was
     * testing.
     *
     * It lives here rather than in each fixture for the reason already written
     * above about the faked disk: a precondition that has to be remembered per test
     * is one that will be forgotten. A test that cares about the Chairman
     * specifically — appointment, succession, the missing-Chairman refusal — deletes
     * or replaces this row, which is cheap and explicit.
     *
     * **Guarded on the table existing.** Some tests run without `RefreshDatabase`,
     * and a few exercise migrations directly; touching a table that is not there
     * would turn those into errors about the Chairman.
     */
    private function ensureCgpscChairman(): void
    {
        if (! Schema::hasTable('cgpsc_chairmen')) {
            return;
        }

        if (CgpscChairman::query()->serving()->exists()) {
            return;
        }

        $chairman = new CgpscChairman([
            'name' => 'Dr. Ajay Kumar Shrivastava',
            'designation' => 'Chairman, Chhattisgarh Public Service Commission',
            'effective_from' => now()->subYear()->toDateString(),
        ]);

        // `active_flag` is not fillable — appointment is the service's job, and the
        // service writes a timeline entry a fixture does not want. Forced here for
        // the same reason the fixtures force `PreDpcProposal`'s workflow columns.
        $chairman->forceFill(['active_flag' => 1])->save();
    }

    /**
     * The AH's Administrative Acceptance for this sending (2026-11-30): what the AH
     * uploads before every approval to the Secretary. A test that approves records it.
     */
    protected function acceptAdministratively(DpcProposal $proposal): void
    {
        DpcAdministrativeAcceptance::query()->create([
            'dpc_proposal_id' => $proposal->id,
            'disk' => 'local',
            'path' => 'private/administrative-acceptances/test.pdf',
            'original_name' => 'administrative-acceptance.pdf',
            'size_bytes' => 4,
            'sha256' => hash('sha256', '%PDF'),
            'uploaded_by' => (int) User::query()->value('id'),
            'uploaded_at' => now(),
        ]);
    }

    /**
     * Everything the MoM of 27 November 2026 (points 10, 12 and 13) puts before a
     * result's approval, for a test whose subject is what comes after it: the DPC
     * Chairman's remark on each CIR candidate, Karyawahi Vivran ("None of the Above"),
     * the Secretary's Karyawahi, and every member's signature.
     */
    protected function completeKaryavahi(DpcProceeding $proceeding, User $dpcChairman): void
    {
        $proceeding = $proceeding->fresh() ?? $proceeding;
        $run = app(ProceedingCalculationService::class)->latestRun($proceeding);
        // Nothing to make the Karyawahi from: the approval says why itself.
        if ($run === null || ! $proceeding->isOpen() || app(ProceedingCalculationService::class)->isStale($proceeding)) {
            return;
        }
        foreach (app(CirRemarkService::class)->missing($run) as $cir) {
            app(CirRemarkService::class)->save($run, $cir, $dpcChairman, 'Held for want of a mandatory record.');
        }
        if (! ProceedingInstruction::query()->exists()) {
            ProceedingInstruction::query()->create(['sort_order' => 1, 'text_en' => 'Instruction', 'text_hi' => 'निर्देश', 'status' => 'active']);
        }
        if (app(GenerateProceedingService::class)->currentRequest($proceeding) === null) {
            app(GenerateProceedingService::class)->requestKaryavahi($proceeding, $dpcChairman, [], true, null);
        }
        $secretary = User::query()->whereHas('roles', fn ($q) => $q->where('name', Role::Secretary->value))->first();
        if ($secretary === null) {
            $secretary = User::factory()->create();
            $secretary->assignRole(Role::Secretary->value);
        }
        $documents = app(ResultDocumentService::class);
        $documents->generate($proceeding->fresh(), $secretary);
        foreach (array_filter(array_column($documents->signers($proceeding->fresh()), 'user_id')) as $userId) {
            $user = User::query()->findOrFail($userId);
            if ($documents->signRefusal($proceeding->fresh(), $user) === null) {
                $documents->sign($proceeding->fresh(), $user);
            }
        }
    }

    /**
     * The AO's Agree on both sections of the send in front of them (2026-12-16),
     * which Accept with eSign requires.
     */
    protected function agreePreDpc(PreDpcProposal $proposal, User $ao): void
    {
        foreach (PreDpcSectionAgreement::SECTIONS as $section) {
            app(PreDpcAgreementService::class)->agree($proposal->fresh(), $ao, $section);
        }
    }

    /**
     * The allotted AO sends an accepted Pre-DPC back to the Department Admin for
     * correction (2026-12-16): the Department Admin may amend it only then.
     */
    protected function requestPreDpcCorrection(PreDpcProposal $proposal, User $ao, string $reason = 'Correct the data.'): void
    {
        $this->actingAs($ao)->post(route('pre-dpc.correction.request', $proposal), ['correction_reason' => $reason])
            ->assertSessionHasNoErrors();
    }
}
