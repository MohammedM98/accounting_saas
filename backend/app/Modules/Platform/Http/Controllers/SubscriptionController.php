<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\Resources\EmailSentResource;
use App\Modules\Core\Models\User;
use App\Modules\Platform\Http\Requests\RenewalRequest;
use App\Modules\Platform\Http\Resources\SubscriptionPageResource;
use App\Modules\Platform\Models\Subscription;
use App\Modules\Platform\Queries\SubscriptionPage;
use App\Modules\Platform\Services\RenewalRequests;
use Illuminate\Container\Attributes\CurrentUser;

/**
 * The company's own subscription (S5-01), on subscription.manage. Both routes stay open while the
 * company is read-only: a GET is a read, and the request is on config/read_only_exempt.php (V-33).
 */
final class SubscriptionController extends Controller
{
    public function show(): SubscriptionPageResource
    {
        $this->authorize('manage', Subscription::class);

        // Built after the check: it reads the company, which the platform owner has none of (403, not 500).
        return new SubscriptionPageResource(app(SubscriptionPage::class));
    }

    public function renewalRequest(RenewalRequest $request, #[CurrentUser] User $user, RenewalRequests $requests): EmailSentResource
    {
        $this->authorize('manage', Subscription::class);
        /** @var array{plan_id: int|string, billing_cycle: string, message?: string|null} $data */
        $data = $request->validated();
        $requests->send($user, $data);

        return new EmailSentResource(null);
    }
}
