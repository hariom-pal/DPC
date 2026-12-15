<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Pre-DPC Proposal screens — हिन्दी
|--------------------------------------------------------------------------
|
| Change item 7: the application is bilingual, and every user-visible string is
| served from here when the active locale is Hindi.
|
| The key structure mirrors `lang/en/predpc.php` exactly. A key absent from this
| file falls back to the English string, which is Laravel's own behaviour and is
| better than showing a raw key on a government screen.
|
*/

return [
    // MoM of 27 November 2026, point 1.
    'seniority' => [
        'heading' => 'वरिष्ठता सूचियाँ',
        'help' => 'जिस पद पर पदोन्नति होनी है उसकी, तथा जिस प्रत्येक पद से पदोन्नति होनी है उसकी वरिष्ठता सूची (PDF, अधिकतम 10 MB)। प्रस्तुत करने से पहले सभी अनिवार्य हैं। अभ्यर्थी इन्हें अपने लॉगिन में देखते हैं।',
        'list' => 'सूची',
        'post' => 'पद',
        'file' => 'फ़ाइल',
        'kind_to' => 'जिस पद पर पदोन्नति',
        'kind_from' => 'जिस पद से पदोन्नति',
        'not_uploaded' => 'अपलोड नहीं',
        'upload' => 'अपलोड करें',
        'replace' => 'बदलें',
        'no_posts' => 'पहले पदोन्नति-पश्चात पद और पदोन्नति-पूर्व पद चुनें।',
        'file_required' => 'वरिष्ठता सूची (PDF) चुनें।',
        'uploaded' => ':post की वरिष्ठता सूची अपलोड हो गई।',
        'missing_to' => 'प्रस्तुत करने से पहले जिस पद पर पदोन्नति होनी है (:post), उसकी वरिष्ठता सूची अपलोड करें।',
        'missing_from' => 'प्रस्तुत करने से पहले जिस पद से पदोन्नति होनी है (:post), उसकी वरिष्ठता सूची अपलोड करें।',
    ],
    'declaration_required' => 'आगे बढ़ने हेतु घोषणा पर टिक करें।',
    // Found before submission rather than when finalizing Vacancy Management (2026-11-03).
    'blockers' => [
        'title' => 'प्रस्तुत करने से पहले इसे ठीक करें — अन्यथा यह Pre-DPC प्रस्तुत नहीं हो सकेगा और इसका Vacancy Management अंतिम नहीं हो सकेगा',
        'to_post' => 'प्रस्तुत करने से पहले पदोन्नति-पश्चात पद चुनें।',
        'from_posts' => 'प्रस्तुत करने से पहले कम से कम एक पदोन्नति-पूर्व पद बताएँ — वह पद या पद जिनसे अधिकारी पदोन्नत होते हैं।',
        'dpc_year' => 'प्रस्तुत करने से पहले डीपीसी वर्ष अनिवार्य है।',
        'no_allotment' => 'पहले AO/AH आवंटन करें।',
        'go_to_allotment' => 'AO / AH आवंटन पर जाएँ',
        'rules' => 'प्रस्तुत करने से पहले अद्यतन विभागीय भर्ती नियम और उसकी प्रकाशन तिथि अनिवार्य हैं।',
        'mapping_not_in_force' => ':post का Department Post Mapping :date (रिक्ति वर्ष :year का पहला दिन) को प्रभावी नहीं है (यह :from से प्रभावी है)। प्राधिकृत अधिकारी Department Posts में मैपिंग संपादित कर प्रभावी तिथि :date या उससे पहले की करें।',
    ],
    'summary' => [
        'title_edit' => 'प्री-डीपीसी प्रस्ताव संपादित करें',
        'title_new' => 'नया प्री-डीपीसी प्रस्ताव',
        'number' => 'प्री-डीपीसी क्रमांक',
    ],
    'form' => [
        'to_post_locked_hint' => 'स्थिर: प्री-डीपीसी भेजी जा चुकी है, यह संशोधन है, या "जिस पद पर पदोन्नति" की वरिष्ठता सूची अथवा रिक्ति प्रबंधन के आँकड़े सहेजे जा चुके हैं।',
        '1_the_promotion_exercise' => '1. पदोन्नति प्रक्रिया',
        '2_taken_from_the_posts' => '2. पदों से प्राप्त',
        '2_terms_this_exercise_sanctions' => '2. इस प्रक्रिया द्वारा स्वीकृत शर्तें',
        '3_promotion_from_posts' => '3. पदोन्नति-पूर्व पद',
        '4_government_order' => '4. अद्यतन विभागीय भर्ती नियम',
        'publish_date' => 'प्रभावी तिथि',
        'effective_on_rule' => 'सदैव डीपीसी वर्ष की 1 जनवरी।',
        'rules_document' => 'अद्यतन विभागीय भर्ती नियम (PDF)',
        'rules_document_hint' => 'PDF, अधिकतम 10 MB।',
        'rules_document_current' => 'अपलोड किया गया:',
        'rules_document_title' => 'अद्यतन भर्ती नियम का शीर्षक',
        'rules_document_title_hint' => 'PDF अपलोड होने पर अनिवार्य।',
        'seniority_form_hint' => 'PDF, अधिकतम 10 MB। इस पद तथा प्रत्येक पदोन्नति-पूर्व पद हेतु प्री-डीपीसी प्रस्तुत करने से पहले अनिवार्य; अभ्यर्थी इन्हें अपने लॉगिन में देखते हैं।',
        'rules_document_title_required' => 'प्रस्तुत करने से पहले अद्यतन भर्ती नियम PDF का शीर्षक दें।',
        'all_fields_required' => '* चिह्नित प्रत्येक फ़ील्ड आवश्यक है।',
        'share_total_ok' => 'फीडर पदों का अंश पदोन्नति कोटे का पूर्ण 100% है।',
        'share_total_short' => 'फीडर पदों का अंश :total% है। यह ठीक 100% होना चाहिए — :short% शेष है, अतः प्रस्ताव सहेजा नहीं जा सकता।',
        'share_total_over' => 'फीडर पदों का अंश :total% है, जो पदोन्नति कोटे से :over% अधिक है। यह ठीक 100% होना चाहिए।',
        'add_source' => 'पदोन्नति-पूर्व पद जोड़ें',
        'attributes_unavailable' => 'लोड नहीं हो सका — आदेश सहेजते समय पद से ही लिया जाएगा',
        'back_to_list' => 'सूची पर वापस',
        'both_are_required_before_the_proposal_can_be_sub' => 'प्रस्ताव को अनुमोदन हेतु प्रस्तुत करने से पूर्व दोनों आवश्यक हैं।',
        'derived_hint' => 'ऊपर दोनों पद चुनें और ये स्वयं भर जाएँगे। वेतनमान एवं वर्ग <strong>पदोन्नति-पश्चात</strong> पद से आते हैं — पदोन्नति किसी पद <em>में</em> होती है, उसी पद के वेतनमान पर — तथा पदोन्नति अवधि <strong>पदोन्नति-पूर्व</strong> पद से आती है, जो वह अर्हकारी सेवा है जो अधिकारी के पास उस पद पर पहले से होनी चाहिए।',
        'direct_recruitment_label' => '<label class="form-label" for="direct_recruitment_pct">सीधी भर्ती % <span class="text-danger">*</span></label>',
        'dpc_year_label' => '<label class="form-label" for="dpc_year">डी.पी.सी. वर्ष <span class="text-danger">*</span></label>',
        'experience_unit' => 'अनुभव इकाई',
        'experience_unit_label' => '<label class="form-label" for="experience_unit">इकाई <span class="text-danger">*</span></label>',
        'cr_channel_count' => 'सीआर चैनल में अधिकारियों की कुल संख्या',
        'cr_channel_options' => [
            1 => '1 — अधिकारी 1',
            2 => '2 — अधिकारी 1, अधिकारी 2',
            3 => '3 — अधिकारी 1, अधिकारी 2, अधिकारी 3',
        ],
        'government_order_number' => 'प्रचलित भर्ती नियम का क्रमांक',
        'hint_from_post' => 'वह पद जिससे अधिकारियों की पदोन्नति <strong>होती है</strong>।',
        'hint_shares_total' => 'दोनों का योग ठीक 100% होना चाहिए।',
        'hint_to_post' => 'वह पद जिसमें अधिकारियों की पदोन्नति <strong>की जाती है</strong>।',
        'its_pay_scale_and_class' => 'उसका वेतनमान एवं वर्ग',
        'min_experience' => 'न्यूनतम अनुभव',
        'cr_years' => 'इस डीपीसी हेतु सीआर',
        'qualifying_total' => 'अर्हकारी योग (सीआर अंक)',
        'min_experience_label' => '<label class="form-label" for="min_experience_years">न्यूनतम अनुभव <span class="text-danger">*</span></label>',
        'min_qualification' => 'न्यूनतम अर्हता',
        'qualifications_hint' => 'इस फीडर के लिए स्वीकार्य सभी अर्हताएँ चुनें। यदि कोई निर्धारित नहीं है तो रिक्त छोड़ें।',
        'no_posts_explained' => 'प्री-डी.पी.सी. अधिकारियों की पदोन्नति एक विभागीय पद से दूसरे में करती है, अतः प्रस्ताव तैयार करने से पूर्व दोनों पद विभागीय पद मास्टर में होने चाहिए। इन्हें पंजीकृत करने हेतु सी.जी.पी.एस.सी. प्रशासक से अनुरोध करें।',
        'none_prescribed' => '— कोई निर्धारित नहीं —',
        'not_entered_read_from_the_department_post_master' => 'प्रविष्ट नहीं — विभागीय पद मास्टर से प्राप्त',
        'out_of' => 'से',
        'post_not_live' => 'इस विभाग का प्रचलित पद नहीं है',
        'promotion_from_post' => 'पदोन्नति-पूर्व पद',
        'promotion_from_post_label' => '<label class="form-label" for="promotion_from_post_id">पदोन्नति-पूर्व पद <span class="text-danger">*</span></label>',
        'promotion_label' => '<label class="form-label" for="promotion_recruitment_pct">पदोन्नति % <span class="text-danger">*</span></label>',
        'promotion_to_post_label' => '<label class="form-label" for="promotion_to_post_id">पदोन्नति-पश्चात पद <span class="text-danger">*</span></label>',
        'remove_source' => 'यह पदोन्नति-पूर्व पद हटाएँ',
        'save_draft' => 'प्रारूप सहेजें',
        'select_a_post_first' => 'पहले एक पद चुनें',
        'share' => 'अंश',
        'sources_lead' => 'वे पद जिनसे अधिकारियों की पदोन्नति होती है। एक पदोन्नति कई पदों से हो सकती है।',
        'sources_share_note' => 'प्रत्येक पद के सामने उसकी अपनी विभागीय पद मैपिंग में अभिलिखित वेतनमान एवं वर्ग दिखाया जाता है — पदोन्नति पात्रता उसी के आधार पर निर्धारित होती है। सभी अंशों का योग पदोन्नति कोटे के ठीक 100% होना चाहिए।',
        'title_edit' => 'प्री-डी.पी.सी. संपादन',
        'title_new' => 'नवीन प्री-डी.पी.सी.',
        'to_post_attributes' => 'वेतनमान: :scale · वर्ग: :class',
        'your_department_has_no_posts_registered_yet' => 'आपके विभाग का कोई पद अभी पंजीकृत नहीं है।',
    ],
    'index' => [
        'exercise' => 'प्रक्रिया',
        'pre_dpc_no' => 'पूर्व-डी.पी.सी. क्र.',
        'promotion_from_post' => 'पदोन्नति-पूर्व पद',
        'promotion_to_post' => 'पदोन्नति-पश्चात पद',
        'pre_dpc_proposals' => 'पूर्व-डी.पी.सी. प्रस्ताव',
    ],
    'show' => [
        'active_for_this_exercise' => 'इस प्रक्रिया हेतु प्रभावशील',
        'amend_new_version' => 'संशोधन (नया संस्करण)',
        'amends' => 'संशोधित करता है',
        'approve_amp_sign' => 'अनुमोदित करें एवं हस्ताक्षर करें',
        'approve_and_digitally_sign_this_proposal' => 'इस प्रस्ताव को अनुमोदित कर डिजिटल हस्ताक्षर करें?',
        'approved_by' => ':at को :actor द्वारा (हस्ताक्षर #:id)',
        'class_of_promotion_post' => 'पदोन्नति वाले पद का वर्ग',
        'pay_scale_of_promotion_post' => 'पदोन्नति वाले पद का वेतनमान',
        'class_of_feeder_posts' => 'पदोन्नति स्रोत पद(पदों) का वर्ग',
        'delete_draft' => 'प्रारूप हटाएँ',
        'delete_draft_confirm' => 'क्या यह प्रारूप प्री-डीपीसी हटाना है? यह सूची से हट जाएगा किंतु अभिलेख में सुरक्षित रहेगा; केवल प्रारूप ही हटाया जा सकता है।',
        'draft_deleted' => 'प्रारूप :number हटा दिया गया।',
        'government_order_no' => 'प्रचलित भर्ती नियम का क्रमांक',
        'publish_date' => 'प्रभावी तिथि',
        'minimum_experience' => 'न्यूनतम अनुभव',
        'no_actions_available_in_this_state' => 'इस स्थिति में कोई कार्रवाई उपलब्ध नहीं है।',
        'no_sources_recorded' => 'अभी तक कोई पदोन्नति-पूर्व पद अभिलिखित नहीं किया गया है।',
        'pay_scale_of_feeder_posts' => 'पदोन्नति स्रोत पद(पदों) का वेतनमान',
        'promotion_from_posts' => 'पदोन्नति-पूर्व पद',
        'promotion_from_posts_lead' => 'नीचे प्रत्येक पद का अपना वेतनमान एवं वर्ग दर्शाया गया है, क्योंकि पदोन्नति पात्रता अधिकारी के वर्तमान पद के आधार पर निर्धारित होती है।',
        'recruitment_split' => 'भर्ती विभाजन',
        'sanctioned_terms' => 'स्वीकृत शर्तें',
        'split_value' => 'सीधी भर्ती :direct% / पदोन्नति :promotion%',
        'version_of_parent' => '(संस्करण :number)',
    ],
    'validation' => [
        'to_post_locked' => 'पदोन्नति-पश्चात पद अब नहीं बदला जा सकता: प्री-डीपीसी भेजे जाने, संशोधन होने, या "जिस पद पर पदोन्नति" की वरिष्ठता सूची अथवा रिक्ति प्रबंधन के आँकड़े सहेजे जाने के बाद यह स्थिर हो जाता है।',
        'only_a_draft_can_be_deleted' => 'केवल प्रारूप प्री-डीपीसी ही हटाया जा सकता है। इसके स्थान पर निरस्त करें — प्रस्तुत प्रस्ताव अभिलेख में बना रहता है।',
        'qualification_required' => 'इस फीडर हेतु स्वीकार्य कम से कम एक अर्हता चुनें।',
        'year_before_earliest' => 'पदोन्नति में आरक्षण 2019 से समाप्त: :year से पूर्व के वर्ष की DPC इस सॉफ़्टवेयर में नहीं ली जाती।',
        'feeder_not_below_post' => ':from से :to पर पदोन्नति संभव नहीं है। पदोन्नति निम्न श्रेणी से उच्च श्रेणी की ओर ही होती है। :reason',
        'na_stands_alone' => '"NA" का अर्थ है कोई योग्यता आवश्यक नहीं, इसलिए इसे किसी अन्य योग्यता के साथ नहीं चुना जा सकता।',
        'pay_scale_not_mapped' => ':post पर कोई वेतनमान मैप नहीं है। पहले पद मैपिंग में वेतनमान मैप करें।',
        'pay_scale_no_entry_pay' => 'वेतनमान मास्टर में :scale का प्रारंभिक वेतन दर्ज नहीं है।',
        'pay_scale_not_higher' => 'पदोन्नति केवल उच्च वेतनमान में ही होती है: :from (:from_scale) से :to (:to_scale) पर पदोन्नति संभव नहीं है।',
    ],
    'pending' => [
        'title' => 'प्री-डीपीसी एवं रिक्ति प्रबंधन — आपके पास लंबित',
        'lead' => 'प्री-डीपीसी और उसका रिक्ति प्रबंधन अभिलेख एक ही ई-साइन से साथ में प्रशासकीय प्रमुख को जाते हैं, और साथ में स्वीकृत या वापस होते हैं।',
        'ao_prepare' => 'प्री-डीपीसी और उसका रिक्ति प्रबंधन अभिलेख तैयार करें, फिर दोनों एक ई-साइन से सबमिट करें।',
        // व्यावसायिक निर्णय, 2026-12-08।
        'da_prepare' => 'प्री-डीपीसी (हर डीपीसी हेतु सीआर संख्या सहित) और रिक्ति प्रबंधन अभिलेख तैयार करें, फिर एक ई-साइन से AO को भेजें।',
        'da_returned' => 'AO ने रिक्ति प्रबंधन अभिलेख सहित वापस भेजा: सुधार कर दोनों पुनः भेजें। टिप्पणी: :remarks',
        'ao_accept' => 'प्री-डीपीसी और उसका रिक्ति प्रबंधन अभिलेख साथ में स्वीकार करें (एक ई-साइन), या विभाग प्रशासक को वापस भेजें।',
        'ao_send_back_only' => 'पुरानी व्यवस्था में प्रस्तुत: इसे विभाग प्रशासक को वापस भेजें, जो अब प्री-डीपीसी तैयार करते हैं।',
        'vacancy' => 'रिक्ति अभिलेख',
        'vacancy_none' => 'तैयार नहीं',
    ],

    // प्री-डीपीसी में विभागीय एडमिन का क्रम (2026-12-14)।
    'flow' => [
        'saved_vacancy_next' => 'प्री-डीपीसी सहेजी गई। अगला चरण: इसका रिक्ति प्रबंधन — उसके बाद AO/AH आवंटन।',
        'allotted_send_next' => 'AO/AH आवंटित हो गए। अंतिम चरण: अपने ई-साइन से प्री-डीपीसी भेजें।',
    ],

    // प्री-डीपीसी टैब में (व्यावसायिक निर्णय, 2026-12-08)।
    'received' => [
        'title' => 'आपकी स्वीकृति हेतु प्री-डीपीसी प्राप्त हुई',
        'activity' => 'प्री-डीपीसी प्राप्त हुई',
    ],

    'tabs' => [
        'send' => 'प्रस्तुत करें और AO को भेजें',
        'details' => 'प्री-डीपीसी विवरण',
        'vacancy' => 'रिक्ति प्रबंधन',
        'allotment' => 'AO / AH आवंटन',
        'allotted' => 'आवंटित',
        'not_allotted' => 'लंबित',
        'vacancy_complete' => 'पूर्ण',
        'vacancy_pending' => 'लंबित',
    ],

    'workflow' => [
        'no_ao' => 'प्री-डीपीसी भेजने से पहले प्राधिकृत अधिकारी आवंटित करें।',
        'send_back_only' => 'यह प्री-डीपीसी विभाग प्रशासक द्वारा प्री-डीपीसी तैयार करने की व्यवस्था से पहले प्राधिकृत अधिकारी ने प्रस्तुत की थी। इसे केवल विभाग प्रशासक को वापस भेजा जा सकता है।',
        'send' => 'प्राधिकृत अधिकारी को भेजें',
        'accept' => 'स्वीकार करें',
        'send_back' => 'विभाग प्रशासक को वापस भेजें',
    ],
];
