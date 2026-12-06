<?php

declare(strict_types=1);

/*
 | Display labels of the application's enums, keyed enums.<enum>.<case value>.
 | Read through App\Support\EnumLabel.
 */

return [
    'role' => [
        'admin' => 'CGPSC Administrator',
        'authorized_officer' => 'Authorized Officer',
        'administrative_head' => 'Administrative Head',
        'chairman' => 'Chairman, CGPSC',
        'member' => 'Member, CGPSC',
        'individual' => 'Individual under Consideration',
        'promotion_candidate' => 'Promotion Candidate',
        'cgpsc_staff' => 'CGPSC Staff',
        'department_admin' => 'Department Admin',
        'secretary' => 'Secretary, CGPSC',
    ],
    'feature' => [
        'hrms' => 'HRMS',
        'csc_digisign' => 'CSC DigiSign / eSign',
        'sms_gateway' => 'SMS Gateway',
        'email_gateway' => 'E-mail Gateway',
        's3_storage' => 'S3 Object Storage',
        'lgd_sync' => 'LGD Directory Sync',
        'notifications' => 'Notifications',
        'uidai_aadhaar_otp' => 'UIDAI Aadhaar OTP',
        'digilocker' => 'DigiLocker identity verification',
    ],
    'department_status' => [
        'unregistered' => 'Unregistered',
        'registered' => 'Registered',
        'active' => 'Active',
    ],
    'circulation_document_type' => [
        'circulation_note' => 'Circulation Note (परिभ्रमण टीप)',
        'revised_promotion_list' => 'Revised Promotion List',
    ],
    'circulation_decision' => [
        'consented' => 'Consented — the promotion proceeds',
        'returned' => 'Returned for further evidence',
    ],
    'circulation_status' => [
        'draft' => 'Draft',
        'submitted' => 'Submitted to Administrative Head',
        'returned' => 'Returned for correction',
        'approved' => 'Approved — forwarded to the Commission',
        'consented' => 'Consented by the Commission — awaiting signature',
        'signed' => 'Signed by the Commission — promotions released',
        'cancelled' => 'Cancelled',
    ],
    'circulation_document_status' => [
        'pending' => 'Generating',
        'generated' => 'Generated',
        'failed' => 'Failed',
    ],
    'allotment_status' => [
        'pending' => 'Pending',
        'accepted' => 'Accepted',
        'scheduled' => 'Scheduled',
        'superseded' => 'Superseded',
        'returned' => 'Returned — not concluded by the due date',
        'declined' => 'Declined by the allottee',
    ],
    'list_type' => [
        'main' => 'Main List (मुख्य सूचि)',
        'waiting' => 'Waiting List (अनुपूरक सूचि)',
        'none' => 'Not Listed',
    ],
    'remark_code' => [
        'EL' => 'Eligible',
        'NE' => 'Not Eligible',
        'SS' => 'Super Seat',
        'CIR' => 'CIR',
        'RJ' => 'Rejected',
        'SCOVER' => 'Sealed Cover',
    ],
    'proceeding_document_type' => [
        'proceedings' => 'DPC Proceedings',
        'promotion_list' => 'Promotion List (Main & Waiting)',
    ],
    'dpc_proceeding_status' => [
        'in_proceeding' => 'In Proceeding',
        'result_approved' => 'Result Approved',
        'cancelled' => 'Cancelled',
    ],
    'correctable_field' => [
        'tribal_area_service_years' => 'Service in Tribal Area (years)',
        'cr_grade' => 'CR Grade',
        'loyalty_flag' => 'Integrity (Loyalty)',
        'property_flag' => 'Immovable Property File',
    ],
    'hold_reason' => [
        'cr_years_missing' => 'CR not available for the required years',
        'latest_cr_missing' => 'Latest CR (year before the DPC year) not available — Circulation DPC',
        'property_missing' => 'Immovable property file not recorded',
        'manual' => 'Held by the Commission',
    ],
    'proceeding_document_status' => [
        'pending' => 'Awaiting Generation',
        'generated' => 'Generated',
        'failed' => 'Generation Failed',
    ],
    'import_template' => [
        'currently_working_us' => 'Currently Working Officers (S16)',
        'final_seniority_list_us' => 'Final Seniority List (S17)',
        'evaluation_chart_us' => 'Evaluation Chart (S18)',
    ],
    'import_batch_status' => [
        'pending' => 'Uploading',
        'previewed' => 'Awaiting Confirmation',
        'committed' => 'Committed',
        'cancelled' => 'Cancelled',
        'failed' => 'Failed',
    ],
    'experience_unit' => [
        'years' => 'Years',
        'months' => 'Months',
    ],
    'master_status' => [
        'draft' => 'Draft',
        'active' => 'Active',
        'inactive' => 'Inactive',
        'archived' => 'Archived',
    ],
    'experience_unit_singular' => [
        'years' => 'Year',
        'months' => 'Month',
    ],
    'feature_fallback' => [
        'hrms' => 'Officer records are entered manually or imported from the Excel templates. No workflow is affected.',
        'csc_digisign' => 'Non-production signs through the mock provider. Production refuses to sign and reports a business error — it never falls back to the mock.',
        'sms_gateway' => 'Messages are written to the application log instead of being sent.',
        'email_gateway' => 'Mail uses the framework\'s configured non-delivering driver.',
        's3_storage' => 'Signed documents and uploaded imports are stored on the local filesystem disk.',
        'lgd_sync' => 'The seeded Chhattisgarh district list is served.',
        'notifications' => 'No workflow or OTP notifications are dispatched.',
        'uidai_aadhaar_otp' => 'Department registration authenticates Aadhaar against the mock provider: no code is sent, and the configured mock code is accepted.',
        'digilocker' => 'Officer identity is checked against the simulated DigiLocker (local and testing only; refused in production).',
    ],
];
