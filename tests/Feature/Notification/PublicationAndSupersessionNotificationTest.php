<?php

declare(strict_types=1);

namespace Tests\Feature\Notification;

use App\Domain\Allotment\Services\ProposalAllotmentService;
use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\Master\Models\DpcType;
use App\Domain\Notification\Models\UserNotification;
use App\Domain\Proceeding\Events\ProceedingDocumentsPublished;
use App\Domain\Review\Events\DpcSupersededByReview;
use App\Enums\Role;
use Database\Seeders\LookupMasterSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The two events that are **not** workflow transitions — M11.
 *
 * Publication (M7 Phase 4) and supersession (M8 Phase 3) each got an event of
 * their own precisely because neither changes a state: reusing
 * `WorkflowTransitioned` would have the ledger claim a transition that never
 * happened. So each needs its own in-app listener, and this asserts both exist and
 * neither is silent.
 *
 * The supersession wording is the interesting one: **BD-11 is unresolved**, so the
 * notification may say which paper now governs and must say nothing about what
 * happens to an officer already promoted. A test pins that silence, because it is
 * the kind of thing a later "helpful" edit would remove.
 */
class PublicationAndSupersessionNotificationTest extends TestCase
{
    use RefreshDatabase;

    private Department $department;

    private User $ao;

    private User $ah;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(LookupMasterSeeder::class);

        $this->department = Department::query()->create([
            'code' => 'SE', 'name' => 'School Education Department', 'status' => 'active',
        ]);

        // Officers of no department (2026-12-08): the DPC's allotment names them.
        $this->ao = User::factory()->create();
        $this->ah = User::factory()->create();

        foreach (['proposal-uuid-1', 'proposal-uuid-2', 'review-proposal-uuid'] as $uuid) {
            app(ProposalAllotmentService::class)->allot($this->dpc($uuid), $this->ao, $this->ah, null);
        }
    }

    private function dpc(string $uuid): DpcProposal
    {
        $post = fn (string $name): DepartmentPost => DepartmentPost::query()->firstOrCreate(
            ['department_id' => $this->department->id, 'name' => $name],
            ['class_level' => 'I', 'status' => 'active'],
        );

        $proposal = DpcProposal::query()->create([
            'department_id' => $this->department->id,
            'dpc_type_id' => DpcType::query()->where('code', 'fresh')->firstOrFail()->id,
            'promotion_to_post_id' => $post('Deputy Director')->id,
            'promotion_from_post_id' => $post('Under Secretary')->id,
            'proposal_date' => '2026-06-25',
            'status' => 'approved',
        ]);
        $proposal->forceFill(['uuid' => $uuid])->save();

        return $proposal;
    }

    /** The DPC's allotted AO and AH — an officer is posted to no department (2026-12-08). */
    public function test_publication_notifies_the_dpcs_allotted_ao_and_ah(): void
    {
        ProceedingDocumentsPublished::dispatch(
            'proceeding-uuid-1', 'proposal-uuid-1', 'run-uuid-1',
            ['doc-uuid-1', 'doc-uuid-2'], $this->department->id, 'DPC-2026-SE-0001',
        );

        $this->assertSame(2, UserNotification::query()->count());
        $this->assertEqualsCanonicalizing([$this->ao->id, $this->ah->id], UserNotification::query()->pluck('user_id')->all());

        $notification = UserNotification::query()->firstOrFail();

        $this->assertSame(
            'The signed documents for DPC DPC-2026-SE-0001 have been released',
            $notification->title,
        );
        $this->assertStringContainsString('2 document(s) published', (string) $notification->body);
    }

    /** A DPC with no code yet still produces a legible title rather than "DPC ". */
    public function test_publication_without_a_dpc_code_still_reads_correctly(): void
    {
        ProceedingDocumentsPublished::dispatch(
            'proceeding-uuid-2', 'proposal-uuid-2', null, ['doc-uuid-3'], $this->department->id, null,
        );

        $this->assertSame(
            'The signed documents for your DPC have been released',
            UserNotification::query()->firstOrFail()->title,
        );
    }

    public function test_supersession_names_both_dpc_codes(): void
    {
        $this->supersede();

        $notification = UserNotification::query()->firstOrFail();

        $this->assertSame(
            'DPC DPC-2026-SE-0001 has been superseded by Review DPC DPC-2026-SE-0002',
            $notification->title,
        );
        $this->assertStringContainsString('DPC-2026-SE-0001', (string) $notification->body);
    }

    /**
     * **BD-11 is unresolved, so the notification asserts nothing about the
     * promotion.**
     *
     * The three plausible answers — the promotion stands and only the paper is
     * corrected; it is withdrawn from the date of the Review; it is withdrawn
     * retrospectively with recovery of pay — differ in what they do to a serving
     * officer's substantive rank and pay. Telling a department any of them before
     * CGPSC rules would be inventing service law.
     */
    public function test_supersession_says_nothing_about_what_happens_to_the_promotion(): void
    {
        $this->supersede();

        $notification = UserNotification::query()->firstOrFail();
        $text = $notification->title.' '.$notification->body;

        foreach ([
            'withdrawn', 'withdraw', 'cancelled', 'reverted', 'revert',
            'arrears', 'recovery', 'demoted', 'invalid', 'void',
        ] as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase(
                $forbidden,
                $text,
                "the supersession notification must not assert '{$forbidden}' while BD-11 is open",
            );
        }

        // What it *does* say: which list has stopped being the current one.
        $this->assertStringContainsString('no longer the current one', (string) $notification->body);
    }

    /** Nobody else: not another department's officer, nor an officer posted to this one but not allotted the DPC. */
    public function test_neither_event_notifies_anyone_but_the_allotted_officers(): void
    {
        $other = Department::query()->create([
            'code' => 'HE', 'name' => 'Higher Education', 'status' => 'active',
        ]);
        $outsider = User::factory()->assignedTo($other->id, Role::AuthorizedOfficer)->create();
        $postedHere = User::factory()->assignedTo($this->department->id, Role::AuthorizedOfficer)->create();

        ProceedingDocumentsPublished::dispatch(
            'p-uuid', 'pr-uuid', null, ['d-uuid'], $this->department->id, 'DPC-2026-SE-0001',
        );
        $this->supersede();

        $this->assertSame(0, UserNotification::query()->whereIn('user_id', [$outsider->id, $postedHere->id])->count());
    }

    private function supersede(): void
    {
        DpcSupersededByReview::dispatch(
            'chain-uuid-1', 1,
            'original-proposal-uuid', 'DPC-2026-SE-0001',
            'review-proposal-uuid', 'DPC-2026-SE-0002',
            $this->department->id,
        );
    }
}
