<?php

declare(strict_types=1);

namespace App\Domain\Maintenance;

/**
 * Which tables `dpc:uat-cleanup` empties, which it trims, and which it never touches.
 *
 * Built from the classification `dpc:reset-transactional-data` already maintains, with
 * one difference that is the whole reason this command exists: **user accounts are
 * cleaned too**, except the CGPSC Administrators. Everything else a Department or the
 * Commission needs to start a DPC from nothing — departments, posts, their orders,
 * recruitment rules, every master and the roles themselves — is preserved.
 *
 * A table in the schema that is in none of the three lists is **preserved** and
 * reported: an unknown table is never destroyed by guesswork.
 */
final class UatCleanupPlan
{
    /**
     * Emptied completely. Each entry: table => why.
     *
     * @var array<string, string>
     */
    public const CLEAN = [
        // Import staging.
        'import_rows' => 'Excel import staging rows',
        'import_batches' => 'Excel import batches (and their stored files)',

        // The evaluation chart and its per-year children — employee snapshots.
        'dpc_evaluation_cr_grades' => 'Employee CR grades per year (DPC evaluation chart)',
        'dpc_evaluation_loyalty_flags' => 'Employee loyalty flags per year',
        'dpc_evaluation_property_flags' => 'Employee property-return flags per year',
        'dpc_evaluation_record_gaps' => 'Missing-record justifications and their PDFs',
        'dpc_evaluation_documents' => 'Employee-wise documents: CR, Property File, PH undertaking (and their PDFs)',
        'dpc_evaluation_rows' => 'Employee rows of the evaluation chart',

        // The rest of a DPC proposal.
        'dpc_proposal_verifications' => 'Pre-submission verification confirmations and previous-DPC minutes',
        'dpc_proposal_representations' => 'Representations and complaints about a DPC',
        'vacancy_position_entries' => 'Vacancy Master reason-wise entries (test data)',
        'vacancy_position_working_strengths' => 'Vacancy Master working strengths (test data)',
        'vacancy_position_sanctioned_strengths' => 'Vacancy Master year-wise sanctioned strengths (test data)',
        'vacancy_positions' => 'Vacancy Master positions (test data)',
        'dpc_seniority_entries' => 'Employee seniority-list snapshots',
        'dpc_working_officers' => 'Employee working-officer snapshots (service records)',
        'dpc_vacancies' => 'DPC vacancy breakdowns',
        'dpc_committee_members' => 'DPC committee composition',
        'dpc_proposal_review_reasons' => 'Review DPC reasons cited by proposals',
        'dpc_proposal_revisions' => 'DPC proposal revision history',
        'dpc_karyavahi_requests' => 'The DPC Chairman\'s Karyawahi Vivran (MoM 27-11-2026)',
        'dpc_cir_remarks' => 'The DPC Chairman\'s remarks on CIR candidates (MoM 27-11-2026)',
        'dpc_calculation_results' => 'Eligibility calculation results (recommendations)',
        'dpc_calculation_runs' => 'Eligibility calculation runs',
        'dpc_vacancy_calculations' => 'Recorded vacancy calculations',
        'dpc_circulation_documents' => 'Circulation documents (generated files)',
        'dpc_circulation_items' => 'Circulation decisions',
        'dpc_circulations' => 'Circulations',
        'dpc_document_review_references' => 'Review DPC document references',
        'dpc_review_calculations' => 'Review DPC calculation provenance',
        'dpc_review_links' => 'Review DPC chains',
        'dpc_candidate_calls' => 'Candidates called at sittings',
        'dpc_verification_cycles' => 'Candidate verification cycles',
        'dpc_verification_participants' => 'Candidates in each verification, with their signed submissions',
        'dpc_verification_decisions' => 'Candidates\' section decisions',
        'dpc_grievances' => 'Candidate grievances and the AH\'s decisions',
        'dpc_grievance_corrections' => 'AO corrections opened for grievances',
        'dpc_verification_snapshots' => 'Signed and corrected verification snapshots',
        'dpc_verification_notifications' => 'Candidate verification messages and their delivery',
        'dpc_candidate_reviews' => 'Members\' OK on each candidate at the sitting',
        'dpc_member_remarks' => 'Members\' remarks on each candidate (MoM 27-11-2026)',
        'dpc_administrative_acceptances' => 'The AH\'s Administrative Acceptances (2026-11-30)',
        'dpc_sitting_meetings' => 'Sitting meetings started by the DPC Chairman',
        'dpc_committee_decisions' => 'DPC Chairman\'s Accept / Reject decisions',
        'dpc_stage_reminders' => 'Stage deadline reminders sent',
        'dpc_result_document_signatures' => 'Members\' sign-offs on the result documents (2026-11-25)',
        'dpc_result_documents' => 'Result documents: Karyavahi and sealed covers (2026-11-25)',
        'dpc_proceeding_documents' => 'Proceedings and promotion lists (minutes and decisions)',
        'dpc_promotion_orders' => 'Promotion orders issued on approved results',
        'dpc_sealed_cover_openings' => 'Sealed covers opened by the DPC Chairman',
        'previous_dpc_records' => 'Offline previous DPCs entered by the CGPSC staff',
        'dpc_proceeding_holds' => 'Promotion holds',
        'dpc_proceeding_overrides' => 'Committee corrections at sittings',
        'dpc_proceedings' => 'DPC sittings',
        'dpc_schedules' => 'Sitting schedules',
        'dpc_allotments' => 'DPC allotments to members',
        'proposal_allotments' => 'Pre-DPC / DPC allotments to an AO and an AH',
        'pre_dpc_seniority_lists' => 'Pre-DPC seniority lists (MoM 27-11-2026)',
        'pre_dpc_section_agreements' => 'AO Agrees on Pre-DPC sections (2026-12-16)',
        'pre_dpc_correction_requests' => 'AO requests to correct an accepted Pre-DPC (2026-12-16)',
        'pre_dpc_source_qualifications' => 'Pre-DPC feeder qualifications',
        'pre_dpc_promotion_sources' => 'Pre-DPC feeder posts',
        'dpc_proposals' => 'DPC proposals (cases)',
        'pre_dpc_proposals' => 'Pre-DPC proposals',

        // Cross-cutting records of what happened.
        'workflow_transitions' => 'Workflow ledger (transactions)',
        'activity_timelines' => 'Activity timeline (workflow history)',
        'signature_attempts' => 'eSign attempts (successful and failed)',
        'signatures' => 'Digital signatures (and their stored copies)',
        'audits' => 'Model audit trail of the test period',
        'user_notifications' => 'In-app notifications',
        'user_new_items' => 'NEW badges (Pre-DPC received / DPC returned)',
        'dpc_id_sequences' => 'Issued DPC / Pre-DPC numbers, so numbering restarts',

        // Transient authentication and queue state.
        'department_invitations' => 'Department Admin invitations (one-time links)',
        'security_events' => 'Security log (sign-in, OTP failures, sessions ended)',
        'identity_verifications' => 'Officer identity verifications (DigiLocker, manual)',
        'identity_corrections' => 'Officer identity corrections',
        'assignment_requests' => 'Transfer and additional-charge requests',
        'department_post_changes' => 'Post Mapping requests of the Authorized Officers (2026-11-03)',
        'otp_verifications' => 'OTP records',
        'password_reset_tokens' => 'Password reset tokens',
        'sessions' => 'Database sessions (everybody is logged out)',
        'jobs' => 'Queued jobs',
        'job_batches' => 'Queued job batches',
        'failed_jobs' => 'Failed jobs',
        'cache' => 'Database cache entries',
        'cache_locks' => 'Database cache locks',
    ];

    /**
     * Trimmed: only rows belonging to accounts that are not CGPSC Administrators are
     * removed. Each entry: table => why.
     *
     * @var array<string, string>
     */
    public const PARTIAL = [
        'users' => 'Every account except the CGPSC Administrators',
        'model_has_roles' => 'Role assignments of the deleted accounts',
        'model_has_permissions' => 'Direct permissions of the deleted accounts',
        'user_department_assignments' => 'Department postings of the deleted accounts',
    ];

    /**
     * Never touched. Each entry: table => why.
     *
     * @var array<string, string>
     */
    public const PRESERVE = [
        'roles' => 'Role definitions',
        'permissions' => 'Permission definitions',
        'role_has_permissions' => 'Role-permission grants',
        'departments' => 'Departments',
        'department_posts' => 'Posts (Department Post Mapping)',
        'department_post_orders' => 'Government orders behind each post mapping',
        'record_reasons' => 'Missing-record reasons master',
        'ph_types' => 'PH Type master',
        'message_templates' => 'SMS and e-mail templates kept by the Administrator',
        'notification_gateways' => 'E-mail (SMTP) and SMS gateway settings kept by the Administrator',
        'sms_default_dlt_ids' => 'DLT Content Template IDs of the System default SMS texts',
        'sealed_cover_reasons' => 'Sealed Cover reasons master',
        'integrity_options' => 'Integrity (सत्यनिष्ठा) options master, Fit/Unfit',
        'proceeding_instructions' => 'Generate Proceeding instructions master (MoM 27-11-2026)',
        'workflow_stage_timelines' => 'Stage timelines and reminders set by the Administrator',
        'pay_scales' => 'Pay scale master',
        'service_classes' => 'Service class master',
        'designations' => 'Designation master',
        'districts' => 'District master',
        'qualifications' => 'Qualification master',
        'reservation_categories' => 'Reservation category master',
        'reservation_policies' => 'Reservation policy master',
        'reservation_rosters' => 'Reservation roster master',
        'reservation_roster_points' => 'Reservation roster points',
        'committee_configurations' => 'Committee configuration',
        'cr_grade_values' => 'Eligible CR Grades',
        'promotion_cr_rules' => 'Promotion rules (CR, Integrity, Property) per class',
        'promotion_cr_rule_years' => 'Year-wise requirements of the promotion rules',
        'cgpsc_chairmen' => 'CGPSC Chairman record (required to compose any committee)',
        'recruitment_rules' => 'Recruitment rules',
        'recruitment_rule_sources' => 'Recruitment rule feeder posts',
        'rr_source_qualifications' => 'Recruitment rule feeder qualifications',
        'review_reasons' => 'Review reason master',
        'vacancy_types' => 'Vacancy type master',
        'dpc_types' => 'DPC type master',
        'portal_notices' => 'Portal notices',
        'employees' => 'Employee database (kept for future reference)',
        'migrations' => 'Migration history',
    ];

    /**
     * Columns that point at stored files: table => list of [disk column or `config:` key, path column].
     * Tables in CLEAN are where files are collected for deletion; every table here is
     * consulted afterwards, so a file still referenced by any remaining row is kept.
     *
     * @var array<string, list<array{0: string, 1: string}>>
     */
    public const FILE_REFERENCES = [
        'dpc_circulation_documents' => [['disk', 'path']],
        'dpc_evaluation_record_gaps' => [['disk', 'path']],
        'dpc_evaluation_documents' => [['disk', 'path']],
        'dpc_proceeding_documents' => [['disk', 'path']],
        'dpc_result_documents' => [['disk', 'path'], ['disk', 'final_path']],
        'dpc_administrative_acceptances' => [['disk', 'path']],
        'pre_dpc_seniority_lists' => [['disk', 'path']],
        'dpc_promotion_orders' => [['disk', 'path']],
        'dpc_sealed_cover_openings' => [['disk', 'path']],
        'previous_dpc_records' => [['minutes_disk', 'minutes_path'], ['seniority_list_disk', 'seniority_list_path'], ['working_officers_disk', 'working_officers_path']],
        'dpc_proposal_verifications' => [['disk', 'path']],
        'dpc_proposal_representations' => [['disk', 'path']],
        'identity_verifications' => [['document_disk', 'document_path']],
        'identity_corrections' => [['document_disk', 'document_path']],
        'assignment_requests' => [['document_disk', 'document_path']],
        'vacancy_position_entries' => [['disk', 'path']],
        'vacancy_position_working_strengths' => [['disk', 'path']],
        'vacancy_position_sanctioned_strengths' => [['disk', 'path']],
        'signatures' => [['signed_disk', 'signed_path']],
        'import_batches' => [['config:dpc.imports.disk', 'stored_path'], ['config:dpc.imports.disk', 'error_report_path']],
        'department_post_orders' => [['disk', 'path']],
        'recruitment_rules' => [['go_document_disk', 'go_document_path']],
    ];

    /**
     * @return 'clean'|'partial'|'preserve'|'unknown'
     */
    public static function classify(string $table): string
    {
        return match (true) {
            array_key_exists($table, self::CLEAN) => 'clean',
            array_key_exists($table, self::PARTIAL) => 'partial',
            array_key_exists($table, self::PRESERVE) => 'preserve',
            default => 'unknown',
        };
    }

    public static function reason(string $table): string
    {
        return self::CLEAN[$table] ?? self::PARTIAL[$table] ?? self::PRESERVE[$table] ?? 'Not classified — preserved';
    }
}
