<?php

namespace App\Modules\Platform\Services;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\User;
use App\Modules\Platform\Models\Plan;
use App\Modules\Platform\Models\Subscription;
use App\Support\Exceptions\ApiException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The platform owner's plans (S5-07; PK-10 section 1). The code and the currency are fixed once a
 * subscription of any company uses the plan, read through Subscription::forPlatform() under the plan's
 * lock (ReferenceGuard counts inside one company); the registration plan (config/platform.php
 * default_plan) is never switched off or deleted, keeps its code and at least one trial day (a trial of
 * 0 days would make a new company read-only at once); a used plan is never deleted (R-12), the restrict
 * key behind the check. Plan is Audited as the platform's: each change writes its one platform row, so
 * nothing here writes platformEvent (it would double the row).
 */
final class PlanService
{
    /** @param array{code: string, name_ar: string, price_monthly: string, price_yearly: string, currency_code: string, max_users: int|null, max_branches: int|null, trial_days: int} $data */
    public function create(array $data): Plan
    {
        return self::uniqueCode(fn () => Plan::query()->create($data));
    }

    /**
     * The same body as create; the plan as saved, with over_limit_count: the companies on the plan whose
     * active users or branches exceed its limits now (a lower limit removes no one, V-32 refuses more).
     *
     * @param  array{code: string, name_ar: string, price_monthly: string, price_yearly: string, currency_code: string, max_users: int|null, max_branches: int|null, trial_days: int}  $data
     * @return array{plan: Plan, over_limit_count: int}
     */
    public function update(Plan $plan, array $data): array
    {
        return DB::transaction(function () use ($plan, $data): array {
            $locked = Plan::query()->lockForUpdate()->findOrFail($plan->id);
            $errors = [];
            $fixed = array_filter(['code', 'currency_code'], fn (string $field) => $data[$field] !== $locked->{$field});
            if ($fixed !== [] && self::isUsed($locked)) {
                foreach ($fixed as $field) {
                    $errors[$field] = 'plan_used';
                }
            }
            if (self::isDefault($locked) && $data['code'] !== $locked->code) {
                $errors['code'] = 'registration_plan'; // the stronger reason: never, used or not
            }
            if (self::isDefault($locked) && $data['trial_days'] < 1) {
                $errors['trial_days'] = 'registration_plan_trial';
            }
            if ($errors !== []) {
                throw new ApiException('validation_failed', 422, array_map(fn (string $key) => [__("errors.{$key}", [], 'ar')], $errors));
            }
            self::uniqueCode(fn () => $locked->fill($data)->save());

            return ['plan' => $locked, 'over_limit_count' => self::overLimitCount($locked)];
        });
    }

    public function deactivate(Plan $plan): Plan
    {
        return $this->setActive($plan, false);
    }

    public function activate(Plan $plan): Plan
    {
        return $this->setActive($plan, true);
    }

    /** Only a plan no subscription row of any company ever pointed at: else 409 has_history (R-12). */
    public function delete(Plan $plan): void
    {
        DB::transaction(function () use ($plan): void {
            $locked = Plan::query()->lockForUpdate()->findOrFail($plan->id);
            self::refuseDefault($locked);
            if (self::isUsed($locked)) {
                throw new ApiException('has_history', 409);
            }
            $locked->delete();
        });
    }

    private function setActive(Plan $plan, bool $active): Plan
    {
        return DB::transaction(function () use ($plan, $active): Plan {
            $locked = Plan::query()->lockForUpdate()->findOrFail($plan->id);
            if (! $active) {
                self::refuseDefault($locked);
            }
            $locked->is_active = $active;
            $locked->save();

            return $locked;
        });
    }

    /**
     * Two saves of one code at once both pass the form's unique check; the key refuses the second as the form would.
     *
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     */
    private static function uniqueCode(callable $write): mixed
    {
        try {
            return $write();
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'plans_code_unique')) {
                throw $e;
            }
            throw new ApiException('validation_failed', 422, ['code' => [__('validation.unique', ['attribute' => 'code'])]]);
        }
    }

    /** The plan new companies register on (database section 7): a configuration value, no column. */
    public static function isDefault(Plan $plan): bool
    {
        return $plan->code === config('platform.default_plan');
    }

    private static function refuseDefault(Plan $plan): void
    {
        if (self::isDefault($plan)) {
            throw new ApiException('validation_failed', 422, ['plan' => [__('errors.registration_plan', [], 'ar')]]);
        }
    }

    private static function isUsed(Plan $plan): bool
    {
        return Subscription::forPlatform()->where('plan_id', $plan->id)->exists();
    }

    /** The companies whose current row is on $plan and whose active users or branches exceed its limits. */
    private static function overLimitCount(Plan $plan): int
    {
        if ($plan->max_users === null && $plan->max_branches === null) {
            return 0;
        }
        $active = fn (string $model) => $model::forPlatform()->selectRaw('count(*)')
            ->whereColumn('tenant_id', 'subscriptions.tenant_id')->where('is_active', true);

        return Subscription::forPlatform()->where('plan_id', $plan->id)->where('is_current', true)
            ->where(function ($q) use ($plan, $active) {
                if ($plan->max_users !== null) {
                    $q->orWhere($active(User::class), '>', $plan->max_users);
                }
                if ($plan->max_branches !== null) {
                    $q->orWhere($active(Branch::class), '>', $plan->max_branches);
                }
            })->count();
    }
}
