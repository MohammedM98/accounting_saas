<?php

namespace App\Modules\Core\Settings;

use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Models\User;

/**
 * A part of config/registration.php: a new company's three default settings, written inside the
 * registration's transaction as the new company, each through the model, so each writes its audit
 * row (R-11). The default branch is the owner's, which registration has just made the default.
 */
final class DefaultSettings
{
    public function __invoke(Tenant $tenant, User $owner): void
    {
        foreach (['fiscal_year_start_month' => 1, 'require_two_factor' => false, 'default_branch_id' => $owner->branch_id] as $key => $value) {
            TenantSetting::create(['key' => $key, 'value' => $value]);
        }
    }
}
