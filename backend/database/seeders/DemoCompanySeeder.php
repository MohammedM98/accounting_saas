<?php

namespace Database\Seeders;

use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Modules\Platform\Enums\BillingCycle;
use App\Modules\Platform\Models\Plan;
use App\Modules\Platform\Services\SubscriptionService;
use App\Support\Rules\PasswordRule;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * The demo company for local work, Playwright and the walkthroughs (docs/tests.md section 10), built
 * through the services like any company. PK-01 registers it; later packages grow it. The owner's
 * password comes from DEMO_PASSWORD, never from this file; without it, or when the password rule
 * refuses it, the password is random. Never in production; a second run adds nothing.
 */
final class DemoCompanySeeder extends Seeder
{
    public const EMAIL = 'owner@demo.test';

    public function run(RegistrationService $registration, SubscriptionService $subscriptions): void
    {
        if (app()->isProduction() || User::forSignIn()->where('email', self::EMAIL)->exists()) {
            return;
        }

        $password = Env::get('DEMO_PASSWORD');
        if (! is_string($password) || Validator::make(['password' => $password], ['password' => new PasswordRule])->fails()) {
            $password = Str::password(24);
            $this->command?->warn('DEMO_PASSWORD is not set or too weak: the demo owner has a random password.');
        }

        // One transaction: a failed paid period leaves no demo company, so the next run builds it whole.
        DB::transaction(function () use ($registration, $subscriptions, $password) {
            $this->build($registration, $subscriptions, $password);
        });
    }

    private function build(RegistrationService $registration, SubscriptionService $subscriptions, string $password): void
    {
        $owner = $registration->register(
            ['name' => 'شركة النور التجريبية', 'legal_name' => 'شركة النور التجريبية م.خ.م', 'tax_number' => '562000000', 'base_currency_code' => 'ILS'],
            ['name' => 'مالك الشركة التجريبية', 'email' => self::EMAIL, 'phone' => '0590000000', 'password' => $password],
        );

        // A yearly paid period on starter, so the walkthroughs never meet V-33 (decision 96).
        $tenant = Tenant::findOrFail($owner->tenant_id);
        $subscriptions->recordPaidPeriod($tenant, ['plan_id' => Plan::query()->where('code', 'starter')->sole()->id,
            'billing_cycle' => BillingCycle::Yearly->value,
            'current_period_ends_at' => Carbon::now($tenant->timezone)->addYearNoOverflow()->subDay()->format('Y-m-d'),
            'notes' => 'الشركة التجريبية']);
    }
}
