<?php

namespace App\Modules\Platform\Enums;

/** subscriptions.status (database section 3). Expired and suspended (unpaid) make the company read-only. */
enum SubscriptionStatus: string
{
    case Trial = 'trial';
    case Active = 'active';
    case Expired = 'expired';
    case Suspended = 'suspended';
}
