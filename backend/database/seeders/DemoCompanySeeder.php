<?php

namespace Database\Seeders;

use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Support\Rules\PasswordRule;
use Illuminate\Database\Seeder;
use Illuminate\Support\Env;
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

    public function run(RegistrationService $registration): void
    {
        if (app()->isProduction() || User::forSignIn()->where('email', self::EMAIL)->exists()) {
            return;
        }

        $password = Env::get('DEMO_PASSWORD');
        if (! is_string($password) || Validator::make(['password' => $password], ['password' => new PasswordRule])->fails()) {
            $password = Str::password(24);
            $this->command?->warn('DEMO_PASSWORD is not set or too weak: the demo owner has a random password.');
        }

        $registration->register(
            ['name' => 'شركة النور التجريبية', 'legal_name' => 'شركة النور التجريبية م.خ.م', 'tax_number' => '562000000', 'base_currency_code' => 'ILS'],
            ['name' => 'مالك الشركة التجريبية', 'email' => self::EMAIL, 'phone' => '0590000000', 'password' => $password],
        );
    }
}
