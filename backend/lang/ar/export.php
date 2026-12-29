<?php

// The texts of the exported files (docs/packages/PK-04.md section 1, the Exporter; screens S1, point 2):
// the print frame of every PDF, and the columns of each export, named as on its screen.
return [
    'page' => 'صفحة',
    'of' => 'من',
    'printed_at' => 'تاريخ الطباعة',
    'empty' => 'لا سجلات بهذه التصفية',
    'accounts' => [
        'title' => 'شجرة الحسابات',
        // S2-01's columns; the balances join with PK-05.
        'headers' => ['الرمز', 'اسم الحساب', 'النوع', 'رئيسي / فرعي', 'العملة', 'حساب نظام', 'الحالة'],
        'types' => ['asset' => 'أصول', 'liability' => 'خصوم', 'equity' => 'حقوق ملكية', 'revenue' => 'إيرادات', 'expense' => 'مصروفات'],
        'group' => 'حساب رئيسي',
        'final' => 'حساب فرعي',
        'any_currency' => 'أي عملة',
        'active' => 'نشط',
        'inactive' => 'معطَّل',
        // The Arabic names of the system keys of conventions C7.
        'system_keys' => [
            'receivables' => 'ذمم العملاء',
            'payables' => 'ذمم الموردين',
            'notes_receivable' => 'شيكات في الصندوق',
            'cheques_under_collection' => 'شيكات تحت التحصيل',
            'notes_payable' => 'شيكات صادرة',
            'vat_output' => 'ضريبة المخرجات',
            'vat_input' => 'ضريبة المدخلات',
            'retained_earnings' => 'الأرباح المحتجزة',
            'opening_balances' => 'الأرصدة الافتتاحية',
            'fx_gain_loss' => 'فروق العملة',
            'rounding' => 'فروق التقريب',
        ],
    ],
    'journal_entries' => [
        'title' => 'القيود اليومية',
        // S2-05's columns.
        'headers' => ['الرقم', 'التاريخ', 'البيان', 'المرجع', 'النوع', 'الحالة', 'المبلغ (عملة الأساس)', 'عدد السطور', 'الفرع', 'أنشأه', 'رُحِّل في'],
        'types' => ['manual' => 'يدوي', 'opening' => 'افتتاحي', 'sales_invoice' => 'فاتورة مبيعات', 'purchase_invoice' => 'فاتورة مشتريات',
            'sales_return' => 'مرتجع مبيعات', 'purchase_return' => 'مرتجع مشتريات', 'receipt' => 'قبض', 'payment' => 'صرف', 'cheque' => 'شيك',
            'closing' => 'إقفال', 'reversal' => 'عكس'],
        'statuses' => ['draft' => 'مسودة', 'posted' => 'مرحَّل', 'reversed' => 'معكوس'],
        'too_many' => 'لا يمكن تصدير أكثر من :max قيد في ملف واحد: ضيّق التصفية.',
    ],
    'partners' => [
        'title' => 'العملاء والموردون',
        // S3-01's columns, with the balances in base currency.
        'headers' => ['الرمز', 'الاسم', 'النوع', 'الهاتف', 'الرقم الضريبي', 'العملة المقترحة', 'رصيد العميل (عملة الأساس)', 'جهة رصيد العميل',
            'رصيد المورد (عملة الأساس)', 'جهة رصيد المورد', 'حد الائتمان (عملة الأساس)', 'تجاوز الحد', 'الحالة'],
        'customer' => 'عميل',
        'supplier' => 'مورد',
        'base_currency' => 'عملة الأساس',
        'sides' => ['debit' => 'مدين', 'credit' => 'دائن'],
        'no_limit' => 'بلا حد',
        'over_limit' => 'تجاوز الحد',
        'active' => 'نشط',
        'inactive' => 'معطَّل',
        'too_many' => 'لا يمكن تصدير أكثر من :max طرف في ملف واحد: ضيّق التصفية.',
    ],
    // S2-07's print layout.
    'journal_entry' => [
        'title' => 'قيد يومية',
        'legal_name' => 'الاسم القانوني',
        'tax_number' => 'الرقم الضريبي',
        'number' => 'الرقم',
        'status' => 'الحالة',
        'info' => ['date' => 'التاريخ', 'period' => 'الفترة', 'fiscal_year' => 'السنة المالية', 'type' => 'النوع', 'branch' => 'الفرع',
            'reference' => 'المرجع', 'created' => 'أنشأه', 'created_at' => 'أُنشئ في', 'posted' => 'رحّله', 'posted_at' => 'رُحِّل في'],
        'description' => 'البيان',
        'headers' => ['#', 'الحساب', 'العميل / المورد', 'مركز التكلفة', 'البيان', 'العملة', 'سعر الصرف', 'مدين', 'دائن', 'مدين بعملة الأساس', 'دائن بعملة الأساس'],
        'totals' => 'المجموع بعملة الأساس',
        'no_lines' => 'لا سطور في هذه المسودة',
        'signatures' => ['أعدّه', 'رحّله', 'اعتمده'],
    ],
    // S2-09's file and print: the columns, the opening and closing rows, the sides, the bar's choices in words.
    'general_ledger' => [
        'title' => 'دفتر الأستاذ',
        'headers' => ['التاريخ', 'رقم القيد', 'البيان', 'العميل / المورد', 'مركز التكلفة', 'مدين (عملة الأساس)', 'دائن (عملة الأساس)', 'الرصيد', 'جهة الرصيد'],
        'opening' => 'رصيد افتتاحي',
        'closing' => 'رصيد ختامي',
        'sides' => ['debit' => 'مدين', 'credit' => 'دائن'],
        'choices' => 'من :from إلى :to، الفرع: :branch، العملة: :currency',
        'cost_center' => 'مركز التكلفة: :name',
        'partner' => 'العميل / المورد: :name',
        'all_branches' => 'كل الفروع',
        'account' => 'الحساب',
        'strip' => ['opening' => 'الرصيد الافتتاحي', 'debit' => 'حركة المدين', 'credit' => 'حركة الدائن', 'closing' => 'الرصيد الختامي'],
        'no_lines' => 'لا حركات في هذه الفترة',
        'too_many' => 'لا يمكن تصدير أكثر من :max سطر في ملف واحد: ضيّق الفترة.',
    ],
    'platform_companies' => [
        'title' => 'الشركات',
        // S5-05's columns: the company, its owner and its subscription only, nothing of its books (S5 section 1.2).
        'headers' => ['الشركة', 'الاسم القانوني', 'الرقم الضريبي', 'المالك', 'بريد المالك', 'تاريخ التسجيل', 'الباقة', 'حالة الاشتراك',
            'تنتهي في', 'حالة الشركة', 'المستخدمون', 'آخر دخول'],
        // Screens S5 section 1.3, and tenants.status as S5-05 names it.
        'subscription_statuses' => ['trial' => 'تجربة', 'active' => 'نشط', 'expired' => 'منتهٍ', 'suspended' => 'موقوف لعدم الدفع'],
        'statuses' => ['active' => 'نشطة', 'suspended' => 'محظورة'],
        'too_many' => 'لا يمكن تصدير أكثر من :max شركة في ملف واحد: ضيّق التصفية.',
    ],
];
