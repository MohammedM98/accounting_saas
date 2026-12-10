<?php

namespace App\Modules\Platform\Jobs;

use App\Modules\Platform\Services\SubscriptionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Every hour (routes/console.php): every trial and paid period past its end becomes expired
 * (SubscriptionService::expireDue). Carries no company: it reads every company through forPlatform.
 */
final class ExpireSubscriptions implements ShouldQueue
{
    use Queueable;

    public function handle(SubscriptionService $subscriptions): void
    {
        $subscriptions->expireDue();
    }
}
