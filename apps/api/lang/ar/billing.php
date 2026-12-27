<?php

declare(strict_types=1);

/*
| نصوص وحدة الفوترة (الباقات والاشتراكات والدفع والفواتير والرسوم المغطّاة).
| المفاتيح: billing.errors.<code>، billing.validation.*، billing.attributes.<field>،
| billing.enums.<enum_snake>.<value> (CONVENTIONS §6.2). المفاتيح نفسها في lang/en/billing.php.
*/

return [
    'errors' => [
        // FEEDBACK_R1 §18.1.
        'plan_contact_only' => 'هذه الباقة بعرض سعر خاص، اطلبوه من صفحة الشركات.',
        // «مساعد بافو» (the enterprise AI assistant).
        'assistant_unavailable' => 'مساعد بافو غير متاح الآن. يمكنكم إرسال طلبكم عبر النموذج.',
        'assistant_turn_limit_reached' => 'بلغت المحادثة حدها الأقصى. أكملوا طلبكم عبر النموذج، فقد عبّأنا فيه ما جمعناه.',
        'plan_required' => 'تحتاج إلى باقة فعّالة أو تصريح مشاركة مغطّاة للانضمام.',
        'purchase_not_available_on_platform' => 'الشراء متاح عبر موقع بافو فقط.',
        'billing_profile_incomplete' => 'أكمل بيانات الفوترة لمنشأتك قبل الشراء.',
        'return_url_not_allowed' => 'عنوان العودة غير مسموح به.',
        'plan_not_available' => 'هذه الباقة غير متاحة.',
        'seats_out_of_range' => 'اختر عدد مستخدمين بين :min و:max.',
        'subscription_downgrade_not_allowed' => 'لا يمكن شراء باقة أقل أثناء سريان باقتك الحالية.',
        'subscription_renewal_too_early' => 'يمكنك التجديد في الأيام الأخيرة من باقتك الحالية.',
        'trial_not_available' => 'الفترة التجريبية غير متاحة لمنشأتك.',
        'coupon_invalid' => 'هذا الرمز غير صالح.',
        'coupon_expired' => 'هذا الرمز غير صالح في هذا الوقت.',
        'coupon_not_applicable' => 'هذا الرمز لا ينطبق على هذا الشراء.',
        'coupon_exhausted' => 'استُنفد هذا الرمز.',
        'invoice_pdf_not_ready' => 'ملف الفاتورة غير جاهز بعد.',
        'sponsorship_not_enabled' => 'خدمة الرسوم المغطّاة غير مفعّلة لمنشأتك.',
        'sponsorship_locked' => 'لا يمكن إجراء هذا التغيير بعد دفع قيمة التصاريح.',
        'sponsorship_payment_required' => 'ادفع أولاً قيمة :count من تصاريح المشاركة المغطّاة.',
        'sponsorship_already_funded' => 'لا يوجد ما يلزم دفعه. انشر المنافسة أو أرسل الدعوات مباشرة.',
        'invalid_webhook' => 'توقيع الإشعار غير صالح.',
        'gateway_error' => 'لم تستجب بوابة الدفع. حاول مرة أخرى.',
        'gateway_not_configured' => 'الدفع الإلكتروني غير متاح حالياً.',
        'einvoicing_not_configured' => 'الفوترة الإلكترونية غير مهيأة حالياً.',
        'credit_note_not_issued' => 'لا يُسجَّل إشعار دائن إلا لفاتورة ضريبية صادرة. هذه الفاتورة لم تصدر بعد (معلّقة أو مرفوضة أو متعثرة).',
        'invitation_cutoff_passed' => 'انتهى وقت دعوة المتنافسين.',
    ],

    'validation' => [
        'phone' => 'أدخل رقم جوال سعودياً صحيحاً، مثل 0501234567.',
        'seats_required' => 'أدخل عدد المستخدمين.',
        'seats_positive' => 'يجب ألا يقل عدد المستخدمين عن 1.',
        'period_invalid' => 'يجب أن تكون النهاية بعد البداية.',
        'reason_required' => 'أدخل السبب.',
        'reference_required' => 'أدخل المرجع.',
        'billing_profile_field_missing' => 'حقل :attribute مطلوب للفوترة.',
        'item_codes' => [
            'invitation_duplicate' => 'هذه المنشأة مدعوّة مسبقاً.',
            'cannot_invite_own_organization' => 'لا يمكنك دعوة منشأتك.',
            'vendor_blocked' => 'هذا المورد محظور.',
            'vendor_not_found' => 'لم يُعثر على هذا المورد.',
            'not_found' => 'لم يُعثر على هذه المنشأة.',
        ],
    ],

    'attributes' => [
        'legal_name_ar' => 'الاسم النظامي بالعربية',
        'cr_number' => 'رقم السجل التجاري',
        'city' => 'المدينة',
        'address_building_number' => 'رقم المبنى',
        'address_street' => 'الشارع',
        'address_district' => 'الحي',
        'address_postal_code' => 'الرمز البريدي',
        'vat_number' => 'الرقم الضريبي',
        'plan_id' => 'الباقة',
        'interval' => 'مدة الاشتراك',
        'seats' => 'عدد المستخدمين',
        'coupon_code' => 'رمز القسيمة',
        'return_url' => 'عنوان العودة',
        'code' => 'الرمز',
        'purpose' => 'الغرض',
        'competition_id' => 'المنافسة',
        'mode' => 'الرسوم المغطّاة',
        'max_passes' => 'الحد الأقصى للتصاريح',
        'intent' => 'الإجراء',
        'invitations' => 'الدعوات',
        'invitations.email' => 'البريد الإلكتروني',
        'invitations.organization_id' => 'المنشأة',
        'invitations.vendor_id' => 'المورد',
        'invitations.name' => 'اسم جهة التواصل',
    ],

    'lines' => [
        'plan' => ':plan — :interval',
        'custom_seats' => ':plan — :seats مستخدمين — :interval',
        'sponsored_pass' => 'تصريح مشاركة مغطّاة — :reference',
    ],

    'gateway' => [
        'description' => 'طلب بافو :id',
    ],

    'voucher' => [
        'reason' => 'تصاريح غير مستخدمة :reference',
    ],

    'fake_pay' => [
        'title' => 'دفع تجريبي في بافو',
        'test_mode' => 'وضع تجريبي',
        'merchant' => 'أنت تدفع إلى بافو. لا تُنقل أي أموال حقيقية في هذه الصفحة.',
        'subtotal' => 'المجموع الفرعي',
        'credit' => 'رصيد من باقتك الحالية',
        'discount' => 'الخصم',
        'vat' => 'ضريبة القيمة المضافة :rate%',
        'total' => 'الإجمالي',
        'approve' => 'اعتماد الدفع',
        'decline' => 'رفض',
        'declined_message' => 'رُفضت عملية الدفع في الصفحة التجريبية.',
        'not_pending' => 'تمت معالجة هذه الدفعة مسبقاً (:status).',
        'hint' => 'الأسعار لا تشمل ضريبة القيمة المضافة، وتُضاف الضريبة أعلاه.',
    ],

    'invoice' => [
        'title' => 'فاتورة ضريبية',
        'credit_note_title' => 'إشعار دائن',
        'number' => 'رقم الفاتورة',
        'credit_note_number' => 'رقم الإشعار',
        'original_invoice' => 'الفاتورة الأصلية',
        'original_issue_date' => 'تاريخ الفاتورة الأصلية',
        'issue_date' => 'تاريخ الإصدار',
        'supply_date' => 'تاريخ التوريد',
        'issued_at' => 'وقت الإصدار',
        'seller' => 'البائع',
        'buyer' => 'المشتري',
        'vat_number' => 'الرقم الضريبي',
        'cr_number' => 'رقم السجل التجاري',
        'description' => 'الوصف',
        'quantity' => 'الكمية',
        'unit_price' => 'سعر الوحدة',
        'net' => 'المبلغ',
        'subtotal' => 'المجموع الفرعي',
        'discount' => 'الخصم',
        'taxable' => 'المبلغ الخاضع للضريبة',
        'vat' => 'ضريبة القيمة المضافة :rate%',
        'total' => 'الإجمالي شامل الضريبة',
    ],

    // Why a tax invoice is held as pending (stored in einvoice_last_error, read by ops).
    'einvoicing' => [
        'held' => [
            'seller_vat_missing' => 'الرقم الضريبي للبائع غير مضبوط أو ما زال القيمة المؤقتة (SELLER_VAT_NUMBER)، فلم تُصدر الفاتورة الضريبية وستبقى معلّقة حتى ضبطه.',
            'seller_vat_invalid' => 'الرقم الضريبي للبائع (SELLER_VAT_NUMBER) غير صالح: يجب أن يتكوّن من 15 رقماً يبدأ وينتهي بالرقم 3.',
            'seller_name_missing' => 'اسم البائع غير مضبوط أو ما زال القيمة المؤقتة (SELLER_NAME_AR).',
            'seller_name_too_long' => 'اسم البائع (SELLER_NAME_AR) أطول مما يسمح به رمز QR (255 بايت).',
            'seller_name_en_placeholder' => 'الاسم الإنجليزي للبائع ما زال القيمة المؤقتة (SELLER_NAME_EN): اضبطه، أو اتركه فارغاً ليُطبع الاسم العربي.',
            'seller_address_missing' => 'عنوان البائع غير مضبوط أو ما زال القيمة المؤقتة (SELLER_ADDRESS).',
            'seller_cr_placeholder' => 'رقم السجل التجاري للبائع ما زال القيمة المؤقتة (SELLER_CR_NUMBER).',
            'driver_refused' => 'مشغّل الفوترة الإلكترونية «:driver» ممنوع في بيئة الإنتاج. اضبط EINVOICING_DRIVER=phase1.',
            'driver_unknown' => 'مشغّل الفوترة الإلكترونية «:driver» غير معروف. راجع EINVOICING_DRIVER.',
        ],
    ],

    'enums' => [
        'lead_source' => [
            'form' => 'النموذج',
            'ai_assistant' => 'مساعد بافو',
        ],
        'assistant_stage' => [
            'collecting' => 'جمع البيانات',
            'confirming' => 'بانتظار التأكيد',
            'confirmed' => 'تم الإرسال',
        ],
        'lead_status' => [
            'new' => 'جديد',
            'contacted' => 'تم التواصل',
            'qualified' => 'مؤهل',
            'won' => 'تم التعاقد',
            'lost' => 'لم يتم',
        ],
        'erp_system' => [
            'sap' => 'SAP',
            'oracle' => 'Oracle',
            'microsoft_dynamics' => 'Microsoft Dynamics',
            'odoo' => 'Odoo',
            'other' => 'أخرى',
            'none' => 'لا يوجد',
        ],
        'lead_timeline' => [
            'asap' => 'فوراً',
            'within_3_months' => 'خلال 3 أشهر',
            'within_6_months' => 'خلال 6 أشهر',
            'within_12_months' => 'خلال 12 شهراً',
            'exploring' => 'نستكشف الخيارات',
        ],
        'procurement_value_period' => [
            'annual' => 'سنوي',
            'monthly' => 'شهري',
        ],
        'entitlement_source' => [
            'plan' => 'الباقة',
            'sponsored_pass' => 'تصريح مشاركة مغطّاة',
            'grant' => 'منحة',
        ],
        'coupon_kind' => [
            'coupon' => 'قسيمة خصم',
            'voucher' => 'قسيمة رصيد',
        ],
        'discount_type' => [
            'percent' => 'نسبة مئوية',
            'fixed' => 'مبلغ ثابت',
        ],
        'coupon_scope' => [
            'any' => 'الكل',
            'subscription' => 'الاشتراكات',
            'sponsorship' => 'الرسوم المغطّاة',
        ],
        'payment_purpose' => [
            'subscription' => 'اشتراك',
            'sponsorship' => 'رسوم مغطّاة',
        ],
        'payment_status' => [
            'pending' => 'قيد الانتظار',
            'succeeded' => 'ناجحة',
            'failed' => 'فاشلة',
            'expired' => 'منتهية',
            'refunded' => 'مستردة',
        ],
        'payment_line_kind' => [
            'plan' => 'باقة',
            'custom_seats' => 'مقاعد مخصصة',
            'sponsored_pass' => 'تصريح مشاركة مغطّاة',
        ],
        'subscription_source' => [
            'paid' => 'مدفوع',
            'trial' => 'تجريبي',
            'grant' => 'منحة',
        ],
        'billing_interval' => [
            'monthly' => 'شهري',
            'annual' => 'سنوي',
        ],
        'subscription_status' => [
            'pending_payment' => 'بانتظار الدفع',
            'active' => 'نشط',
            'superseded' => 'مستبدل',
            'expired' => 'منتهي',
            'cancelled' => 'ملغى',
        ],
        'sponsorship_mode' => [
            'all' => 'جميع المدعوين',
            'selected' => 'مدعوون محددون',
        ],
        'sponsorship_status' => [
            'draft' => 'مسودة',
            'active' => 'نشطة',
            'settled' => 'تمت التسوية',
        ],
        'pass_source' => [
            'purchase' => 'شراء',
            'freed_slot' => 'مقعد محرر',
            'admin_grant' => 'منحة إدارية',
        ],
        'pass_status' => [
            'pending' => 'قيد الانتظار',
            'reserved' => 'محجوز',
            'joined' => 'مستخدم',
            'released' => 'محرر',
            'unused' => 'غير مستخدم',
            'void' => 'ملغى',
        ],
        'pass_release_reason' => [
            'declined' => 'اعتذر المدعو',
            'revoked' => 'أُلغيت الدعوة',
            'covered_by_own_plan' => 'مغطّى بباقة المدعو',
            'duplicate_organization' => 'منشأة مكررة',
        ],
        'invoice_type' => [
            'tax_invoice' => 'فاتورة ضريبية',
            'credit_note' => 'إشعار دائن',
        ],
        'e_invoice_status' => [
            'pending' => 'قيد الانتظار',
            'generated' => 'صادرة محلياً (المرحلة الأولى)',
            'cleared' => 'معتمدة',
            'reported' => 'مُبلّغ عنها',
            'rejected' => 'مرفوضة',
            'failed' => 'فشلت',
        ],
        'coverage' => [
            'sponsored' => 'رسوم مغطّاة',
            'own_plan' => 'باقة المنشأة',
            'none' => 'غير مغطّاة',
        ],
        'access_state' => [
            'join_required' => 'انضم للمشاركة',
            'plan_required' => 'تلزم باقة',
            'full' => 'وصول كامل',
            'read_only' => 'اطلاع فقط',
            'unavailable' => 'غير متاح',
        ],
        'quote_line_reason' => [
            'not_selected' => 'غير محدد',
            'cap_reached' => 'بلغ الحد الأقصى للتصاريح',
            'own_plan' => 'مغطّى بباقة المدعو',
        ],
        'sponsorship_intent' => [
            'publish' => 'نشر',
            'invite' => 'دعوة',
        ],
        'gateway_payment_status' => [
            'paid' => 'مدفوعة',
            'failed' => 'فاشلة',
            'pending' => 'قيد الانتظار',
        ],
        'purchase_kind' => [
            'new' => 'اشتراك جديد',
            'renewal' => 'تجديد',
            'upgrade' => 'ترقية',
        ],
    ],

    // FEEDBACK_R1 §11.2: enterprise request-a-quote leads.
    'enterprise_lead' => [
        'fields' => [
            'company_name' => 'اسم الشركة',
            'contact_name' => 'اسم المسؤول',
            'email' => 'البريد الإلكتروني',
            'phone' => 'رقم الجوال',
            'procurement_staff_count' => 'عدد موظفي المشتريات',
            'users_count' => 'عدد المستخدمين',
            'procurement_value_minor' => 'قيمة المشتريات',
            'procurement_value_period' => 'فترة قيمة المشتريات',
            'erp_system' => 'نظام تخطيط الموارد (ERP)',
            'erp_other' => 'اسم النظام',
            'active_suppliers_count' => 'عدد الموردين النشطين',
            'approved_suppliers_count' => 'عدد الموردين المعتمدين',
            'budget_minor' => 'الميزانية المخصصة للنظام الجديد',
            'timeline' => 'الإطار الزمني',
            'message' => 'رسالتكم',
            'website_url' => 'الموقع الإلكتروني',
        ],
    ],

    // «مساعد بافو»: server replies (when the server overrides the model) and the fake driver's script.
    'assistant' => [
        'fallback' => 'عذراً، لم أتمكن من معالجة هذه الرسالة. يمكنكم المحاولة مرة أخرى، أو إرسال طلبكم عبر النموذج في هذه الصفحة.',
        'need_required' => 'لإرسال طلبكم أحتاج أولاً إلى: :fields.',
        'confirm_first' => 'قبل الإرسال، راجعوا ملخص طلبكم وأكّدوه، أو أخبروني بما تريدون تعديله.',
        'confirm_changed' => 'حدّثت بياناتكم. راجعوا الملخص مرة أخرى وأكّدوا الإرسال.',
        'transcript' => 'محادثة مساعد بافو',
        'fake' => [
            'questions' => [
                'company_name' => 'ما اسم شركتكم أو جهتكم؟',
                'contact_name' => 'ما اسم مسؤول التواصل؟',
                'email' => 'ما البريد الإلكتروني للتواصل؟',
                'phone' => 'ما رقم الجوال؟ يمكنكم كتابة «تخطي».',
                'team' => 'كم عدد موظفي المشتريات لديكم، وكم مستخدماً تتوقعون على المنصة؟',
                'procurement_value' => 'ما قيمة مشترياتكم التقريبية بالريال، سنوياً أو شهرياً؟',
                'erp' => 'ما نظام تخطيط الموارد الذي تستخدمونه: SAP أو Oracle أو Microsoft Dynamics أو Odoo أو غيره، أو لا يوجد؟',
                'suppliers' => 'كم عدد الموردين النشطين لديكم، وكم منهم معتمدون؟',
                'budget' => 'ما الميزانية المخصصة للنظام الجديد بالريال؟',
                'timeline' => 'متى ترغبون في البدء: فوراً، أو خلال 3 أو 6 أو 12 شهراً، أو ما زلتم تستكشفون الخيارات؟',
                'message' => 'هل هناك احتياجات أو ميزات تهمكم تودون إضافتها؟',
            ],
            'ack' => 'شكراً.',
            'invalid_email' => 'لم أتعرف على بريد إلكتروني في رسالتكم.',
            'required' => 'أحتاج هذه المعلومة لإرسال طلبكم.',
            'summary_intro' => 'هذا ملخص طلبكم:',
            'summary_confirm' => 'هل أرسل الطلب؟ أكّدوا بـ«نعم»، أو انتقلوا إلى النموذج لتعديل أي معلومة.',
            'confirm_again' => 'للإرسال أكّدوا بـ«نعم»، أو انتقلوا إلى النموذج لتعديل أي معلومة.',
            'sent' => 'تم إرسال طلبكم. سيتواصل معكم فريق المبيعات خلال يومي عمل، وأرسلنا تأكيداً إلى بريدكم الإلكتروني.',
        ],
    ],

    'mail' => [
        'enterprise_lead_received' => [
            'subject' => 'استلمنا طلب عرض السعر — بافو',
            'greeting' => 'شكراً لتواصلكم مع بافو،',
            'greeting_named' => 'شكراً لك يا :name،',
            'intro' => 'استلمنا طلب عرض السعر لباقة الشركات الكبرى والجهات شبه الحكومية، وسيتواصل معكم فريق المبيعات قريباً.',
            'summary_heading' => 'البيانات التي أرسلتموها',
            'outro' => 'إذا أردتم إضافة أي معلومة فيكفي الرد على هذه الرسالة.',
            'outro_contacts' => 'للتواصل معنا: :contacts',
        ],
        'enterprise_lead_internal' => [
            'subject' => 'طلب عرض سعر جديد: :company',
            'heading' => 'طلب عرض سعر جديد',
            'intro' => 'وصل طلب عرض سعر لباقة الشركات الكبرى والجهات شبه الحكومية. تابعوه من لوحة التشغيل.',
            'summary_heading' => 'بيانات الطلب',
            'action' => 'فتح العملاء المحتملين',
        ],
    ],
];
