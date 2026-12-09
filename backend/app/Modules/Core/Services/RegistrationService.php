<?php

namespace App\Modules\Core\Services;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Notifications\VerifyEmail;
use App\Support\Exceptions\ApiException;
use App\Support\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A company registers itself (S1-02, database section 7): one transaction writes the company, then,
 * as that company, its currencies, its default branch, its four roles (CompanyRoles), its owner with
 * the role owner and every part of config/registration.php. A failure anywhere leaves no row. Then the owner is signed in and the
 * verification email is queued, after the commit.
 */
final class RegistrationService
{
    /** The currencies every company starts with, and their decimal places; the chosen one is the base. */
    public const CURRENCIES = ['ILS' => 2, 'USD' => 2, 'JOD' => 3];

    /**
     * @param  array<string, mixed>  $company  name, legal_name, tax_number, base_currency_code
     * @param  array<string, mixed>  $user  name, email, phone, password
     */
    public function register(array $company, array $user): User
    {
        if (! array_key_exists($company['base_currency_code'] ?? null, self::CURRENCIES)) {
            throw new InvalidArgumentException('The base currency must be one of '.implode(', ', array_keys(self::CURRENCIES)).'.');
        }

        try {
            $owner = DB::transaction(function () use ($company, $user): User {
                $tenant = Tenant::create($company)->refresh(); // the table's defaults (PS, ar, active)

                return app(TenantContext::class)->run($tenant->id, fn () => $this->seed($tenant, $user));
            });
        } catch (UniqueConstraintViolationException $e) {
            // Two registrations with one email at once: the form's check passed for both, the key refuses one.
            if (! str_contains($e->getMessage(), 'users_email_unique')) {
                throw $e;
            }
            throw new ApiException('email_taken', 422, ['user.email' => [__('errors.email_taken', [], 'ar')]]);
        }

        // Signed in through the cookie session (a client that is not the frontend has none to keep).
        $guard = Auth::guard('web');
        $guard->login($owner);
        // A remember-me cookie left by an earlier user of this browser must not sign them back in later, as SignInService does.
        $guard->getCookieJar()->queue($guard->getCookieJar()->forget($guard->getRecallerName()));
        if (request()->hasSession()) {
            request()->session()->forget(SignInService::PENDING); // another user's waiting two-factor sign-in, as SignInService does
            request()->session()->regenerate();
        }

        // The company is stored: a failure to queue the email is reported, not answered; the owner can ask again.
        rescue(fn () => $owner->notify(new VerifyEmail));

        return $owner;
    }

    /** @param  array<string, mixed>  $user */
    private function seed(Tenant $tenant, array $user): User
    {
        foreach (self::CURRENCIES as $code => $places) {
            /** @var array{name_ar: string, name_en: string, symbol: string} $names */
            $names = __("seed.currencies.{$code}", [], 'ar');
            Currency::create([...$names, 'code' => $code, 'decimal_places' => $places, 'is_base' => $code === $tenant->base_currency_code]);
        }

        /** @var array{code: string, name: string} $branch */
        $branch = __('seed.branch', [], 'ar');
        $branch = Branch::create([...$branch, 'is_default' => true]);

        // Before the owner: the users check refuses a company user without a role (PK-02).
        $role = app(CompanyRoles::class)->seed($tenant);

        $owner = new User($user);
        $owner->branch_id = $branch->id;
        $owner->role_id = $role->id;
        $owner->is_owner = true;
        $owner->save();
        $owner->setRelation('tenant', $tenant);

        /** @var list<class-string> $parts */
        $parts = config('registration.parts', []);
        foreach ($parts as $part) {
            app($part)($tenant, $owner);
        }

        return $owner;
    }
}
