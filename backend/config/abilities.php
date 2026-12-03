<?php

/*
| The one list of abilities and the role matrix of conventions C5 (docs/conventions.md), in the
| table's order. Read through App\Modules\Core\Abilities; tests/Unit/Core/AbilitiesTest.php keeps it
| equal to the C5 table. CompanyRoles seeds a new company from it, and PK-02's migration seeded the
| companies that existed then; a later change to the matrix comes with its own migration for the
| companies already registered (docs/packages/PK-02.md section 7, point 1). PK-02's migration reads
| this file as it stands when it runs, so such a migration writes its rows with insertOrIgnore: a
| database that jumps both migrations at once already has them.
*/

$views = ['accounts.view', 'journal.view', 'partners.view', 'invoices.view', 'vouchers.view', 'cheques.view'];
$documents = ['invoices.create', 'invoices.approve', 'vouchers.create', 'vouchers.post', 'cheques.manage'];
$books = ['accounts.manage', 'cost-centers.manage', 'currencies.manage', 'periods.manage', 'periods.lock', 'taxes.manage',
    'cash-accounts.manage', 'journal.create', 'journal.post', 'journal.reverse', 'vouchers.reverse', 'partners.manage'];

$all = ['users.manage', 'roles.view', 'branches.manage', 'settings.manage', 'subscription.manage', 'data.export',
    'audit.view', 'data.import', ...$books, ...$documents, ...$views, 'reports.view'];

/** @param  list<string>  $held */
$inOrder = fn (array $held): array => array_values(array_intersect($all, $held));

return [
    'abilities' => $all,
    'roles' => [
        'owner' => $all,
        'accountant' => $inOrder(['audit.view', 'data.import', ...$books, ...$documents, ...$views, 'reports.view']),
        'data_entry' => $inOrder([...$documents, 'partners.view', 'invoices.view', 'vouchers.view', 'cheques.view']),
        'viewer' => $inOrder([...$views, 'reports.view']),
    ],
];
