<?php

/*
| The platform owner's settings (PK-10). default_plan and billing_currencies are written here and never
| read from the environment, so no setting can point registration at a missing plan: starter is
| inserted by a migration (decision 96). The contact details and payment instructions are shown to
| companies on S5-01 and stay empty until the owner gives them.
*/

return [
    'default_plan' => 'starter',
    'billing_currencies' => ['USD'],
    'contact' => [
        'email' => env('PLATFORM_CONTACT_EMAIL') ?: null,
        'phone' => env('PLATFORM_CONTACT_PHONE') ?: null,
    ],
    'payment_instructions' => env('PLATFORM_PAYMENT_INSTRUCTIONS') ?: null,
];
