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
