<?php

// The names of the rows registration seeds for every new company (database section 7, PK-01 and PK-02).
return [
    'currencies' => [
        'ILS' => ['name_ar' => 'شيكل', 'name_en' => 'Israeli New Shekel', 'symbol' => '₪'],
        'USD' => ['name_ar' => 'دولار أمريكي', 'name_en' => 'US Dollar', 'symbol' => '$'],
        'JOD' => ['name_ar' => 'دينار أردني', 'name_en' => 'Jordanian Dinar', 'symbol' => 'د.أ'],
    ],
    'branch' => ['code' => 'MAIN', 'name' => 'الفرع الرئيسي'],
    // The four fixed roles (plan section A6), in the order of conventions C5.
    'roles' => ['owner' => 'مالك', 'accountant' => 'محاسب', 'data_entry' => 'مدخل بيانات', 'viewer' => 'مشاهد'],
];
