<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Pre-DPC Proposal screens
|--------------------------------------------------------------------------
|
| Change item 7: every user-visible string comes from a language file, and no
| screen carries hardcoded text.
|
| Keys are nested to mirror the screen they serve, so `predpc.form.1_the_promotion_exercise` reads as the
| path to the label rather than as a flat identifier. Strings that appear on more
| than one screen live in `ui.php` instead — shared because they *are* shared,
| not because somebody guessed they might be.
|
|
*/

return [
    // MoM of 27 November 2026, point 1.
    'seniority' => [
        'heading' => 'Seniority lists',
        'help' => 'The seniority list of the post promoted to, and of each post promoted from (PDF, up to 10 MB). All are required before the Pre-DPC is submitted. The candidates read them in their login.',
        'list' => 'List',
        'post' => 'Post',
        'file' => 'File',
        'kind_to' => 'Post promoted to',
        'kind_from' => 'Post promoted from',
        'not_uploaded' => 'Not uploaded',
        'upload' => 'Upload',
        'replace' => 'Replace',
        'no_posts' => 'Choose the Promotion To post and the Promotion From posts first.',
        'file_required' => 'Choose the seniority list (PDF).',
        'uploaded' => 'The seniority list of :post is uploaded.',
        'missing_to' => 'Upload the seniority list of the post promoted to (:post) before submitting.',
        'missing_from' => 'Upload the seniority list of the post promoted from (:post) before submitting.',
    ],
    'declaration_required' => 'Tick the declaration to go on.',
    // Found before submission rather than when finalizing Vacancy Management (2026-11-03).
    'blockers' => [
        'title' => 'Fix this before submitting — the Pre-DPC cannot be submitted, and its Vacancy Management cannot be finalized, otherwise',
        'to_post' => 'Choose the Promotion To Post before submitting.',
        'from_posts' => 'Name at least one Promotion From Post before submitting — the post or posts officers are promoted from.',
        'dpc_year' => 'The DPC Year is required before submitting.',
        'no_allotment' => 'Allot the AO / AH first.',
        'go_to_allotment' => 'Go to AO / AH Allotment',
        'rules' => 'The Adyatan Vibhagiy Bharti Niyam and its Publish Date are required before submitting.',
        'mapping_not_in_force' => 'The Department Post Mapping of :post is not in force on :date, the first day of Vacancy Year :year (it takes effect from :from). The Authorized Officer should edit the mapping under Department Posts and set its Effective From on or before :date.',
    ],
    'summary' => [
        'title_edit' => 'Edit Pre-DPC Proposal',
        'title_new' => 'New Pre-DPC Proposal',
        'number' => 'Pre-DPC No.',
    ],
    'form' => [
        'to_post_locked_hint' => 'Fixed: the Pre-DPC has been sent, is an amendment, or has its "Post promoted to" seniority list or Vacancy Management figures saved.',
        '1_the_promotion_exercise' => '1. The promotion exercise',
        '2_taken_from_the_posts' => '2. Taken from the posts',
        '2_terms_this_exercise_sanctions' => '2. Terms this exercise sanctions',
        '3_promotion_from_posts' => '3. Promotion From Posts',
        '4_government_order' => '4. Adyatan Vibhagiy Bharti Niyam (Updated Departmental Recruitment Rules)',
        'publish_date' => 'Effective On',
        'effective_on_rule' => 'Always 1 January of the DPC year.',
        'rules_document' => 'Adyatan Vibhagiy Bharti Niyam (PDF)',
        'rules_document_hint' => 'PDF, up to 10 MB.',
        'rules_document_current' => 'Uploaded:',
        'rules_document_title' => 'Title of the Updated Recruitment Rules',
        'rules_document_title_hint' => 'Required when the PDF is uploaded.',
        'seniority_form_hint' => 'PDF, up to 10 MB. Required for this post and for each Promotion From Post before the Pre-DPC is submitted; the candidates read them in their login.',
        'rules_document_title_required' => 'Give the title of the Updated Recruitment Rules PDF before submitting.',
        'all_fields_required' => 'Every field marked * is required.',
        'share_total_ok' => 'The feeder shares total 100% of the promotion quota.',
        'share_total_short' => 'The feeder shares total :total%. They must total exactly 100% — :short% is unaccounted for, so the proposal cannot be saved.',
        'share_total_over' => 'The feeder shares total :total%, which is :over% more than the promotion quota. They must total exactly 100%.',
        'add_source' => 'Add Promotion From Post',
        'attributes_unavailable' => 'Could not be loaded — read from the post itself when the order is saved',
        'back_to_list' => 'Back to list',
        'both_are_required_before_the_proposal_can_be_sub' => 'Both are required before the proposal can be submitted for approval.',
        'derived_hint' => 'Choose both posts above and these fill in on their own. The Pay Scale and Class come from the Promotion <strong>To</strong> Post — a promotion is <em>into</em> a post, at that post\'s scale — and the Promotion Duration from the Promotion <strong>From</strong> Post, being the qualifying service an officer must already have on it.',
        'direct_recruitment_label' => '<label class="form-label" for="direct_recruitment_pct">Direct Recruitment % <span class="text-danger">*</span></label>',
        'dpc_year_label' => '<label class="form-label" for="dpc_year">DPC Year <span class="text-danger">*</span></label>',
        'experience_unit' => 'Experience unit',
        'experience_unit_label' => '<label class="form-label" for="experience_unit">Unit <span class="text-danger">*</span></label>',
        'cr_channel_count' => 'Total no. of officers in the CR channel',
        'cr_channel_options' => [
            1 => '1 — Officer 1',
            2 => '2 — Officer 1, Officer 2',
            3 => '3 — Officer 1, Officer 2, Officer 3',
        ],
        'government_order_number' => 'Prevailing Recruitment Rule No.',
        'hint_from_post' => 'The post officers are promoted <strong>out of</strong>.',
        'hint_shares_total' => 'The two must total exactly 100%.',
        'hint_to_post' => 'The post officers are promoted <strong>into</strong>.',
        'its_pay_scale_and_class' => 'Its Pay Scale & Class',
        'min_experience' => 'Minimum experience',
        'cr_years' => 'CRs for this DPC',
        'qualifying_total' => 'Qualifying total (CR marks)',
        'min_experience_label' => '<label class="form-label" for="min_experience_years">Min. Experience <span class="text-danger">*</span></label>',
        'min_qualification' => 'Min. Qualification',
        'qualifications_hint' => 'Select every qualification this feeder accepts. Leave empty if none is prescribed.',
        'no_posts_explained' => 'A Pre-DPC promotes officers from one Department Post into another, so both must exist in the Department Post master before a proposal can be drafted. Ask the CGPSC Administrator to register them.',
        'none_prescribed' => '— None prescribed —',
        'not_entered_read_from_the_department_post_master' => 'Not entered — read from the Department Post master',
        'out_of' => 'out of',
        'post_not_live' => 'Not a live post of this department',
        'promotion_from_post' => 'Promotion From Post',
        'promotion_from_post_label' => '<label class="form-label" for="promotion_from_post_id">Promotion From Post <span class="text-danger">*</span></label>',
        'promotion_label' => '<label class="form-label" for="promotion_recruitment_pct">Promotion % <span class="text-danger">*</span></label>',
        'promotion_to_post_label' => '<label class="form-label" for="promotion_to_post_id">Promotion To Post <span class="text-danger">*</span></label>',
        'remove_source' => 'Remove this Promotion From Post',
        'save_draft' => 'Save draft',
        'select_a_post_first' => 'Select a post first',
        'share' => 'Share',
        'sources_lead' => 'The post or posts officers are promoted from. A promotion may draw on several.',
        'sources_share_note' => 'Each post shows the Pay Scale and Class recorded on its own Department Post Mapping — that is what promotion eligibility is judged on. The shares must total exactly 100% of the promotion quota between them.',
        'title_edit' => 'Edit Pre-DPC',
        'title_new' => 'New Pre-DPC',
        'to_post_attributes' => 'Pay Scale: :scale · Class: :class',
        'your_department_has_no_posts_registered_yet' => 'Your department has no posts registered yet.',
    ],
    'index' => [
        'exercise' => 'Exercise',
        'pre_dpc_no' => 'Pre-DPC No.',
        'promotion_from_post' => 'Promotion From Post',
        'promotion_to_post' => 'Promotion To Post',
        'pre_dpc_proposals' => 'Pre-DPC Proposals',
    ],
    'show' => [
        'active_for_this_exercise' => 'Active for this exercise',
        'amend_new_version' => 'Amend (new version)',
        'amends' => 'Amends',
        'approve_amp_sign' => 'Approve & Sign',
        'approve_and_digitally_sign_this_proposal' => 'Approve and digitally sign this proposal?',
        'approved_by' => 'on :at by :actor (signature #:id)',
        'class_of_promotion_post' => 'Class of the Promotion To Post',
        'pay_scale_of_promotion_post' => 'Pay Scale of the Promotion To Post',
        'class_of_feeder_posts' => 'Class of the Promotion From Post(s)',
        'delete_draft' => 'Delete Draft',
        'delete_draft_confirm' => 'Delete this draft Pre-DPC? It is removed from the list and kept on the record; only a draft can be deleted.',
        'draft_deleted' => 'Draft :number deleted.',
        'government_order_no' => 'Prevailing Recruitment Rule No.',
        'publish_date' => 'Effective On',
        'minimum_experience' => 'Minimum Experience',
        'no_actions_available_in_this_state' => 'No actions available in this state.',
        'no_sources_recorded' => 'No Promotion From Post has been recorded yet.',
        'pay_scale_of_feeder_posts' => 'Pay Scale of the Promotion From Post(s)',
        'promotion_from_posts' => 'Promotion From Posts',
        'promotion_from_posts_lead' => 'Each post below shows its own Pay Scale and Class, because promotion eligibility is judged on the officer’s current post.',
        'recruitment_split' => 'Recruitment Split',
        'sanctioned_terms' => 'Sanctioned Terms',
        'split_value' => 'Direct :direct% / Promotion :promotion%',
        'version_of_parent' => '(version :number)',
    ],
    /* The Pre-DPC form's cross-field rules, which need a sentence rather than a
       field-level message. */
    'validation' => [
        'to_post_locked' => 'The Promotion To Post can no longer be changed: it is fixed once the Pre-DPC has been sent, is an amendment, or has its "Post promoted to" seniority list or Vacancy Management figures saved.',
        'only_a_draft_can_be_deleted' => 'Only a draft Pre-DPC can be deleted. Cancel it instead — a proposal that has been submitted stays on the record.',
        'qualification_required' => 'Choose at least one qualification this feeder accepts.',
        'year_before_earliest' => 'Reservation in promotion ended in 2019: a DPC for a year before :year is not taken in this software.',
        'feeder_not_below_post' => ':from cannot feed :to. A promotion goes from a lower grade to a higher one. :reason',
        'na_stands_alone' => '"NA" means no qualification is required, so it cannot be chosen with another qualification.',
        'pay_scale_not_mapped' => 'No pay scale is mapped to :post. Map it under Post Mapping first.',
        'pay_scale_no_entry_pay' => 'The pay scale :scale has no entry pay in the Pay Scale master.',
        'pay_scale_not_higher' => 'A promotion is only to a higher pay scale: :from (:from_scale) cannot be promoted to :to (:to_scale).',
    ],
    'pending' => [
        'title' => 'Pre-DPC and Vacancy Management — pending with you',
        'lead' => 'The Pre-DPC and its Vacancy Management record go to the Authorized Officer together, under one eSign, and are accepted or sent back together.',
        'ao_prepare' => 'Prepare the Pre-DPC and its Vacancy Management record, then submit both with one eSign.',
        // Business decision of 2026-12-08.
        'da_prepare' => 'Prepare the Pre-DPC (with the CRs each DPC takes) and its Vacancy Management record, then send them to the AO with one eSign.',
        'da_returned' => 'Sent back by the AO with its Vacancy Management record: correct and send both again. Remarks: :remarks',
        'ao_accept' => 'Accept the Pre-DPC and its Vacancy Management record together (one eSign), or send them back to the Department Admin.',
        'ao_send_back_only' => 'Submitted under the earlier flow: send it back to the Department Admin, who now prepares Pre-DPCs.',
        'vacancy' => 'Vacancy record',
        'vacancy_none' => 'Not prepared',
    ],

    // The Department Admin's way through a Pre-DPC (2026-12-14).
    'flow' => [
        'saved_vacancy_next' => 'Pre-DPC saved. Next: its Vacancy Management — then the AO / AH allotment.',
        'allotted_send_next' => 'AO / AH allotted. Last step: send the Pre-DPC with your eSign.',
    ],

    // The Pre-DPC in tabs (business decision, 2026-12-08).
    'received' => [
        'title' => 'Pre-DPC received for your acceptance',
        'activity' => 'Pre-DPC received',
    ],

    'tabs' => [
        'send' => 'Submit and send it to AO',
        'details' => 'Pre-DPC details',
        'vacancy' => 'Vacancy Management',
        'allotment' => 'AO / AH Allotment',
        'allotted' => 'Allotted',
        'not_allotted' => 'Pending',
        'vacancy_complete' => 'Complete',
        'vacancy_pending' => 'Pending',
        'accept' => 'Accept Pre-DPC',
    ],

    'workflow' => [
        'no_ao' => 'Allot the Authorized Officer before sending the Pre-DPC.',
        'send_back_only' => 'This Pre-DPC was submitted by the Authorized Officer before the Department Admin prepared Pre-DPCs. It can only be sent back to the Department Admin.',
        'send' => 'Send to Authorized Officer',
        'accept' => 'Accept',
        'send_back' => 'Send back to Department Admin',
    ],

    // The AO's Accept Pre-DPC tab (business decision, 2026-12-16).
    'correction' => [
        'title' => 'Correction by the Department Admin',
        'lead' => 'If data the Department Admin entered in this Pre-DPC or its Vacancy Management needs correcting, send it back with the reason. The Department Admin then opens a corrected version, sends it to you, and you Agree and Accept it again; the DPC raised from it moves onto the corrected Pre-DPC and is calculated again. Vacancy Management figures are corrected section by section from the Vacancy Management screen (Unlock for correction).',
        'reason' => 'Reason for correction',
        'request' => 'Send to Department Admin for correction',
        'requested_flash' => 'Sent to the Department Admin for correction. The DPC cannot be sent to the Administrative Head until you accept the corrected Pre-DPC.',
        'withdraw' => 'Withdraw correction request',
        'withdrawn_flash' => 'Correction request withdrawn.',
        'open_title' => 'Correction requested by the Authorized Officer',
        'open_by' => 'Requested by :name on :at',
        'open_da_hint' => 'Open a corrected version (Amend), make the correction and send it to the Authorized Officer.',
        'open_ao_hint' => 'Waiting for the Department Admin to send the corrected Pre-DPC.',
        'amendment' => 'Corrected version: :number (:status)',
        'errors' => [
            'not_ao' => 'Only the Authorized Officer allotted to this Pre-DPC can send it back for correction.',
            'not_in_force' => 'Only an accepted Pre-DPC that is in force can be sent back for correction.',
            'already_open' => 'A correction request is already open on this Pre-DPC.',
            'dpc_not_with_ao' => 'A DPC raised from this Pre-DPC is with the Administrative Head, CGPSC or the committee. Take it back first (Recall), then send the Pre-DPC for correction.',
            'reason_required' => 'Give the reason for correction.',
            'none_open' => 'There is no open correction request on this Pre-DPC.',
            'amendment_in_progress' => 'The Department Admin has already opened a corrected version; send it back or accept it instead.',
            'dpc_blocked' => 'Its Pre-DPC is with the Department Admin for correction. Send the DPC to the Administrative Head after you accept the corrected Pre-DPC.',
            'vacancy_revision_open' => 'A Vacancy Management section is unlocked for correction. Send the DPC to the Administrative Head after you approve the corrected section.',
            'feeder_dropped' => 'The corrected Pre-DPC no longer names the Promotion From Post of DPC :dpc. Send it back to the Department Admin.',
        ],
    ],

    'accept' => [
        'lead' => 'Agree to each section separately. Accept with eSign opens once both are agreed. Send Back needs only a reason.',
        'sections' => [
            'details' => 'Pre-DPC Details',
            'vacancy' => 'Vacancy Management',
        ],
        'open_section' => 'Open the section',
        'agree' => 'Agree',
        'agreed' => 'Agreed on :at',
        'pending' => 'Not agreed yet',
        'agree_both_first' => 'Agree to both Pre-DPC Details and Vacancy Management before Accept with eSign.',
        'accept_esign' => 'Accept with eSign',
        'unknown_section' => 'Unknown section.',
        'agreed_flash' => 'Agreed: :section.',
        'resent_note' => 'A new send resets both Agrees: agree again to what is now in front of you.',
        'go' => 'Go to Accept Pre-DPC',
    ],
];
