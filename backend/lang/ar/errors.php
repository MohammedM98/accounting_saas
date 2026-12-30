<?php

// The Arabic message of every error code of docs/rules.md section 6, in its order, with the status and
// the rule. tests/Feature/Security/ResponseTest.php compares this file with that section.
return [
    'entry_unbalanced' => 'القيد غير متوازن: مجموع المدين لا يساوي مجموع الدائن', // 422 R-01
    'entry_too_few_lines' => 'القيد يحتاج سطرين على الأقل', // 422 R-01
    'entry_not_draft' => 'لا يمكن تعديل قيد مرحَّل أو حذفه، ويمكن عكسه بقيد جديد', // 409 R-02, R-06
    'period_locked' => 'الفترة مقفلة ولا تقبل أي حركة بهذا التاريخ', // 409 R-03, V-16
    'account_not_postable' => 'لا يمكن الترحيل إلى هذا الحساب: يجب أن يكون حساباً فرعياً نشطاً', // 422 R-05, V-13
    'number_taken' => 'رقم المستند مستخدم، أعد المحاولة', // 409 R-07
    'invalid_amount' => 'المبلغ غير صالح: أرقام فقط وبحد أقصى أربع خانات عشرية، ولا أكثر من خانات عملته', // 422 R-09
    'has_history' => 'لا يمكن الحذف لأن لهذا السجل حركات، ويمكن تعطيله', // 409 R-12
    'account_code_taken' => 'رمز الحساب مستخدم في شجرة الحسابات', // 422 V-01
    'invalid_parent' => 'الحساب الأب يجب أن يكون حساباً رئيسياً من النوع نفسه', // 422 V-02
    'account_has_postings' => 'للحساب حركات مرحَّلة، فلا يمكن تغيير نوعه أو عملته أو جعله رئيسياً', // 409 V-03
    'account_currency_not_allowed' => 'تحديد العملة متاح لحسابات الأصول والخصوم فقط', // 422 V-03
    'account_inactive' => 'الحساب معطَّل ولا يقبل حركات جديدة', // 422 V-04
    'fiscal_year_overlap' => 'السنة المالية تتداخل مع سنة موجودة', // 422 V-05
    'fiscal_year_before_closed' => 'لا تبدأ سنة مالية جديدة قبل نهاية سنة مُقفلة', // 422 V-05
    'fiscal_year_invalid_range' => 'السنة المالية تبدأ أول الشهر وتنتهي آخره ولا تزيد على 12 شهراً', // 422 V-05
    'period_lock_order' => 'تُقفل الفترات بالترتيب، ولا يُفتح إلا آخر فترة مقفلة', // 409 V-06
    'year_close_blocked' => 'لا يمكن إقفال السنة: يجب إقفال كل فتراتها وتوازن ميزان المراجعة، وإقفال السنوات التي قبلها', // 409 V-07
    'rate_invalid' => 'سعر الصرف يجب أن يكون أكبر من صفر، ولا يُدخل سعر لعملة الأساس', // 422 V-08
    'rate_date_taken' => 'يوجد سعر لهذه العملة في هذا التاريخ', // 422 V-08
    'base_currency_locked' => 'لا يمكن تغيير عملة الأساس بعد تسجيل أول قيد', // 409 V-09: a draft or a posted entry
    'line_amount_invalid' => 'السطر يحتاج مبلغاً مديناً أو دائناً أكبر من صفر، لا الاثنين معاً', // 422 V-10
    'date_outside_fiscal_year' => 'التاريخ خارج أي سنة مالية', // 422 V-12
    'year_closed' => 'السنة المالية مقفلة ولا تقبل حركات', // 409 V-12
    'cost_center_not_postable' => 'مركز التكلفة يجب أن يكون فرعياً ونشطاً', // 422 V-13
    'account_reserved' => 'هذا الحساب تحركه السندات والشيكات فقط', // 422 V-13
    'line_currency_mismatch' => 'عملة السطر لا تطابق عملة الحساب', // 422 V-14
    'rate_required' => 'أدخل سعر الصرف للعملة الأجنبية', // 422 V-14
    'partner_required' => 'هذا حساب ذمم، فاختر العميل أو المورد', // 422 V-15
    'partner_account_mismatch' => 'الحساب ليس حساب الذمم المحدد لهذا العميل أو المورد', // 422 V-15
    'already_reversed' => 'تم عكس هذا المستند من قبل', // 409 V-16
    'reverse_through_document' => 'هذا القيد أنشأه مستند، فاعكسه من المستند نفسه', // 409 V-16
    'partner_code_taken' => 'رمز العميل أو المورد مستخدم', // 422 V-17
    'partner_kind_required' => 'حدد هل هو عميل أو مورد أو الاثنان', // 422 V-17
    'partner_has_postings' => 'لا يمكن تغيير حساب الذمم بعد وجود حركات', // 409 V-17
    'tax_rate_invalid' => 'نسبة الضريبة بين 0 و100', // 422 V-18
    'tax_account_invalid' => 'حساب الضريبة يجب أن يكون حساباً فرعياً نشطاً من النوع الصحيح', // 422 V-18
    'cash_ledger_invalid' => 'حساب الصندوق أو البنك يجب أن يكون حساب أصول فرعياً بعملته نفسها', // 422 V-19
    'cash_ledger_taken' => 'هذا الحساب مربوط بصندوق أو بنك آخر', // 422 V-19
    'invoice_lines_invalid' => 'راجع سطور الفاتورة: الكمية أكبر من صفر، والسعر صفر أو أكثر، والخصم لا يتجاوز قيمة السطر', // 422 V-20
    'partner_kind_mismatch' => 'الطرف يجب أن يكون عميلاً نشطاً للمبيعات والقبض، ومورداً نشطاً للمشتريات والصرف', // 422 V-21, V-27
    'due_date_before_invoice' => 'تاريخ الاستحقاق قبل تاريخ الفاتورة', // 422 V-22
    'document_not_draft' => 'لا يُعدَّل إلا المسودة؛ الفاتورة المعتمدة تُصحَّح بمرتجع والسند المرحَّل بسند عكسي', // 409 V-24
    'return_source_invalid' => 'المرتجع يجب أن يكون من فاتورة معتمدة للطرف والعملة نفسيهما', // 422 V-25
    'return_quantity_exceeded' => 'الكمية المرتجعة أكبر من الكمية المتبقية في الفاتورة', // 422 V-25
    'supplier_reference_taken' => 'رقم فاتورة المورد مُدخل من قبل لهذا المورد', // 422 V-26
    'voucher_amount_invalid' => 'مبلغ السند يجب أن يكون أكبر من صفر', // 422 V-27
    'allocation_exceeds_voucher' => 'مجموع التخصيص أكبر من مبلغ السند', // 422 V-27
    'allocation_exceeds_balance' => 'المبلغ المخصص أكبر من الرصيد المتبقي للفاتورة', // 422 V-28
    'allocation_invoice_invalid' => 'لا يمكن تخصيص السند لهذه الفاتورة', // 422 V-28
    'cash_currency_mismatch' => 'عملة الصندوق أو البنك لا تطابق عملة السند', // 422 V-29
    'cash_box_negative' => 'رصيد الصندوق لا يكفي', // 409 V-29
    'cheques_total_mismatch' => 'مجموع الشيكات لا يساوي مبلغ السند', // 422 V-30
    'cheque_transition_invalid' => 'لا يمكن نقل الشيك إلى هذه الحالة', // 409 V-31
    'cheque_event_date_invalid' => 'التاريخ قبل تاريخ الحركة السابقة للشيك', // 422 V-31
    'voucher_has_cheques' => 'سند الشيكات لا يُعكس؛ استعمل ارتجاع الشيك', // 409 V-31
    'email_taken' => 'البريد الإلكتروني مستخدم', // 422 V-32
    'last_owner' => 'لا يمكن تعطيل المالك أو تغيير دوره', // 409 V-32
    'plan_limit_reached' => 'وصلت إلى الحد المسموح في باقتك', // 409 V-32
    'company_read_only' => 'انتهى الاشتراك أو أُوقف: الشركة للقراءة فقط حتى التجديد', // 423 V-33
    'import_invalid' => 'الملف مرفوض كاملاً، راجع الأخطاء في الصفوف المذكورة', // 422 V-34
    'validation_failed' => 'راجع الحقول المظللة', // 422 SB-04, V-30
    'two_factor_invalid' => 'رمز التحقق غير صحيح', // 422 SB-05
    'password_weak' => 'كلمة المرور 10 أحرف على الأقل وفيها حروف وأرقام', // 422 SB-07
    'invalid_credentials' => 'البريد أو كلمة المرور غير صحيحة', // 422 SB-07
    'state_conflict' => 'حالة السجل لا تسمح بهذا الإجراء، حدّث الصفحة وأعد المحاولة', // 409 SB-08
    'file_invalid' => 'الملف يجب أن يكون PDF أو صورة JPEG أو PNG بحجم 5 ميغابايت أو أقل', // 422 SB-09
    'unauthenticated' => 'سجّل الدخول للمتابعة', // 401 SB-01
    'company_blocked' => 'حساب الشركة موقوف، تواصل مع الدعم', // 403 SB-01
    'two_factor_required' => 'شركتك تشترط التحقق بخطوتين، فعّله من «حسابي» للمتابعة', // 403 SB-07
    'forbidden' => 'لا تملك صلاحية لهذا الإجراء', // 403 SB-02
    'not_found' => 'غير موجود', // 404 R-08, SB-03
    'csrf_mismatch' => 'انتهت صلاحية الصفحة، أعد تحميلها', // 419 SB-06
    'too_many_attempts' => 'محاولات كثيرة، حاول بعد قليل', // 429 SB-05
    'account_locked' => 'تم إيقاف الدخول مؤقتاً بعد محاولات فاشلة، حاول بعد 15 دقيقة', // 429 SB-07

    // Not a code: the only text of an unexpected error (500), which carries no code (owner's decision 8).
    'unexpected' => 'حدث خطأ غير متوقع',

    // Not a code: the field message of password_weak for a password over 72 bytes (decision 48).
    'password_too_long' => 'كلمة المرور طويلة جداً، الحد 72 حرفاً إنجليزياً أو 36 حرفاً عربياً',

    // Not codes: the field messages of validation_failed on the caller's own row of the user form (decision 62).
    'own_password' => 'غيّر كلمة مرورك من «حسابي»',
    'own_email' => 'لا يتغير بريدك من هنا',

    // Not a code: the field message of validation_failed on a field PUT /api/v1/settings does not accept (decision 69).
    'field_not_accepted' => 'هذا الحقل لا يُحفظ من هنا',
    'two_factor_first' => 'فعّل التحقق الثنائي لحسابك أولاً',

    // Not codes: the field messages of validation_failed on the default branch (decision 64) and on a switched-off branch made the default (decision 72).
    'default_tax' => 'لا تُعطَّل الضريبة الافتراضية ولا تُحذف، غيّر الضريبة الافتراضية في إعدادات الشركة أولاً',
    'default_branch' => 'لا يُعطَّل الفرع الافتراضي ولا يُحذف، اجعل فرعاً آخر افتراضياً أولاً',
    'branch_inactive' => 'فعّل الفرع قبل أن تجعله افتراضياً',

    // Not codes: the field messages of validation_failed on a system account (screens S2, point 4) and on a group with children (PK-04-P3-03).
    'system_account' => 'هذا حساب نظام: لا يُعطَّل ولا يُحذف، ولا يتغير نوعه أو طبيعته أو كونه رئيسياً',
    'account_has_children' => 'للحساب حسابات فرعية، فلا يتغير نوعه ولا يصير حساباً فرعياً',

    // Not a code: the field message of validation_failed on a new base currency that has stored rates (V-08, PK-04-P3-06).
    'base_currency_has_rates' => 'لهذه العملة أسعار صرف محفوظة، احذفها قبل أن تجعلها عملة الأساس',

    // Not a code: the field message of validation_failed on an audit-log range longer than 92 days (decision 73).
    'audit_range' => 'الفترة :days يوماً على الأكثر',
    'audit_record_type' => 'اختر نوع السجل أولاً',

    // Not codes: the field messages of validation_failed on a subscription change of the platform owner (PK-10-P3-01, S5-06).
    'plan_inactive' => 'الباقة غير مفعّلة',
    'period_start' => 'تبدأ الفترة اليوم أو قبله، أو في اليوم التالي لنهاية الفترة الجارية',
    'period_end' => 'نهاية الفترة بعد بدايتها وبعد اليوم',
    'trial_extension' => 'تُمدَّد التجربة لشركة لم تدفع من قبل فقط، إلى تاريخ بعد اليوم وبعد نهايتها الحالية',
    'subscription_not_running' => 'الاشتراك موقوف أو منتهٍ',

    // Not codes: the field messages of validation_failed on a block or unblock of the platform owner (PK-10-P3-07, S5-06).
    'confirm_name' => 'اكتب اسم الشركة كما هو للتأكيد',
    'company_already_blocked' => 'الشركة محظورة من قبل',
    'company_not_blocked' => 'الشركة غير محظورة',

    // Not a code: the message of validation_failed when a post's base sums round to zero (R-01, PK-05-FX-03).
    'entry_zero_total' => 'مجموع القيد بعملة الأساس يساوي صفراً بعد التقريب، زد المبلغ أو صحّح سعر الصرف',

    // Not codes: the messages of validation_failed on a reversal (V-16, PK-05-P3-04).
    'reverse_not_booked' => 'يُعكس القيد المرحّل فقط، ولا يُعكس قيد عكس',
    'reverse_before_entry' => 'تاريخ العكس لا يسبق تاريخ القيد',
    'reverse_date_invalid' => 'اكتب تاريخ العكس كاملاً',

    // Not codes: the field messages of validation_failed on a cost center (screens S2, point 4, PK-05-P3-08).
    'cost_center_parent' => 'المركز الأب يجب أن يكون مركزاً رئيسياً، وليس المركز نفسه أو أحد فروعه',
    'cost_center_used' => 'مركز التكلفة مستخدم في قيود، فلا يتغير كونه رئيسياً أو فرعياً',
    'cost_center_has_children' => 'للمركز مراكز فرعية، فلا يصير مركزاً فرعياً',

    // Not codes: the field messages of validation_failed on a plan change of the platform owner (PK-10-P3-08, S5-07).
    'registration_plan' => 'باقة التسجيل لا تُعطَّل ولا تُحذف ولا يتغيّر رمزها',
    'registration_plan_trial' => 'باقة التسجيل تبقى بيوم تجربة واحد على الأقل',
    'plan_used' => 'لا يتغيّر بعد أن اشتركت شركة في الباقة',

    // Not codes: the field messages of validation_failed on the ledger of a cash account and on a partner's control account (V-19, V-17, PK-06-P3-01).
    'cash_ledger_kept' => 'الحساب مربوط بصندوق أو بنك، فلا تتغير عملته ولا نوعه ولا يصير رئيسياً',
    'control_account_kept' => 'الحساب حساب ذمم لعميل أو مورد، فلا يتغير نوعه ولا يصير رئيسياً',
    'control_account_invalid' => 'اختر حساباً فرعياً نشطاً من النوع الصحيح، ليس حساب شيكات ولا حساب صندوق أو بنك، وليس عليه حركات بلا طرف',
    'tax_account_kept' => 'الحساب حساب ضريبة، فلا يتغير نوعه ولا يصير رئيسياً',

    // Not a code: the field message of validation_failed on the type, currency or ledger of a used cash account (screens S3-04, PK-06-P3-05).
    'cash_account_in_use' => 'على الصندوق أو البنك حركات، فلا يتغير نوعه ولا عملته ولا حسابه في الشجرة',

    // Not codes: the field messages of validation_failed on an invoice's line account, line tax and reference (PK-07 section 7 points 2 and 13, decision 146, database invoices; PK-07-P3-02).
    'invoice_account_invalid' => 'اختر حساب إيرادات فرعياً للمبيعات، أو حساب مصروفات أو أصول فرعياً للمشتريات؛ ليس حساب نظام ولا حساب صندوق أو بنك ولا حساب ذمم',
    'invoice_tax_invalid' => 'اختر ضريبة نشطة، حسابها لهذا النوع من الفواتير ليس حساب ذمم ولا حساب صندوق أو بنك',
    'invoice_reference_purchase' => 'رقم فاتورة المورد يُكتب على فواتير المشتريات ومرتجعاتها فقط',
    'return_before_invoice' => 'تاريخ المرتجع قبل تاريخ الفاتورة الأصلية',

    // Not a code: the field message of validation_failed on `file`, an 11th file of a document (SB-09, PK-07-P3-07).
    'attachments_full' => 'على هذا المستند 10 ملفات، وهي الحد الأقصى',
];
