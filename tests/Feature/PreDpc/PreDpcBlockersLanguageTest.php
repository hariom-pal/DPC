<?php

declare(strict_types=1);

namespace Tests\Feature\PreDpc;

use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\Master\Models\DepartmentPost;
use App\Domain\PreDpc\Services\PreDpcProposalService;
use App\Enums\MasterStatus;
use App\Enums\Role;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Tests\TestCase;

/**
 * What stops a Pre-DPC submission is shown on the screen, so it is in the officer's
 * language (safety audit of 2026-12-06): four blockers were English literals.
 */
class PreDpcBlockersLanguageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_submission_blockers_follow_the_language(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $department = Department::query()->create(['code' => 'HE', 'name' => 'Higher Education', 'status' => 'registered']);
        $ao = User::factory()->assignedTo($department, Role::AuthorizedOfficer)->create();
        $post = DepartmentPost::query()->create(['department_id' => $department->id, 'name' => 'Principal', 'class_level' => 'I', 'status' => MasterStatus::Active->value]);
        $draft = app(PreDpcProposalService::class)->createDraft($department, $ao, ['dpc_year' => 2026, 'promotion_to_post_id' => $post->id]);
        // In memory only: a draft with nothing filled in yet.
        $proposal = $draft->fresh()->forceFill(['promotion_to_post_id' => null, 'dpc_year' => null, 'government_order_number' => null]);

        App::setLocale('en');
        $english = app(PreDpcProposalService::class)->submitBlockers($proposal, withVacancyRecord: false);
        App::setLocale('hi');
        $hindi = app(PreDpcProposalService::class)->submitBlockers($proposal, withVacancyRecord: false);

        $this->assertContains('Choose the Promotion To Post before submitting.', $english, 'The English is unchanged.');
        $this->assertContains('The Adyatan Vibhagiy Bharti Niyam and its Publish Date are required before submitting.', $english);
        $this->assertCount(count($english), $hindi);
        foreach (['predpc.blockers.to_post', 'predpc.blockers.from_posts', 'predpc.blockers.dpc_year', 'predpc.blockers.rules'] as $key) {
            $this->assertContains(__($key, [], 'hi'), $hindi, $key);
            $this->assertNotSame(__($key, [], 'en'), __($key, [], 'hi'), $key.' is translated');
        }
    }
}
