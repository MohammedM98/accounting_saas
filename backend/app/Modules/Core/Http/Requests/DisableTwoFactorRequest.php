<?php

namespace App\Modules\Core\Http\Requests;

use App\Modules\Core\Models\TenantSetting;
use App\Support\TenantContext;

/**
 * Turning two-factor off (S1-07): while the company requires it (SB-07, owner's decision 6) the call
 * is refused with 403 forbidden before the current password is checked, so a turn-off that cannot
 * succeed never counts toward the lock (decision 54). Otherwise it asks the current password.
 */
final class DisableTwoFactorRequest extends CurrentPasswordRequest
{
    public function authorize(): bool
    {
        return ! (app(TenantContext::class)->has() && TenantSetting::valueOf('require_two_factor') === true);
    }
}
