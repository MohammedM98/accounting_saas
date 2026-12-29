<?php

// The words of Support\AmountInWords (docs/packages/PK-07.md section 1, owner's decision 41): an amount as it is
// written on a printed invoice. 'm' counts a masculine noun and 'f' a feminine one, as Arabic numbers do. A noun has
// its form for one, for two, for two before the noun it is annexed to, for 3 to 10, for 11 to 99 and for whole hundreds.
return [
    'frame' => 'فقط :words لا غير',
    'and' => ' و',
    'zero' => 'صفر',
    'ones' => [
        'm' => [1 => 'واحد', 'اثنان', 'ثلاثة', 'أربعة', 'خمسة', 'ستة', 'سبعة', 'ثمانية', 'تسعة', 'عشرة', 'أحد عشر', 'اثنا عشر', 'ثلاثة عشر',
            'أربعة عشر', 'خمسة عشر', 'ستة عشر', 'سبعة عشر', 'ثمانية عشر', 'تسعة عشر'],
        'f' => [1 => 'إحدى', 'اثنتان', 'ثلاث', 'أربع', 'خمس', 'ست', 'سبع', 'ثماني', 'تسع', 'عشر', 'إحدى عشرة', 'اثنتا عشرة', 'ثلاث عشرة',
            'أربع عشرة', 'خمس عشرة', 'ست عشرة', 'سبع عشرة', 'ثماني عشرة', 'تسع عشرة'],
    ],
    // Eight before «و» and the tens: «ثمانٍ وعشرون أغورة».
    'eight_and' => ['m' => 'ثمانية', 'f' => 'ثمانٍ'],
    'tens' => [2 => 'عشرون', 'ثلاثون', 'أربعون', 'خمسون', 'ستون', 'سبعون', 'ثمانون', 'تسعون'],
    'hundreds' => [1 => 'مئة', 'مئتان', 'ثلاثمئة', 'أربعمئة', 'خمسمئة', 'ستمئة', 'سبعمئة', 'ثمانمئة', 'تسعمئة'],
    'two_hundred_of' => 'مئتا',
    // By the power of a thousand.
    'scales' => [
        1 => ['one' => 'ألف', 'two' => 'ألفان', 'two_of' => 'ألفا', 'few' => 'آلاف', 'many' => 'ألفاً', 'hundred' => 'ألف'],
        2 => ['one' => 'مليون', 'two' => 'مليونان', 'two_of' => 'مليونا', 'few' => 'ملايين', 'many' => 'مليوناً', 'hundred' => 'مليون'],
        3 => ['one' => 'مليار', 'two' => 'ملياران', 'two_of' => 'مليارا', 'few' => 'مليارات', 'many' => 'ملياراً', 'hundred' => 'مليار'],
        4 => ['one' => 'تريليون', 'two' => 'تريليونان', 'two_of' => 'تريليونا', 'few' => 'تريليونات', 'many' => 'تريليوناً', 'hundred' => 'تريليون'],
    ],
    // The currencies whose sub-unit has a name; places as RegistrationService seeds them. Any other takes its Arabic name and its fraction in digits.
    'currencies' => [
        'ILS' => ['places' => 2,
            'unit' => ['gender' => 'm', 'one' => 'شيكل واحد', 'two' => 'شيكلان', 'few' => 'شواكل', 'many' => 'شيكلاً', 'hundred' => 'شيكل'],
            'sub' => ['gender' => 'f', 'one' => 'أغورة واحدة', 'two' => 'أغورتان', 'few' => 'أغورات', 'many' => 'أغورة', 'hundred' => 'أغورة']],
        'USD' => ['places' => 2,
            'unit' => ['gender' => 'm', 'one' => 'دولار واحد', 'two' => 'دولاران', 'few' => 'دولارات', 'many' => 'دولاراً', 'hundred' => 'دولار'],
            'sub' => ['gender' => 'm', 'one' => 'سنت واحد', 'two' => 'سنتان', 'few' => 'سنتات', 'many' => 'سنتاً', 'hundred' => 'سنت']],
        'JOD' => ['places' => 3,
            'unit' => ['gender' => 'm', 'one' => 'دينار واحد', 'two' => 'ديناران', 'few' => 'دنانير', 'many' => 'ديناراً', 'hundred' => 'دينار'],
            'sub' => ['gender' => 'm', 'one' => 'فلس واحد', 'two' => 'فلسان', 'few' => 'فلوس', 'many' => 'فلساً', 'hundred' => 'فلس']],
    ],
];
