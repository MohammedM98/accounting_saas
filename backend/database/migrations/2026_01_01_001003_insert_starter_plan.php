<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/*
| Decision 96: every database starts with the registration plan starter «باقة البداية», and every
| company without a subscription row gets a trial on it from the moment this runs, for its trial_days.
| DB::table, not the models: no company scope, no audit row, and safe against later model changes.
| Running it again inserts nothing twice. chunkById, not chunk: each batch leaves the query's result,
| so an offset would skip the next companies.
*/
return new class extends Migration
{
    /** Companies written per insert; a test sets it lower to cross a batch. */
    public int $batch = 500;

    public function up(): void
    {
        $now = Carbon::now();

        DB::table('plans')->insertOrIgnore(['code' => 'starter', 'name_ar' => 'باقة البداية', 'price_monthly' => '20.0000',
            'price_yearly' => '200.0000', 'currency_code' => 'USD', 'max_users' => 5, 'max_branches' => 3, 'trial_days' => 14,
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $plan = DB::table('plans')->where('code', 'starter')->sole(['id', 'trial_days']);

        DB::table('tenants')->whereNotExists(fn ($q) => $q->from('subscriptions')->whereColumn('subscriptions.tenant_id', 'tenants.id'))
            ->select('id', 'timezone')->chunkById($this->batch, function ($tenants) use ($plan, $now) {
                DB::table('subscriptions')->insert($tenants->map(fn ($t) => [
                    'tenant_id' => $t->id, 'plan_id' => $plan->id, 'status' => 'trial', 'starts_at' => $now,
                    // The last covered day is today + trial_days in the company's time zone; the trial ends
                    // at the local midnight after it (the rule of CurrentSubscription, PK-10 section 1).
                    'trial_ends_at' => $now->copy()->setTimezone($t->timezone)->startOfDay()->addDays($plan->trial_days + 1)->utc(),
                    'is_current' => true, 'created_at' => $now, 'updated_at' => $now,
                ])->all());
            });
    }

    /** Nothing: rolling back the tables' migrations drops the rows; history is never deleted on its own. */
    public function down(): void {}
};
