<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Maintenance\DpcRecordPurgeService;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\PreDpc\Models\PreDpcProposal;
use App\Enums\MasterStatus;
use App\Enums\Role;
use Database\Seeders\LookupMasterSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Concerns\RaisesDpcProposals;
use Tests\TestCase;

/**
 * Admin → Clear DPC data → one record (2026-12-16): "DPC delete kare to preDPC bhi
 * delete ho jaaye aur sab kuch related to that particular DPC". Every other DPC and
 * Pre-DPC, the number series, users and masters stay.
 */
class PurgeOneDpcRecordTest extends TestCase
{
    use RaisesDpcProposals;
    use RefreshDatabase;

    private User $admin;

    private User $ao;

    private Department $department;

    private DpcProposal $chosen;

    private DpcProposal $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(LookupMasterSeeder::class);
        Storage::fake('local');
        config(['dpc.dpc_data_purge.allowed_environments' => ['testing']]);

        $this->department = Department::query()->create(['code' => 'HE', 'name' => 'Higher Education', 'status' => 'active']);
        $this->admin = User::factory()->create();
        $this->admin->assignRole(Role::Admin->value);
        $this->ao = User::factory()->assignedTo($this->department, Role::AuthorizedOfficer)->create();
        User::factory()->assignedTo($this->department, Role::AdministrativeHead)->create();

        $this->chosen = $this->raiseDpc($this->ao, $this->makePost('Under Secretary', 5), $this->makePost('Deputy Secretary'));
        $this->other = $this->raiseDpc($this->ao, $this->makePost('Section Officer', 5), $this->makePost('Under Secretary II'));

        $this->assertNotSame($this->chosen->pre_dpc_proposal_id, $this->other->pre_dpc_proposal_id);

        // Both families carry the shared entries a real record has: a signature with
        // its signed file, the ledger entry citing it, a timeline entry, a NEW badge.
        foreach ([$this->chosen, $this->other] as $dpc) {
            $preDpc = PreDpcProposal::query()->findOrFail($dpc->pre_dpc_proposal_id);
            $path = "private/signatures/pre-dpc-{$preDpc->id}.pdf";
            $signature = DB::table('signatures')->insertGetId(['user_id' => $this->ao->id, 'signable_type' => $preDpc->getMorphClass(), 'signable_id' => $preDpc->id, 'provider' => 'mock', 'signed_disk' => 'local', 'signed_path' => $path]);
            DB::table('workflow_transitions')->insert(['uuid' => (string) Str::uuid(), 'workflow' => 'pre_dpc', 'subject_type' => $preDpc->getMorphClass(), 'subject_id' => $preDpc->id, 'event' => 'approve', 'to_state' => 'approved', 'occurred_at' => now(), 'signature_id' => $signature]);
            DB::table('user_new_items')->insert(['user_id' => $this->ao->id, 'subject_type' => $dpc->getMorphClass(), 'subject_id' => $dpc->id, 'event' => 'dpc', 'revision_key' => '1', 'label' => 'x', 'url' => 'http://localhost/x', 'created_at' => now(), 'updated_at' => now()]);
            Storage::disk('local')->put($path, 'signed');
        }

        // Not DPC: a master's order file and a user's audit.
        DB::table('audits')->insert(['event' => 'updated', 'auditable_type' => $this->admin->getMorphClass(), 'auditable_id' => $this->admin->id]);
    }

    private function makePost(string $name, ?int $duration = null): DepartmentPost
    {
        return DepartmentPost::query()->create([
            'department_id' => $this->department->id,
            'name' => $name,
            'class_level' => 'I',
            'promotion_duration_years' => $duration, 'retirement_age' => 62,
            'effective_from' => '2026-01-01',
            'status' => MasterStatus::Active->value,
        ]);
    }

    private function service(): DpcRecordPurgeService
    {
        return app(DpcRecordPurgeService::class);
    }

    /**
     * @param  array<string, list<int>>  $family
     */
    private function present(array $family): int
    {
        $rows = 0;

        foreach ($family as $table => $ids) {
            $rows += DB::table($table)->whereIn('id', $ids)->count();
        }

        return $rows;
    }

    /**
     * @return array<string, int>
     */
    private function keptCounts(): array
    {
        $counts = [];

        foreach (['users', 'model_has_roles', 'user_department_assignments', 'departments', 'department_posts', 'dpc_id_sequences', 'recruitment_rules'] as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        $counts['user_audits'] = DB::table('audits')->where('auditable_type', $this->admin->getMorphClass())->count();

        return $counts;
    }

    public function test_a_dpc_takes_its_pre_dpc_and_everything_about_it_and_nothing_else(): void
    {
        $service = $this->service();
        $chosen = $service->family(DpcRecordPurgeService::DPC, $this->chosen->id);
        $other = $service->family(DpcRecordPurgeService::DPC, $this->other->id);

        // The DPC takes its Pre-DPC, and the shared entries of both go with them.
        $this->assertSame([$this->chosen->id], $chosen['dpc_proposals']);
        $this->assertSame([(int) $this->chosen->pre_dpc_proposal_id], $chosen['pre_dpc_proposals']);
        $this->assertCount(1, $chosen['signatures']);
        $this->assertCount(1, $chosen['workflow_transitions']);
        $this->assertCount(1, $chosen['user_new_items']);
        $this->assertArrayHasKey('proposal_allotments', $chosen);

        // The two families share no row.
        foreach ($chosen as $table => $ids) {
            $this->assertSame([], array_intersect($ids, $other[$table] ?? []), "{$table} rows in both families");
        }

        $kept = $this->keptCounts();
        $chosenFile = 'private/signatures/pre-dpc-'.$this->chosen->pre_dpc_proposal_id.'.pdf';
        $otherFile = 'private/signatures/pre-dpc-'.$this->other->pre_dpc_proposal_id.'.pdf';

        $plan = $service->plan(DpcRecordPurgeService::DPC, $this->chosen->id);
        $this->assertSame([], $plan['blockers']);
        $this->assertCount(2, $plan['records']);   // the DPC and its Pre-DPC
        $this->assertGreaterThanOrEqual(1, $plan['files']);
        $filesBefore = count(Storage::disk('local')->allFiles());

        $result = $service->apply(DpcRecordPurgeService::DPC, $this->chosen->id, (string) $this->chosen->dpc_code, $plan['scope'], false, $this->admin);

        $this->assertSame(0, $this->present($chosen), 'a row of the chosen DPC survived');
        $this->assertSame(array_sum(array_map('count', $chosen)), $result['total']);
        $this->assertSame($this->present($other), array_sum(array_map('count', $other)), 'a row of the other DPC was deleted');
        $this->assertSame($kept, $this->keptCounts());

        // Deleted with the purged rows, including the soft-deleted-draft safety net:
        // even a withTrashed() read finds nothing.
        $this->assertNull(PreDpcProposal::withTrashed()->find($this->chosen->pre_dpc_proposal_id));
        $this->assertNull(DpcProposal::withTrashed()->find($this->chosen->id));

        // Exactly the chosen family's files went; the other family's stayed.
        // (The fixture writes only the signed PDFs; the family's other file columns
        // name files never put on the fake disk, which the purge reports as missing.)
        $this->assertSame($plan['files'], array_sum($result['files']));
        $this->assertSame(0, $result['files']['kept_shared']);
        $this->assertSame($filesBefore - $result['files']['deleted'], count(Storage::disk('local')->allFiles()));
        Storage::disk('local')->assertMissing($chosenFile);
        Storage::disk('local')->assertExists($otherFile);
        $this->assertSame(1, DB::table('security_events')->where('event', 'dpc_data.record_purged')->count());
    }

    public function test_a_pre_dpc_takes_every_dpc_drawn_from_it(): void
    {
        $preDpc = (int) $this->chosen->pre_dpc_proposal_id;
        $family = $this->service()->family(DpcRecordPurgeService::PRE_DPC, $preDpc);

        $this->assertSame([$this->chosen->id], $family['dpc_proposals']);

        $number = (string) PreDpcProposal::query()->findOrFail($preDpc)->pre_dpc_number;
        $scope = $this->service()->plan(DpcRecordPurgeService::PRE_DPC, $preDpc)['scope'];
        $this->service()->apply(DpcRecordPurgeService::PRE_DPC, $preDpc, $number, $scope, false, $this->admin);

        $this->assertNull(DpcProposal::withTrashed()->find($this->chosen->id));
        $this->assertNotNull(DpcProposal::query()->find($this->other->id));
    }

    public function test_a_wrong_number_or_a_refused_environment_changes_nothing(): void
    {
        $family = $this->service()->family(DpcRecordPurgeService::DPC, $this->chosen->id);
        $rows = $this->present($family);
        $scope = $this->service()->plan(DpcRecordPurgeService::DPC, $this->chosen->id)['scope'];

        try {
            $this->service()->apply(DpcRecordPurgeService::DPC, $this->chosen->id, (string) $this->other->dpc_code, $scope);
            $this->fail('A wrong number was accepted.');
        } catch (RuntimeException) {
        }

        config(['dpc.dpc_data_purge.allowed_environments' => ['uat']]);

        try {
            $this->service()->apply(DpcRecordPurgeService::DPC, $this->chosen->id, (string) $this->chosen->dpc_code, $scope);
            $this->fail('A refused environment was accepted.');
        } catch (RuntimeException) {
        }

        $this->assertSame($rows, $this->present($family));
    }

    public function test_the_administrator_finds_previews_and_deletes_it_from_the_browser(): void
    {
        $code = (string) $this->chosen->dpc_code;

        $this->actingAs($this->admin)->get(route('admin.dpc-data-purge.index', ['q' => $code]))
            ->assertOk()
            ->assertSee('id="dpc-record-found"', false)
            ->assertSee($code);

        $preDpcNumber = (string) PreDpcProposal::query()->findOrFail($this->chosen->pre_dpc_proposal_id)->pre_dpc_number;

        $this->actingAs($this->admin)
            ->get(route('admin.dpc-data-purge.index', ['q' => $code, 'kind' => 'dpc', 'id' => $this->chosen->id]))
            ->assertOk()
            ->assertSee('id="dpc-record-preview"', false)
            ->assertSee('id="dpc-record-purge-form"', false)
            ->assertSee($preDpcNumber)                       // its Pre-DPC is named as going
            ->assertDontSee((string) $this->other->dpc_code);  // the other DPC is not

        $form = ['kind' => 'dpc', 'id' => (string) $this->chosen->id, 'scope' => $this->service()->plan('dpc', $this->chosen->id)['scope']];

        $this->actingAs($this->admin)->delete(route('admin.dpc-data-purge.record.destroy'), $form + ['record_confirmation' => 'wrong'])
            ->assertSessionHasErrors('record_confirmation');
        $this->assertNotNull(DpcProposal::query()->find($this->chosen->id));

        $this->actingAs($this->admin)->delete(route('admin.dpc-data-purge.record.destroy'), $form + ['record_confirmation' => $code])
            ->assertRedirect(route('admin.dpc-data-purge.index'))
            ->assertSessionHas('status');

        $this->assertNull(DpcProposal::withTrashed()->find($this->chosen->id));
        $this->assertNotNull(DpcProposal::query()->find($this->other->id));
    }

    public function test_only_the_administrator_and_only_where_allowed(): void
    {
        $form = ['kind' => 'dpc', 'id' => (string) $this->chosen->id, 'record_confirmation' => (string) $this->chosen->dpc_code, 'scope' => $this->service()->plan('dpc', $this->chosen->id)['scope']];

        $this->actingAs($this->ao)->delete(route('admin.dpc-data-purge.record.destroy'), $form)->assertForbidden();

        config(['dpc.dpc_data_purge.allowed_environments' => ['uat']]);
        $this->actingAs($this->admin)->delete(route('admin.dpc-data-purge.record.destroy'), $form)->assertForbidden();

        $this->assertNotNull(DpcProposal::query()->find($this->chosen->id));
    }

    /**
     * A preview is a promise about what goes. When the data has moved since — here a
     * NEW badge raised on the DPC after the preview — the delete is refused and
     * nothing goes.
     */
    public function test_a_delete_from_a_stale_preview_is_refused(): void
    {
        $scope = $this->service()->plan(DpcRecordPurgeService::DPC, $this->chosen->id)['scope'];

        DB::table('user_new_items')->insert(['user_id' => $this->admin->id, 'subject_type' => $this->chosen->getMorphClass(), 'subject_id' => $this->chosen->id, 'event' => 'later', 'revision_key' => '2', 'label' => 'x', 'url' => 'http://localhost/x', 'created_at' => now(), 'updated_at' => now()]);
        $rows = $this->present($this->service()->family(DpcRecordPurgeService::DPC, $this->chosen->id));

        try {
            $this->service()->apply(DpcRecordPurgeService::DPC, $this->chosen->id, (string) $this->chosen->dpc_code, $scope);
            $this->fail('A stale preview was accepted.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('changed after the preview', $e->getMessage());
        }

        $this->assertSame($rows, $this->present($this->service()->family(DpcRecordPurgeService::DPC, $this->chosen->id)));
    }

    /**
     * Two DPCs drawn from one Pre-DPC: choosing either takes both. The preview names
     * both, and the delete needs the whole scope confirmed, not only the number.
     */
    public function test_several_dpcs_are_named_and_need_the_whole_scope_confirmed(): void
    {
        // The other DPC drawn from the chosen DPC's Pre-DPC; its own Pre-DPC is left
        // with no DPC.
        $orphan = (int) $this->other->pre_dpc_proposal_id;
        DB::table('dpc_proposals')->where('id', $this->other->id)->update(['pre_dpc_proposal_id' => $this->chosen->pre_dpc_proposal_id]);

        $plan = $this->service()->plan(DpcRecordPurgeService::DPC, $this->chosen->id);
        $this->assertSame(2, $plan['dpcs']);

        $code = (string) $this->chosen->dpc_code;
        $form = ['kind' => 'dpc', 'id' => (string) $this->chosen->id, 'scope' => $plan['scope'], 'record_confirmation' => $code];

        $this->actingAs($this->admin)
            ->get(route('admin.dpc-data-purge.index', ['q' => $code, 'kind' => 'dpc', 'id' => $this->chosen->id]))
            ->assertOk()
            ->assertSee('id="dpc-record-many"', false)
            ->assertSee('id="all_dpcs"', false)
            ->assertSee($code)
            ->assertSee((string) $this->other->dpc_code);   // the other DPC is named as going

        // The number alone is not enough.
        $this->actingAs($this->admin)->delete(route('admin.dpc-data-purge.record.destroy'), $form)
            ->assertSessionHasErrors('record_confirmation');
        $this->assertNotNull(DpcProposal::query()->find($this->other->id));

        $this->actingAs($this->admin)->delete(route('admin.dpc-data-purge.record.destroy'), $form + ['all_dpcs' => '1'])
            ->assertRedirect(route('admin.dpc-data-purge.index'));

        $this->assertNull(DpcProposal::withTrashed()->find($this->chosen->id));
        $this->assertNull(DpcProposal::withTrashed()->find($this->other->id));
        $this->assertNotNull(PreDpcProposal::query()->find($orphan));   // not drawn on by either
    }

    /** Production is refused in the service itself, whatever the configuration says. */
    public function test_production_is_refused_even_when_configured(): void
    {
        $scope = $this->service()->plan(DpcRecordPurgeService::DPC, $this->chosen->id)['scope'];
        $this->app['env'] = 'production';
        config(['dpc.dpc_data_purge.allowed_environments' => ['production']]);

        try {
            $this->service()->apply(DpcRecordPurgeService::DPC, $this->chosen->id, (string) $this->chosen->dpc_code, $scope);
            $this->fail('Production was accepted.');
        } catch (RuntimeException) {
        }

        $this->app['env'] = 'testing';
        $this->assertNotNull(DpcProposal::query()->find($this->chosen->id));
    }
}
