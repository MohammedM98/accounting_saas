<?php

namespace App\Modules\Accounting\Policies;

use App\Modules\Core\Models\User;
use App\Modules\Core\Policies\Policy;

/**
 * The reports under /api/v1/reports/ (the general ledger of S2-09, then PK-09's): read on reports.view,
 * write nothing. A report has no model, so AppServiceProvider defines the 'reports' gate on view().
 */
final class ReportPolicy extends Policy
{
    public function view(User $user): bool
    {
        return $this->allows($user, 'reports.view');
    }
}
