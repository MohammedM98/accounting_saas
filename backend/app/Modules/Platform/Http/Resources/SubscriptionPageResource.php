<?php

namespace App\Modules\Platform\Http\Resources;

use App\Modules\Platform\Enums\SubscriptionStatus;
use App\Modules\Platform\Models\Plan;
use App\Modules\Platform\Models\Subscription;
use App\Modules\Platform\Queries\SubscriptionPage;
use App\Modules\Platform\Services\CurrentSubscription;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The answer of GET /api/v1/subscription (S5-01 part 5). Moments are UTC, ISO 8601; prices are
 * four-decimal strings. The notes of a row are the platform owner's and never appear (SB-08).
 * trial_days_left is a trial's only, as GET /api/v1/me gives it; days_left is a paid period's
 * (0 once past its end), null for a trial or a row without a paid end. ends_on is the last covered day
 * and suspended_on the suspension's day, Y-m-d in the company's time zone, so the screen computes no date.
 */
final class SubscriptionPageResource extends JsonResource
{
    public function __construct(private readonly SubscriptionPage $page)
    {
        parent::__construct($page);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $c = $this->page->current;
        $subscriptions = app(CurrentSubscription::class);
        $tz = $this->page->timezone;
        $days = $c === null ? null : $subscriptions->daysLeft($c, $tz);
        $trial = $c?->status === SubscriptionStatus::Trial;

        return [
            'current' => $c === null ? null : [
                'status' => $c->status->value,
                'billing_cycle' => $c->billing_cycle?->value,
                'starts_at' => $c->starts_at->toIso8601ZuluString(),
                'trial_ends_at' => $c->trial_ends_at?->toIso8601ZuluString(),
                'current_period_ends_at' => $c->current_period_ends_at?->toIso8601ZuluString(),
                'ends_on' => $subscriptions->lastDay($c, $tz)?->toDateString(),
                'suspended_at' => $c->suspended_at?->toIso8601ZuluString(),
                'suspended_on' => CurrentSubscription::suspendedOn($c, $tz),
                'trial_days_left' => $trial ? $days : null,
                'days_left' => ! $trial && $c->current_period_ends_at !== null ? $days : null,
                'plan' => self::plan($c->plan),
            ],
            'usage' => ['users_count' => $this->page->usersCount, 'branches_count' => $this->page->branchesCount],
            'plans' => $this->page->plans->map(self::plan(...))->all(),
            'history' => $this->page->history->map(fn (Subscription $s) => [
                'id' => $s->id,
                'status' => $s->status->value,
                'billing_cycle' => $s->billing_cycle?->value,
                'starts_at' => $s->starts_at->toIso8601ZuluString(),
                'trial_ends_at' => $s->trial_ends_at?->toIso8601ZuluString(),
                'current_period_ends_at' => $s->current_period_ends_at?->toIso8601ZuluString(),
                'ends_on' => $subscriptions->lastDay($s, $tz)?->toDateString(),
                'plan' => ['id' => $s->plan->id, 'name_ar' => $s->plan->name_ar],
            ])->all(),
            'contact' => [
                'email' => config('platform.contact.email'),
                'phone' => config('platform.contact.phone'),
                'payment_instructions' => config('platform.payment_instructions'),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function plan(Plan $p): array
    {
        return ['id' => $p->id, 'code' => $p->code, 'name_ar' => $p->name_ar, 'price_monthly' => $p->price_monthly,
            'price_yearly' => $p->price_yearly, 'currency_code' => $p->currency_code, 'max_users' => $p->max_users,
            'max_branches' => $p->max_branches, 'trial_days' => $p->trial_days];
    }
}
