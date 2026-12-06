<?php

declare(strict_types=1);

/*
 | Display labels of the application's enums, keyed enums.<enum>.<case value>.
 | Read through App\Support\EnumLabel.
 */

return [
    'role' => [
        'admin' => 'CGPSC प्रशासक',
        'authorized_officer' => 'प्राधिकृत अधिकारी',
        'administrative_head' => 'प्रशासकीय प्रमुख',
        'chairman' => 'अध्यक्ष, CGPSC',
        'member' => 'सदस्य, CGPSC',
        'individual' => 'विचाराधीन व्यक्ति',
        'promotion_candidate' => 'पदोन्नति अभ्यर्थी',
        'cgpsc_staff' => 'CGPSC कर्मचारी',
        'department_admin' => 'विभागीय एडमिन',
        'secretary' => 'सचिव, CGPSC',
    ],
    'feature' => [
        'hrms' => 'HRMS',
        'csc_digisign' => 'CSC डिजीसाइन / ई-साइन',
        'sms_gateway' => 'SMS गेटवे',
        'email_gateway' => 'ई-मेल गेटवे',
        's3_storage' => 'S3 ऑब्जेक्ट स्टोरेज',
        'lgd_sync' => 'LGD निर्देशिका सिंक',
        'notifications' => 'सूचनाएँ',
        'uidai_aadhaar_otp' => 'UIDAI आधार OTP',
        'digilocker' => 'डिजीलॉकर पहचान सत्यापन',
    ],
    'department_status' => [
        'unregistered' => 'अपंजीकृत',
        'registered' => 'पंजीकृत',
        'active' => 'सक्रिय',
    ],
    'circulation_document_type' => [
        'circulation_note' => 'परिभ्रमण टीप',
        'revised_promotion_list' => 'संशोधित पदोन्नति सूची',
    ],
    'circulation_decision' => [
        'consented' => 'सहमति दी गई — पदोन्नति आगे बढ़ेगी',
        'returned' => 'अतिरिक्त साक्ष्य हेतु लौटाया गया',
    ],
    'circulation_status' => [
        'draft' => 'प्रारूप',
        'submitted' => 'प्रशासकीय प्रमुख को प्रस्तुत',
        'returned' => 'सुधार हेतु लौटाया गया',
        'approved' => 'अनुमोदित — आयोग को अग्रेषित',
        'consented' => 'आयोग द्वारा सहमति — हस्ताक्षर की प्रतीक्षा',
        'signed' => 'आयोग द्वारा हस्ताक्षरित — पदोन्नतियाँ जारी',
        'cancelled' => 'निरस्त',
    ],
    'circulation_document_status' => [
        'pending' => 'निर्माणाधीन',
        'generated' => 'निर्मित',
        'failed' => 'विफल',
    ],
    'allotment_status' => [
        'pending' => 'लंबित',
        'accepted' => 'स्वीकृत',
        'scheduled' => 'तिथि निर्धारित',
        'superseded' => 'अधिक्रमित',
        'returned' => 'लौटाया गया — नियत तिथि तक पूर्ण नहीं हुई',
        'declined' => 'आवंटिती द्वारा अस्वीकृत',
    ],
    'list_type' => [
        'main' => 'मुख्य सूचि',
        'waiting' => 'अनुपूरक सूचि',
        'none' => 'सूची में नहीं',
    ],
    'remark_code' => [
        'EL' => 'पात्र',
        'NE' => 'अपात्र',
        'SS' => 'सुपर सीट',
        'CIR' => 'CIR',
        'RJ' => 'अस्वीकृत',
        'SCOVER' => 'सीलबंद लिफ़ाफ़ा',
    ],
    'proceeding_document_type' => [
        'proceedings' => 'DPC कार्यवाही',
        'promotion_list' => 'पदोन्नति सूची (मुख्य एवं अनुपूरक)',
    ],
    'dpc_proceeding_status' => [
        'in_proceeding' => 'कार्यवाही प्रचलित',
        'result_approved' => 'परिणाम अनुमोदित',
        'cancelled' => 'निरस्त',
    ],
    'correctable_field' => [
        'tribal_area_service_years' => 'जनजातीय क्षेत्र में सेवा (वर्ष)',
        'cr_grade' => 'CR ग्रेड',
        'loyalty_flag' => 'सत्यनिष्ठा',
        'property_flag' => 'अचल संपत्ति विवरणी',
    ],
    'hold_reason' => [
        'cr_years_missing' => 'आवश्यक वर्षों के गोपनीय प्रतिवेदन (CR) उपलब्ध नहीं',
        'latest_cr_missing' => 'नवीनतम गोपनीय प्रतिवेदन (DPC वर्ष से पूर्व वर्ष का CR) उपलब्ध नहीं — परिभ्रमण DPC',
        'property_missing' => 'अचल संपत्ति विवरणी दर्ज नहीं',
        'manual' => 'आयोग द्वारा रोका गया',
    ],
    'proceeding_document_status' => [
        'pending' => 'निर्माण की प्रतीक्षा',
        'generated' => 'निर्मित',
        'failed' => 'निर्माण विफल',
    ],
    'import_template' => [
        'currently_working_us' => 'वर्तमान में कार्यरत अधिकारी (S16)',
        'final_seniority_list_us' => 'अंतिम वरिष्ठता सूची (S17)',
        'evaluation_chart_us' => 'मूल्यांकन चार्ट (S18)',
    ],
    'import_batch_status' => [
        'pending' => 'अपलोड हो रहा है',
        'previewed' => 'पुष्टि की प्रतीक्षा',
        'committed' => 'अंतिम रूप से दर्ज',
        'cancelled' => 'निरस्त',
        'failed' => 'विफल',
    ],
    'experience_unit' => [
        'years' => 'वर्ष',
        'months' => 'माह',
    ],
    'master_status' => [
        'draft' => 'प्रारूप',
        'active' => 'सक्रिय',
        'inactive' => 'निष्क्रिय',
        'archived' => 'संग्रहीत',
    ],
    'experience_unit_singular' => [
        'years' => 'वर्ष',
        'months' => 'माह',
    ],
    'feature_fallback' => [
        'hrms' => 'अधिकारियों के अभिलेख मैन्युअल रूप से दर्ज किए जाते हैं अथवा एक्सेल टेम्पलेट से आयात किए जाते हैं। कोई कार्यप्रवाह प्रभावित नहीं होता।',
        'csc_digisign' => 'गैर-उत्पादन परिवेश में हस्ताक्षर मॉक प्रदाता से होते हैं। उत्पादन परिवेश हस्ताक्षर से इनकार कर व्यावसायिक त्रुटि दर्शाता है — वह कभी मॉक का उपयोग नहीं करता।',
        'sms_gateway' => 'संदेश भेजे जाने के स्थान पर एप्लिकेशन लॉग में लिखे जाते हैं।',
        'email_gateway' => 'मेल हेतु फ्रेमवर्क का कॉन्फ़िगर किया गया, डिलीवरी न करने वाला ड्राइवर उपयोग होता है।',
        's3_storage' => 'हस्ताक्षरित दस्तावेज़ एवं अपलोड की गई आयात फ़ाइलें स्थानीय फ़ाइल सिस्टम डिस्क पर संग्रहीत होती हैं।',
        'lgd_sync' => 'छत्तीसगढ़ के जिलों की पूर्व-संग्रहीत सूची उपयोग होती है।',
        'notifications' => 'कोई कार्यप्रवाह अथवा OTP सूचना नहीं भेजी जाती।',
        'uidai_aadhaar_otp' => 'विभाग पंजीयन में आधार का प्रमाणीकरण मॉक प्रदाता से होता है: कोई कोड नहीं भेजा जाता, और कॉन्फ़िगर किया गया मॉक कोड स्वीकार किया जाता है।',
        'digilocker' => 'अधिकारी की पहचान सिम्युलेटेड डिजीलॉकर से जाँची जाती है (केवल स्थानीय एवं परीक्षण परिवेश में; उत्पादन में अस्वीकृत)।',
    ],
];
