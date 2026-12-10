<?php

namespace App\Modules\Platform\Enums;

/** subscriptions.billing_cycle (database section 3); NULL during a trial. */
enum BillingCycle: string
{
    case Monthly = 'monthly';
    case Yearly = 'yearly';
}
