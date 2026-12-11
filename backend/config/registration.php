<?php

use App\Modules\Accounting\Services\ChartOfAccounts;
use App\Modules\Accounting\Services\DefaultTaxes;
use App\Modules\Core\Settings\DefaultSettings;
use App\Modules\Platform\Registration\StartTrial;

/*
| The parts a later package adds to registration (database section 7): PK-03 the settings, PK-04 the
| chart of accounts, PK-06 the tax, PK-10 the trial subscription. Each is a class with
| __invoke(Tenant $tenant, User $owner): void, which RegistrationService runs in order, inside the
| registration's transaction and as the new company, after the currencies, the default branch, the
| roles and the owner are written. A part that throws leaves no row of the company. The roles are
| not a part: the owner is written with one, so RegistrationService calls CompanyRoles::seed itself.
*/

return [
    'parts' => [
        DefaultSettings::class, // PK-03: fiscal_year_start_month, require_two_factor, default_branch_id
        ChartOfAccounts::class, // PK-04: the 52 accounts of the seeded chart
        DefaultTaxes::class, // PK-06: VAT16 on vat_output and vat_input, the default of sales and purchases
        StartTrial::class, // PK-10: the trial on the registration plan (config/platform.php default_plan)
    ],
];
