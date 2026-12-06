<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Authentication\Models\User;
use App\Domain\Department\Models\Department;
use App\Domain\Shared\Models\ActivityTimeline;
use App\Domain\UserManagement\Services\DepartmentAssignmentService;
use App\Enums\Role;
use App\Support\EnumLabel;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Hindi on screen, one language in the record (CGPSC correction list, item 3,
 * 2026-12-06): an enum's label follows the officer's language, but what is stored —
 * a timeline entry, a signed statement — is the canonical English, so the history
 * reads the same whichever language the officer was using.
 */
class CanonicalEnglishRecordsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_label_is_hindi_on_screen_and_english_when_recorded(): void
    {
        app()->setLocale('hi');

        $this->assertSame('प्रशासकीय प्रमुख', Role::AdministrativeHead->label());
        $this->assertSame('Administrative Head', EnumLabel::english(Role::AdministrativeHead));
        $this->assertSame('hi', app()->getLocale(), 'The officer\'s language is left as it was.');
    }

    public function test_a_timeline_entry_written_by_a_hindi_user_is_stored_in_english(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $alpha = Department::query()->create(['code' => 'ALPHA', 'name' => 'Alpha Department', 'status' => 'registered']);
        $beta = Department::query()->create(['code' => 'BETA', 'name' => 'Beta Department', 'status' => 'registered']);
        $officer = User::factory()->assignedTo($alpha, Role::AuthorizedOfficer)->create();

        app()->setLocale('hi');
        app(DepartmentAssignmentService::class)->addAdditionalCharge($officer, $beta, Role::AdministrativeHead, Carbon::today(), null, null);

        $entry = ActivityTimeline::query()->where('event', 'user.additional_charge_started')->sole();
        $this->assertStringContainsString('as Administrative Head', (string) $entry->description);
        $this->assertStringNotContainsString('प्रशासकीय प्रमुख', (string) $entry->description);
    }

    public function test_the_last_two_english_only_messages_have_hindi(): void
    {
        foreach (['messages.errors.nothing_to_calculate', 'messages.errors.result_not_approved'] as $key) {
            $english = __($key, [], 'en');
            $hindi = __($key, [], 'hi');

            $this->assertNotSame($key, $english);
            $this->assertNotSame($key, $hindi);
            $this->assertNotSame($english, $hindi, $key);
            $this->assertMatchesRegularExpression('/\p{Devanagari}/u', $hindi, $key);
        }
    }
}
