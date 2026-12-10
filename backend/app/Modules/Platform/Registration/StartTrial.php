<?php

namespace App\Modules\Platform\Registration;

use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Platform\Services\SubscriptionService;

/** The registration part of PK-10 (config/registration.php): the new company's trial, in the registration's transaction. */
final class StartTrial
{
    public function __construct(private readonly SubscriptionService $subscriptions) {}

    public function __invoke(Tenant $tenant, User $owner): void
    {
        $this->subscriptions->startTrial($tenant);
    }
}
