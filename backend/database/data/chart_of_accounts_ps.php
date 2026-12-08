<?php

/*
| The chart of accounts every new company starts with (Palestine), docs/packages/PK-04.md section 1:
| 52 rows, 16 groups and 36 final, parents before children. normal_balance is debit for asset and
| expense and credit for the rest, except the accumulated depreciation 1209. The eleven system keys
| are conventions C7's; 1110 "البنوك" is seeded empty for the company's banks (decision 26). Read by
| ChartOfAccounts at registration. A certified accountant reviews it in PK-04-P6-03.
*/

return [
    ['code' => '1', 'parent' => null, 'name_ar' => 'الأصول', 'name_en' => 'Assets', 'type' => 'asset', 'normal_balance' => 'debit', 'is_group' => true, 'system_key' => null],
    ['code' => '11', 'parent' => '1', 'name_ar' => 'الأصول المتداولة', 'name_en' => 'Current assets', 'type' => 'asset', 'normal_balance' => 'debit', 'is_group' => true, 'system_key' => null],
    ['code' => '1101', 'parent' => '11', 'name_ar' => 'الصندوق الرئيسي', 'name_en' => 'Main cash box', 'type' => 'asset', 'normal_balance' => 'debit', 'is_group' => false, 'system_key' => null],
    ['code' => '1102', 'parent' => '11', 'name_ar' => 'ذمم العملاء', 'name_en' => 'Accounts receivable', 'type' => 'asset', 'normal_balance' => 'debit', 'is_group' => false, 'system_key' => 'receivables'],
    ['code' => '1103', 'parent' => '11', 'name_ar' => 'شيكات في الصندوق', 'name_en' => 'Cheques in hand', 'type' => 'asset', 'normal_balance' => 'debit', 'is_group' => false, 'system_key' => 'notes_receivable'],
    ['code' => '1104', 'parent' => '11', 'name_ar' => 'شيكات تحت التحصيل', 'name_en' => 'Cheques under collection', 'type' => 'asset', 'normal_balance' => 'debit', 'is_group' => false, 'system_key' => 'cheques_under_collection'],
    ['code' => '1105', 'parent' => '11', 'name_ar' => 'ضريبة المدخلات', 'name_en' => 'Input VAT', 'type' => 'asset', 'normal_balance' => 'debit', 'is_group' => false, 'system_key' => 'vat_input'],
    ['code' => '1106', 'parent' => '11', 'name_ar' => 'سلف الموظفين', 'name_en' => 'Employee advances', 'type' => 'asset', 'normal_balance' => 'debit', 'is_group' => false, 'system_key' => null],
    ['code' => '1107', 'parent' => '11', 'name_ar' => 'مصروفات مدفوعة مقدماً', 'name_en' => 'Prepaid expenses', 'type' => 'asset', 'normal_balance' => 'debit', 'is_group' => false, 'system_key' => null],
    ['code' => '1110', 'parent' => '11', 'name_ar' => 'البنوك', 'name_en' => 'Banks', 'type' => 'asset', 'normal_balance' => 'debit', 'is_group' => true, 'system_key' => null],
    ['code' => '12', 'parent' => '1', 'name_ar' => 'الأصول الثابتة', 'name_en' => 'Fixed assets', 'type' => 'asset', 'normal_balance' => 'debit', 'is_group' => true, 'system_key' => null],
    ['code' => '1201', 'parent' => '12', 'name_ar' => 'الأثاث والمعدات', 'name_en' => 'Furniture and equipment', 'type' => 'asset', 'normal_balance' => 'debit', 'is_group' => false, 'system_key' => null],
    ['code' => '1202', 'parent' => '12', 'name_ar' => 'أجهزة الحاسوب', 'name_en' => 'Computers', 'type' => 'asset', 'normal_balance' => 'debit', 'is_group' => false, 'system_key' => null],
    ['code' => '1203', 'parent' => '12', 'name_ar' => 'السيارات', 'name_en' => 'Vehicles', 'type' => 'asset', 'normal_balance' => 'debit', 'is_group' => false, 'system_key' => null],
    ['code' => '1209', 'parent' => '12', 'name_ar' => 'مجمع الإهلاك', 'name_en' => 'Accumulated depreciation', 'type' => 'asset', 'normal_balance' => 'credit', 'is_group' => false, 'system_key' => null],
    ['code' => '2', 'parent' => null, 'name_ar' => 'الخصوم', 'name_en' => 'Liabilities', 'type' => 'liability', 'normal_balance' => 'credit', 'is_group' => true, 'system_key' => null],
    ['code' => '21', 'parent' => '2', 'name_ar' => 'الخصوم المتداولة', 'name_en' => 'Current liabilities', 'type' => 'liability', 'normal_balance' => 'credit', 'is_group' => true, 'system_key' => null],
    ['code' => '2101', 'parent' => '21', 'name_ar' => 'ذمم الموردين', 'name_en' => 'Accounts payable', 'type' => 'liability', 'normal_balance' => 'credit', 'is_group' => false, 'system_key' => 'payables'],
    ['code' => '2102', 'parent' => '21', 'name_ar' => 'شيكات صادرة', 'name_en' => 'Cheques issued', 'type' => 'liability', 'normal_balance' => 'credit', 'is_group' => false, 'system_key' => 'notes_payable'],
    ['code' => '2103', 'parent' => '21', 'name_ar' => 'ضريبة المخرجات', 'name_en' => 'Output VAT', 'type' => 'liability', 'normal_balance' => 'credit', 'is_group' => false, 'system_key' => 'vat_output'],
    ['code' => '2104', 'parent' => '21', 'name_ar' => 'رواتب مستحقة', 'name_en' => 'Accrued salaries', 'type' => 'liability', 'normal_balance' => 'credit', 'is_group' => false, 'system_key' => null],
    ['code' => '2105', 'parent' => '21', 'name_ar' => 'مصروفات مستحقة', 'name_en' => 'Accrued expenses', 'type' => 'liability', 'normal_balance' => 'credit', 'is_group' => false, 'system_key' => null],
    ['code' => '22', 'parent' => '2', 'name_ar' => 'الخصوم طويلة الأجل', 'name_en' => 'Long-term liabilities', 'type' => 'liability', 'normal_balance' => 'credit', 'is_group' => true, 'system_key' => null],
    ['code' => '2201', 'parent' => '22', 'name_ar' => 'قروض طويلة الأجل', 'name_en' => 'Long-term loans', 'type' => 'liability', 'normal_balance' => 'credit', 'is_group' => false, 'system_key' => null],
    ['code' => '3', 'parent' => null, 'name_ar' => 'حقوق الملكية', 'name_en' => 'Equity', 'type' => 'equity', 'normal_balance' => 'credit', 'is_group' => true, 'system_key' => null],
    ['code' => '31', 'parent' => '3', 'name_ar' => 'رأس المال والأرباح', 'name_en' => 'Capital and earnings', 'type' => 'equity', 'normal_balance' => 'credit', 'is_group' => true, 'system_key' => null],
    ['code' => '3101', 'parent' => '31', 'name_ar' => 'رأس المال', 'name_en' => 'Capital', 'type' => 'equity', 'normal_balance' => 'credit', 'is_group' => false, 'system_key' => null],
    ['code' => '3102', 'parent' => '31', 'name_ar' => 'جاري المالك', 'name_en' => 'Owner\'s current account', 'type' => 'equity', 'normal_balance' => 'credit', 'is_group' => false, 'system_key' => null],
    ['code' => '3103', 'parent' => '31', 'name_ar' => 'الأرباح المحتجزة', 'name_en' => 'Retained earnings', 'type' => 'equity', 'normal_balance' => 'credit', 'is_group' => false, 'system_key' => 'retained_earnings'],
    ['code' => '3104', 'parent' => '31', 'name_ar' => 'الأرصدة الافتتاحية', 'name_en' => 'Opening balances', 'type' => 'equity', 'normal_balance' => 'credit', 'is_group' => false, 'system_key' => 'opening_balances'],
    ['code' => '4', 'parent' => null, 'name_ar' => 'الإيرادات', 'name_en' => 'Revenue', 'type' => 'revenue', 'normal_balance' => 'credit', 'is_group' => true, 'system_key' => null],
    ['code' => '41', 'parent' => '4', 'name_ar' => 'إيرادات النشاط', 'name_en' => 'Operating revenue', 'type' => 'revenue', 'normal_balance' => 'credit', 'is_group' => true, 'system_key' => null],
    ['code' => '4101', 'parent' => '41', 'name_ar' => 'المبيعات', 'name_en' => 'Sales', 'type' => 'revenue', 'normal_balance' => 'credit', 'is_group' => false, 'system_key' => null],
    ['code' => '4102', 'parent' => '41', 'name_ar' => 'إيرادات الخدمات', 'name_en' => 'Service revenue', 'type' => 'revenue', 'normal_balance' => 'credit', 'is_group' => false, 'system_key' => null],
    ['code' => '42', 'parent' => '4', 'name_ar' => 'إيرادات أخرى', 'name_en' => 'Other revenue', 'type' => 'revenue', 'normal_balance' => 'credit', 'is_group' => true, 'system_key' => null],
    ['code' => '4201', 'parent' => '42', 'name_ar' => 'فروق العملة', 'name_en' => 'Exchange differences', 'type' => 'revenue', 'normal_balance' => 'credit', 'is_group' => false, 'system_key' => 'fx_gain_loss'],
    ['code' => '4202', 'parent' => '42', 'name_ar' => 'إيرادات متنوعة', 'name_en' => 'Miscellaneous revenue', 'type' => 'revenue', 'normal_balance' => 'credit', 'is_group' => false, 'system_key' => null],
    ['code' => '5', 'parent' => null, 'name_ar' => 'المصروفات', 'name_en' => 'Expenses', 'type' => 'expense', 'normal_balance' => 'debit', 'is_group' => true, 'system_key' => null],
    ['code' => '51', 'parent' => '5', 'name_ar' => 'تكلفة النشاط', 'name_en' => 'Cost of operations', 'type' => 'expense', 'normal_balance' => 'debit', 'is_group' => true, 'system_key' => null],
    ['code' => '5101', 'parent' => '51', 'name_ar' => 'المشتريات', 'name_en' => 'Purchases', 'type' => 'expense', 'normal_balance' => 'debit', 'is_group' => false, 'system_key' => null],
    ['code' => '52', 'parent' => '5', 'name_ar' => 'المصروفات العمومية والإدارية', 'name_en' => 'General and administrative expenses', 'type' => 'expense', 'normal_balance' => 'debit', 'is_group' => true, 'system_key' => null],
    ['code' => '5201', 'parent' => '52', 'name_ar' => 'الرواتب والأجور', 'name_en' => 'Salaries and wages', 'type' => 'expense', 'normal_balance' => 'debit', 'is_group' => false, 'system_key' => null],
    ['code' => '5202', 'parent' => '52', 'name_ar' => 'الإيجار', 'name_en' => 'Rent', 'type' => 'expense', 'normal_balance' => 'debit', 'is_group' => false, 'system_key' => null],
    ['code' => '5203', 'parent' => '52', 'name_ar' => 'الكهرباء والمياه', 'name_en' => 'Electricity and water', 'type' => 'expense', 'normal_balance' => 'debit', 'is_group' => false, 'system_key' => null],
    ['code' => '5204', 'parent' => '52', 'name_ar' => 'الاتصالات والإنترنت', 'name_en' => 'Telephone and internet', 'type' => 'expense', 'normal_balance' => 'debit', 'is_group' => false, 'system_key' => null],
    ['code' => '5205', 'parent' => '52', 'name_ar' => 'القرطاسية والمطبوعات', 'name_en' => 'Stationery and printing', 'type' => 'expense', 'normal_balance' => 'debit', 'is_group' => false, 'system_key' => null],
    ['code' => '5206', 'parent' => '52', 'name_ar' => 'الصيانة', 'name_en' => 'Maintenance', 'type' => 'expense', 'normal_balance' => 'debit', 'is_group' => false, 'system_key' => null],
    ['code' => '5207', 'parent' => '52', 'name_ar' => 'الإهلاك', 'name_en' => 'Depreciation', 'type' => 'expense', 'normal_balance' => 'debit', 'is_group' => false, 'system_key' => null],
    ['code' => '5208', 'parent' => '52', 'name_ar' => 'الرسوم والاشتراكات', 'name_en' => 'Fees and subscriptions', 'type' => 'expense', 'normal_balance' => 'debit', 'is_group' => false, 'system_key' => null],
    ['code' => '53', 'parent' => '5', 'name_ar' => 'مصروفات أخرى', 'name_en' => 'Other expenses', 'type' => 'expense', 'normal_balance' => 'debit', 'is_group' => true, 'system_key' => null],
    ['code' => '5301', 'parent' => '53', 'name_ar' => 'العمولات والمصاريف البنكية', 'name_en' => 'Bank charges and commissions', 'type' => 'expense', 'normal_balance' => 'debit', 'is_group' => false, 'system_key' => null],
    ['code' => '5302', 'parent' => '53', 'name_ar' => 'فروق التقريب', 'name_en' => 'Rounding differences', 'type' => 'expense', 'normal_balance' => 'debit', 'is_group' => false, 'system_key' => 'rounding'],
];
