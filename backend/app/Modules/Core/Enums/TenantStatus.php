<?php

namespace App\Modules\Core\Enums;

/** tenants.status (database section 3). Suspended: blocked by the platform owner, nobody signs in. */
enum TenantStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
}
