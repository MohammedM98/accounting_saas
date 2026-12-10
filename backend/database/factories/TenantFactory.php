<?php

namespace Database\Factories;

use App\Modules\Core\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * The other columns take the table's defaults (PS, ILS, ar, Asia/Hebron, active). A company created
 * here has the trial a company had before PK-10 (decision 96's migration): 14 days on starter from now,
 * written with DB::table and no audit row, so its writes are not refused as read-only (V-33, decision
 * 98); withoutSubscription() leaves it with no row, as a test of the subscriptions themselves needs.
 *
 * @extends Factory<Tenant>
 */
class TenantFactory extends Factory
{
    protected $model = Tenant::class;

    public function definition(): array
    {
        return ['name' => fake()->company()];
    }

    /** Set here, the trial is written before any callback a test adds, so it finds the company as production leaves it. */
    public function configure(): static
    {
        return $this->afterCreating(function (Tenant $tenant) {
            $plan = DB::table('plans')->where('code', 'starter')->sole(['id', 'trial_days']);
            $timezone = DB::table('tenants')->where('id', $tenant->id)->value('timezone'); // the column's default is not on the model
            $now = now();
            DB::table('subscriptions')->insert(['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'status' => 'trial',
                'starts_at' => $now, 'trial_ends_at' => $now->copy()->setTimezone($timezone)->startOfDay()->addDays($plan->trial_days + 1)->utc(),
                'is_current' => true, 'created_at' => $now, 'updated_at' => $now]);
        });
    }

    /** No subscription row: the factory's trial, written with no audit row, is taken away again. */
    public function withoutSubscription(): static
    {
        return $this->afterCreating(fn (Tenant $tenant) => DB::table('subscriptions')->where('tenant_id', $tenant->id)->delete());
    }
}
