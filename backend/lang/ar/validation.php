<?php

// Field messages of Laravel's validation rules in Arabic. Only the rules given here; the rest are still
// answered by the framework's English lines.
return [
    // Letters outside English are refused in an email: the database matches "sámi@" to "sami@", the
    // per-email limits of SB-05 would not (finding 3 of docs/review/audit-pk00-pk04/report.md).
    'custom' => [
        'email' => ['ascii' => 'اكتب البريد الإلكتروني بحروف إنجليزية فقط'],
        // The order of a range, as every list and report asks it (filter.date_from, filter.date_to).
        'filter' => ['date_to' => ['after_or_equal' => 'تاريخ النهاية قبل تاريخ البداية']],
        'user' => ['email' => ['ascii' => 'اكتب البريد الإلكتروني بحروف إنجليزية فقط']], // user.email of the register form
    ],
];
