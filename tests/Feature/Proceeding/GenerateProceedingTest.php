<?php

declare(strict_types=1);

namespace Tests\Feature\Proceeding;

use App\Domain\Authentication\Models\User;
use App\Domain\Master\Models\ProceedingInstruction;
use App\Domain\Proceeding\Models\DpcCirRemark;
use App\Domain\Proceeding\Models\DpcKaryavahiRequest;
use App\Domain\Proceeding\Models\DpcProceeding;
use App\Domain\Proceeding\Services\CommitteeSittingService;
use App\Enums\Role;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Proceeding\Concerns\BuildsProceedings;
use Tests\TestCase;

/**
 * Generate Proceeding (MoM of 27 November 2026, point 12): Calculate's place on the
 * DPC Chairman's sitting — the same gate and calculation — and the page it opens: the
 * result, the CIR remarks, the CGPSC Admin's instructions, a remark, "None of the
 * Above", and "Karyawahi Vivran".
 */
final class GenerateProceedingTest extends TestCase
{
    use BuildsProceedings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootProceeding();
        $this->officer(1, 'US1', $this->urCategoryId(), [2021 => 'क', 2022 => 'क', 2023 => 'क', 2024 => 'क', 2025 => 'क']);
        $this->officer(2, 'US2', $this->urCategoryId(), [2021 => 'क', 2022 => 'क', 2023 => 'क', 2024 => 'क', 2025 => 'क']);
        $this->everyMemberAgrees($this->proposal);
        Carbon::setTestNow(app(CommitteeSittingService::class)->schedule($this->proposal)->scheduledFor()->copy()->addMinute());
        foreach ([$this->memberOne, $this->memberTwo] as $member) {
            $member->forceFill(['must_change_password' => false, 'email_verified_at' => now()])->save();
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function instructions(): void
    {
        foreach ([1, 2, 3] as $n) {
            ProceedingInstruction::query()->create(['sort_order' => $n, 'text_en' => 'Instruction '.$n, 'text_hi' => 'निर्देश '.$n, 'status' => 'active']);
        }
        ProceedingInstruction::query()->create(['sort_order' => 9, 'text_en' => 'Withdrawn instruction', 'text_hi' => 'वापस लिया गया निर्देश', 'status' => 'inactive']);
    }

    public function test_generate_proceeding_takes_calculates_place_and_karyavahi_vivran_follows_the_rules(): void
    {
        // In Calculate's place, on the sitting.
        $this->actingAs($this->memberOne)->get(route('sitting.show', $this->proposal))->assertOk()
            ->assertSee(__('proceeding.generate.button'));
        $this->post(route('dpc-proposals.calculate', $this->proposal))->assertRedirect(route('sitting.proceeding', $this->proposal));
        $run = $this->latestRun();

        // The page: the result, and — none configured — the Admin's instructions asked for.
        $this->get(route('sitting.proceeding', $this->proposal))->assertOk()
            ->assertSee('id="generate-result"', false)->assertSee('US1')
            ->assertSee('id="instructions-not-configured"', false);
        $this->post(route('sitting.karyavahi', $this->proposal), ['none_of_the_above' => '1'])
            ->assertSessionHasErrors(['karyavahi' => __('proceeding.generate.instructions_not_configured')]);

        $this->instructions();
        $page = $this->get(route('sitting.proceeding', $this->proposal))->assertOk();
        $page->assertSee('Instruction 1')->assertSee('Instruction 3')->assertDontSee('Withdrawn instruction')->assertSee('id="karyavahi-vivran"', false);
        $offered = ProceedingInstruction::query()->offered()->pluck('id')->all();
        $withdrawn = ProceedingInstruction::query()->where('status', 'inactive')->value('id');

        // One or more instructions, or "None of the Above" alone.
        $this->post(route('sitting.karyavahi', $this->proposal), [])->assertSessionHasErrors(['karyavahi' => __('proceeding.generate.choose_one')]);
        $this->post(route('sitting.karyavahi', $this->proposal), ['instructions' => [$offered[0]], 'none_of_the_above' => '1'])->assertSessionHasErrors(['karyavahi' => __('proceeding.generate.not_both')]);
        $this->post(route('sitting.karyavahi', $this->proposal), ['instructions' => [$withdrawn]])->assertSessionHasErrors(['karyavahi' => __('proceeding.generate.unknown_instruction')]);

        // A CIR candidate needs the DPC Chairman's remark first (point 10).
        $held = $run->results()->orderBy('sn')->firstOrFail();
        $verdict = $held->verdict;
        $verdict['remark'] = 'CIR';
        $verdict['failure_reasons'] = ['CR of 2021 not on file.'];
        $held->forceFill(['verdict' => $verdict, 'remark' => 'CIR'])->saveQuietly();
        $this->post(route('sitting.karyavahi', $this->proposal), ['instructions' => [$offered[0]]])->assertSessionHasErrors('karyavahi');
        $this->get(route('sitting.proceeding', $this->proposal))->assertSee('id="cir-remarks"', false)->assertSee('CR of 2021 not on file.');
        $this->post(route('dpc-proposals.calculations.cir-remark', [$this->proposal, $run->uuid, $held->sn]), ['cir_remarks' => 'Held for the 2021 CR.'])->assertSessionHasNoErrors();
        $this->assertSame(1, DpcCirRemark::query()->count());

        // Another member reads the page, and presses nothing.
        $this->actingAs($this->memberTwo)->get(route('sitting.proceeding', $this->proposal))->assertOk()
            ->assertSee(__('proceeding.generate.awaiting_chairman'))->assertDontSee('id="karyavahi-form"', false);
        $this->post(route('sitting.karyavahi', $this->proposal), ['instructions' => [$offered[0]]])->assertSessionHasErrors(['karyavahi' => __('proceeding.generate.only_dpc_chairman')]);
        $this->actingAs(User::factory()->create())->get(route('sitting.proceeding', $this->proposal))->assertForbidden();

        // The DPC Chairman: two instructions and a remark.
        $this->actingAs($this->memberOne)->post(route('sitting.karyavahi', $this->proposal), ['instructions' => [$offered[0], $offered[2]], 'karyavahi_remarks' => 'Proceed.'])
            ->assertSessionHasNoErrors()->assertRedirect(route('sitting.proceeding', $this->proposal));
        $request = DpcKaryavahiRequest::query()->sole();
        $this->assertSame((int) $run->id, (int) $request->dpc_calculation_run_id);
        $this->assertSame(['Instruction 1', 'Instruction 3'], array_column($request->instructions, 'text_en'), 'The wording is kept as it stood.');
        $this->assertFalse($request->none_of_the_above);
        $this->assertSame('Proceed.', $request->remarks);
        $this->get(route('sitting.proceeding', $this->proposal))->assertSee('id="karyavahi-requested"', false);
    }

    public function test_none_of_the_above_alone_is_accepted(): void
    {
        $this->instructions();
        $this->actingAs($this->memberOne)->post(route('dpc-proposals.calculate', $this->proposal));
        $this->post(route('sitting.karyavahi', $this->proposal), ['none_of_the_above' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue(DpcKaryavahiRequest::query()->sole()->none_of_the_above);
        $this->assertSame([], DpcKaryavahiRequest::query()->sole()->instructions);
    }

    public function test_generate_proceeding_opens_the_sittings_proceeding_when_none_is_open(): void
    {
        DB::table('dpc_proceedings')->where('id', $this->proceeding->id)->delete();
        $this->assertSame(0, DpcProceeding::query()->count());

        $this->actingAs($this->memberOne)->post(route('dpc-proposals.calculate', $this->proposal))->assertRedirect(route('sitting.proceeding', $this->proposal));
        $proceeding = DpcProceeding::query()->sole();
        $this->assertTrue($proceeding->isOpen());
        $this->assertSame($this->memberOne->id, (int) $proceeding->conducted_by);
        $this->assertNotNull($proceeding->latest_calculation_run_id);
    }

    public function test_the_cgpsc_admin_keeps_the_instructions(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::Admin->value);

        $this->actingAs($admin)->get(route('admin.proceeding-instructions.index'))->assertOk()->assertSee(__('admin.proceeding_instructions.none'));
        $this->post(route('admin.proceeding-instructions.store'), ['sort_order' => 1, 'text_en' => 'First', 'text_hi' => 'पहला', 'status' => 'active'])
            ->assertRedirect(route('admin.proceeding-instructions.index'));
        $instruction = ProceedingInstruction::query()->sole();
        $this->put(route('admin.proceeding-instructions.update', $instruction), ['sort_order' => 2, 'text_en' => 'First, amended', 'text_hi' => 'पहला, संशोधित', 'status' => 'active'])->assertSessionHasNoErrors();
        $this->assertSame('First, amended', $instruction->fresh()->text_en);
        $this->post(route('admin.proceeding-instructions.store'), ['sort_order' => 1, 'text_en' => '', 'text_hi' => '', 'status' => 'active'])->assertSessionHasErrors(['text_en', 'text_hi']);
        $this->delete(route('admin.proceeding-instructions.destroy', $instruction))->assertRedirect();
        $this->assertSame(0, ProceedingInstruction::query()->count());

        // Not the DPC Chairman's to keep.
        $this->actingAs($this->memberOne)->get(route('admin.proceeding-instructions.index'))->assertForbidden();
    }
}
