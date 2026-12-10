<?php

namespace App\Modules\Platform\Console;

use App\Modules\Core\Models\User;
use App\Modules\Core\Services\SessionTerminator;
use App\Support\AuditLogger;
use App\Support\Rules\PasswordRule;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

/**
 * php artisan platform:owner {email} {--replace} (PK-10 section 1, SB-12): the only way to create the
 * one platform owner (is_platform_owner = 1, no company); there is no route. The password is typed at
 * the prompt twice, never on the command line, and follows PasswordRule. The same email resets the
 * password and ends the platform owner's sessions; another email while a platform owner exists is
 * refused unless --replace, which moves the one row to it and clears its two-factor. Each run writes a platform audit row
 * (created or updated) with the email only.
 */
final class CreatePlatformOwner extends Command
{
    protected $signature = 'platform:owner {email : The platform owner\'s email} {--replace : Move the platform owner to this email}';

    protected $description = 'Create the one platform owner, or reset their password (typed at the prompt)';

    public function handle(AuditLogger $audit, SessionTerminator $sessions): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        if (Validator::make(['email' => $email], ['email' => ['required', 'email:rfc', 'max:191']])->fails()) {
            return $this->refuse('The email is not valid.');
        }
        $owner = User::forSignIn()->where('is_platform_owner', true)->first();
        if ($owner !== null && $owner->email !== $email && ! $this->option('replace')) {
            return $this->refuse("A platform owner exists ({$owner->email}). Pass --replace to move them to {$email}.");
        }
        if (User::forSignIn()->where('email', $email)->where('is_platform_owner', false)->exists()) {
            return $this->refuse('A company user already has this email.');
        }

        $password = (string) $this->secret('Password');
        if (! hash_equals($password, (string) $this->secret('Password again'))) {
            return $this->refuse('The two passwords differ.');
        }
        if (Validator::make(['password' => $password], ['password' => ['required', new PasswordRule]])->fails()) {
            return $this->refuse('The password needs at least 10 characters with letters and numbers, at most 72 bytes.');
        }

        DB::transaction(function () use ($owner, $email, $password, $audit, $sessions) {
            $hash = Hash::make($password);
            if ($owner === null) {
                // The model refuses a row without a company (BelongsToTenant); allow-listed in tests/Arch/allow-list.php.
                $id = DB::table('users')->insertGetId(['tenant_id' => null, 'is_platform_owner' => true, 'name' => 'مالك المنصة',
                    'email' => $email, 'password' => $hash, 'email_verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
                $audit->platformEvent('created', User::forSignIn()->findOrFail($id), null, ['email' => $email]);

                return;
            }
            // A new person (--replace) sets up their own two-factor: the old one's would lock them out.
            $twoFactor = $owner->email === $email ? []
                : ['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null];
            User::forSignIn()->whereKey($owner->id)->update(['email' => $email, 'password' => $hash,
                'failed_login_count' => 0, 'locked_until' => null, ...$twoFactor]);
            $sessions->endAll($owner);
            $audit->platformEvent('updated', $owner, $owner->email === $email ? null : ['email' => $owner->email],
                ['email' => $email, 'action' => 'password_changed']);
        });
        $this->info($owner === null ? "Platform owner {$email} created." : "Platform owner {$email} updated.");

        return self::SUCCESS;
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
