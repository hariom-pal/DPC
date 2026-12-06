<?php

declare(strict_types=1);

namespace Tests\Feature\Eligibility;

use App\Domain\Dpc\Models\DpcEvaluationRow;
use App\Domain\Dpc\Models\DpcProposal;
use App\Domain\Eligibility\Services\CandidateGateService;
use App\Domain\Eligibility\ValueObjects\OfficerRecord;
use App\Domain\Master\Enums\ExperienceUnit;
use App\Domain\Master\Models\RecruitmentRuleSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * CGPSC, 2026-12-06: Promotion Duration is no longer a condition of promotion. Only
 * the Recruitment Rule's experience (min_experience_years / min_experience_unit) is
 * checked — never merged with, or replaced by, a recorded Promotion Duration.
 */
class PromotionDurationRemovedTest extends TestCase
{
    use RefreshDatabase;

    private function record(int $servedYears, int $ruleExperienceYears, ?int $historicalDuration): OfficerRecord
    {
        $proposal = new DpcProposal;
        $proposal->forceFill(['proposal_date' => Carbon::parse('2026-06-01'), 'promotion_duration_years' => $historicalDuration, 'dpc_year' => 2026]);

        $row = new DpcEvaluationRow;
        $row->forceFill(['sn' => 1, 'name' => 'A', 'date_of_posting_on_promotion_from_post' => Carbon::parse('2026-06-01')->subYears($servedYears)]);
        $row->setRelation('proposal', $proposal);
        $row->setRelation('reservationCategory', null);
        $row->setRelation('sealedCoverReason', null);
        foreach (['crGrades', 'loyaltyFlags', 'propertyFlags', 'recordGaps'] as $relation) {
            $row->setRelation($relation, collect());
        }

        $source = new RecruitmentRuleSource;
        $source->forceFill(['min_experience_years' => $ruleExperienceYears, 'min_experience_unit' => ExperienceUnit::Years->value]);
        $source->setRelation('qualifications', collect());

        return OfficerRecord::fromEvaluationRow($row, $source);
    }

    public function test_a_recorded_promotion_duration_refuses_nobody(): void
    {
        // Seven years recorded on an older proposal, five served, the rule asks three.
        $failures = app(CandidateGateService::class)->recruitmentRuleFailures($this->record(5, 3, 7), enforceQualification: false);

        $this->assertSame([], $failures);
        $this->assertFalse(property_exists(OfficerRecord::class, 'requiredPromotionDurationMonths'), 'No longer carried at all.');
    }

    public function test_the_recruitment_rule_experience_still_refuses_as_before(): void
    {
        $failures = app(CandidateGateService::class)->recruitmentRuleFailures($this->record(2, 3, null), enforceQualification: false);

        $this->assertCount(1, $failures);
        $this->assertStringContainsString('Promotion experience not completed: 3 year(s) required on the Promotion From Post, 2 year(s) served.', $failures[0]);
    }

    public function test_the_experience_is_not_replaced_by_a_recorded_duration(): void
    {
        // Duration 1 recorded, rule asks 3, two served: the rule decides.
        $this->assertNotSame([], app(CandidateGateService::class)->recruitmentRuleFailures($this->record(2, 3, 1), enforceQualification: false));
    }
}
