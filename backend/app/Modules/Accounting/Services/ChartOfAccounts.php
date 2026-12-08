<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Account;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use LogicException;

/**
 * A part of config/registration.php: a new company's chart of accounts (Palestine), the 52 rows of
 * database/data/chart_of_accounts_ps.php, written inside the registration's transaction as the new
 * company, parents before children, level from the tree, every account open to any currency. Each is
 * written through the model, so each writes its audit row (R-11).
 */
final class ChartOfAccounts
{
    public function __invoke(Tenant $tenant, User $owner): void
    {
        /** @var list<array{code: string, parent: string|null, name_ar: string, name_en: string, type: string, normal_balance: string, is_group: bool, system_key: string|null}> $rows */
        $rows = require database_path('data/chart_of_accounts_ps.php');

        $written = []; // code => the account, so a child finds its parent
        foreach ($rows as $row) {
            $parent = $row['parent'] === null ? null : ($written[$row['parent']]
                ?? throw new LogicException("chart_of_accounts_ps.php: {$row['code']} comes before its parent {$row['parent']}."));
            $written[$row['code']] = Account::create([
                ...array_diff_key($row, ['parent' => true]),
                'parent_id' => $parent?->id,
                'level' => $parent === null ? 1 : $parent->level + 1,
            ]);
        }
    }
}
