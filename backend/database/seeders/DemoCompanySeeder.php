<?php

namespace Database\Seeders;

use App\Modules\Core\Services\RegistrationService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Env;
use Illuminate\Support\Str;

/**
 * The demo company for local work, Playwright and the walkthroughs (docs/tests.md section 10), built
 * through the services like any company. PK-01 registers it; later packages grow it. The owner's
 * password comes from DEMO_PASSWORD, never from this file; without it the password is random.
 */
final class DemoCompanySeeder extends Seeder
{
    public const EMAIL = 'owner@demo.test';

    public function run(RegistrationService $registration): void
    {
        $password = Env::get('DEMO_PASSWORD');
        if (! is_string($password) || $password === '') {
            $password = Str::password(24);
            $this->command?->warn('DEMO_PASSWORD is not set: the demo owner has a random password.');
        }

        $registration->register(
            ['name' => 'شركة النور التجريبية', 'legal_name' => 'شركة النور التجريبية م.خ.م', 'tax_number' => '562000000', 'base_currency_code' => 'ILS'],
            ['name' => 'مالك الشركة التجريبية', 'email' => self::EMAIL, 'phone' => '0590000000', 'password' => $password],
        );
    }
}
