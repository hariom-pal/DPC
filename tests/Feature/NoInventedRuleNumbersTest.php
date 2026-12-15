<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\Maintenance\DpcDataPurgePlan;
use App\Domain\Maintenance\UatCleanupPlan;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\Master\Models\PayScale;
use App\Domain\PreDpc\Models\PreDpcProposal;
use App\Enums\MasterStatus;
use App\Enums\Role;
use Database\Seeders\LookupMasterSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Concerns\OpensPreDpcs;
use Tests\Concerns\PrescribesQualifications;
use Tests\TestCase;

/**
 * CGPSC (2026-12-06): no developer-invented rule number may reach a user.
 *
 * During development the internal "Coder Instructions" were cited by paragraph
 * ("Rule 1.1", "rule 4.4", "नियम 2.3"). Officers read those as
 * real recruitment rules, so they were removed from every screen, message and
 * PDF. Rule numbers a department or administrator enters (a Pre-DPC's
 * government order, a recruitment rule's GO number, an uploaded PDF) are data
 * and must still show.
 */
class NoInventedRuleNumbersTest extends TestCase
{
    use OpensPreDpcs;
    use PrescribesQualifications;
    use RefreshDatabase;

    /**
     * The invented shapes: a rule/clause/paragraph number of one or two digits
     * (optionally dotted), in English or Hindi, or a citation of the internal spec.
     * A four-digit number is a statute's year ("पदोन्नति नियम 2003") and does not match.
     */
    private const PATTERNS = [
        '/\b(?:rules?|clauses?|paras?|paragraphs?)\s*-?\s*[0-9]{1,2}(?:\.[0-9]+)*(?![0-9])/iu',
        '/(?:नियमों|नियम|कंडिकाओं|कंडिका|परिपत्र)\s*-?\s*[0-9०-९]{1,2}(?:\.[0-9०-९]+)*(?![0-9०-९])/u',
        '/coder\s+instruction/iu',
        '/कोडर/u',
    ];

    /**
     * Genuine references that match a pattern and are kept on purpose, as
     * "relative path" => [exact matched text, ...].
     *
     * The Karyawahi Vivran is CGPSC's own official format: its paragraphs 13 and
     * 15 cite its own paragraph 12 ("कंडिका-12 (अ)"), a cross-reference inside
     * the document, not a coder rule.
     */
    private const ALLOWED = [
        'resources/views/documents/result/karyavahi.blade.php' => ['कंडिका-12', 'कंडिका 12'],
    ];

    /**
     * Genuine references in lang values, as "file" => [exact matched text, ...].
     *
     * The DPC eligibility undertaking quotes CGPSC's own business document: each
     * officer meets the Recruitment Rule, "especially clauses 8 to 11" — the
     * Recruitment Rule's own eligibility clauses, not a coder rule.
     */
    private const ALLOWED_LANG = [
        'en/dpc.php' => ['clauses 8'],
        'hi/dpc.php' => ['कंडिका 8'],
    ];

    /**
     * @return list<string>
     */
    private function offences(string $text): array
    {
        $found = [];

        foreach (self::PATTERNS as $pattern) {
            if (preg_match_all($pattern, $text, $matches) > 0) {
                array_push($found, ...$matches[0]);
            }
        }

        return $found;
    }

    /**
     * @param  array<mixed>  $values
     * @return array<string, string>
     */
    private function flatten(array $values, string $prefix = ''): array
    {
        $flat = [];

        foreach ($values as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;

            if (is_array($value)) {
                $flat += $this->flatten($value, $path);
            } elseif (is_string($value)) {
                $flat[$path] = $value;
            }
        }

        return $flat;
    }

    public function test_the_patterns_catch_the_invented_shapes_and_spare_a_statute_year(): void
    {
        foreach (['Pre-submission Verification (Rule 1.1)', 'rule 4.4', '(Coder Instructions rule 2.3).',
            'नियम 4.4 के अनुसार', 'नियम 1.1', 'Rule 3.2', ] as $invented) {
            $this->assertNotSame([], $this->offences($invented), $invented);
        }

        foreach (['छत्तीसगढ़ लोक सेवा पदोन्नति नियम 2003', 'नियम-2003', 'Recruitment Rules, 2024', 'Recruitment Rule conformity'] as $genuine) {
            $this->assertSame([], $this->offences($genuine), $genuine);
        }
    }

    public function test_no_lang_value_cites_an_invented_rule_number(): void
    {
        $files = glob(lang_path('{en,hi}/*.php'), GLOB_BRACE) ?: [];
        $this->assertNotEmpty($files);

        $failures = [];

        foreach ($files as $file) {
            $values = require $file;
            $this->assertIsArray($values, $file);

            foreach ($this->flatten($values) as $key => $value) {
                $name = basename(dirname($file)).'/'.basename($file);
                foreach (array_diff($this->offences($value), self::ALLOWED_LANG[$name] ?? []) as $match) {
                    $failures[] = $name.' ['.$key.']: "'.$match.'"';
                }
            }
        }

        $this->assertSame([], $failures, "Invented rule numbers in lang values:\n".implode("\n", $failures));
    }

    public function test_no_view_shows_an_invented_rule_number(): void
    {
        $failures = [];

        foreach (File::allFiles(resource_path('views')) as $file) {
            $relative = 'resources/views/'.str_replace('\\', '/', $file->getRelativePathname());
            // Blade comments never reach the page.
            $visible = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $file->getContents());

            foreach ($this->offences($visible) as $match) {
                if (! in_array($match, self::ALLOWED[$relative] ?? [], true)) {
                    $failures[] = $relative.': "'.$match.'"';
                }
            }
        }

        $this->assertSame([], $failures, "Invented rule numbers in views:\n".implode("\n", $failures));
    }

    public function test_the_maintenance_screen_labels_cite_no_rule_number(): void
    {
        $labels = array_merge(
            array_values(UatCleanupPlan::CLEAN),
            array_values(UatCleanupPlan::PARTIAL),
            array_values(UatCleanupPlan::PRESERVE),
            array_values(DpcDataPurgePlan::TABLES),
        );

        $failures = [];

        foreach ($labels as $label) {
            if ($this->offences($label) !== []) {
                $failures[] = $label;
            }
        }

        $this->assertSame([], $failures);
    }

    public function test_the_previous_dpc_and_sealed_cover_screens_render_without_one_in_both_languages(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(LookupMasterSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole(Role::Admin->value);

        foreach (['en', 'hi'] as $locale) {
            foreach ([route('previous-dpcs.index'), route('admin.sealed-cover-reasons.index')] as $url) {
                $html = $this->actingAs($admin)->withSession(['locale' => $locale])->get($url)->assertOk()->getContent();
                $this->assertSame([], $this->offences(strip_tags((string) $html)), $locale.' '.$url);
            }
        }
    }

    /**
     * The department's own Government Order number is data: even one that reads
     * like a rule citation is shown exactly as entered.
     */
    public function test_a_pre_dpc_government_order_number_entered_by_the_department_still_shows(): void
    {
        config(['dpc.pre_dpc_submission.with_vacancy' => false]);
        $this->seed(RolesAndPermissionsSeeder::class);

        $department = Department::query()->create(['code' => 'HE', 'name' => 'Higher Education Department', 'status' => 'active']);
        $ao = User::factory()->assignedTo($department, Role::AuthorizedOfficer)->create();
        User::factory()->assignedTo($department, Role::AdministrativeHead)->create();

        $feederScale = PayScale::query()->create(['code' => 'L10', 'label' => 'Level-10', 'minimum_pay' => 56100, 'status' => MasterStatus::Active->value]);
        $scale = PayScale::query()->create(['code' => 'L12', 'label' => 'Level-12', 'minimum_pay' => 78800, 'status' => MasterStatus::Active->value]);

        $from = DepartmentPost::query()->create([
            'department_id' => $department->id, 'name' => 'Under Secretary', 'class_level' => 'I',
            'pay_scale_id' => $feederScale->id, 'promotion_duration_years' => 5, 'retirement_age' => 62,
            'status' => MasterStatus::Active->value,
        ]);
        $to = DepartmentPost::query()->create([
            'department_id' => $department->id, 'name' => 'Deputy Secretary', 'class_level' => 'I',
            'pay_scale_id' => $scale->id, 'status' => MasterStatus::Active->value,
        ]);

        $order = 'F 1-2/2026/HE (Rule 4.4)';

        $this->storePreDpc($ao, [
            'declaration' => '1',
            'dpc_year' => 2026,
            'promotion_to_post_id' => $to->id,
            'direct_recruitment_pct' => 0,
            'promotion_recruitment_pct' => 100,
            'promotion_sources' => [[
                'promotion_from_post_id' => $from->id,
                'promotion_percentage' => 100,
                'min_experience_years' => 5,
                'experience_unit' => 'years',
                'qualification_ids' => $this->qualificationIds(),
            ]],
            'government_order_number' => $order,
            'effective_from' => '2026-01-01',
        ])->assertSessionHasNoErrors();

        $proposal = PreDpcProposal::query()->latest('id')->firstOrFail();
        $this->assertSame($order, $proposal->government_order_number);

        // Read by the Department Admin preparing it: not by the AO before it is sent (2026-12-15).
        $this->actingAs($this->departmentAdminOf((int) $proposal->department_id))->get(route('pre-dpc.show', $proposal))
            ->assertOk()
            ->assertSee($order);
        $this->actingAs($ao)->get(route('pre-dpc.show', $proposal))->assertForbidden();
    }
}
