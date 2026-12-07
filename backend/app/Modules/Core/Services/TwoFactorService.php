<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Models\User;
use App\Support\AuditLogger;
use App\Support\Exceptions\ApiException;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use SensitiveParameter;

/**
 * Two-factor with an authenticator app (S1-05, S1-07): TOTP of 6 digits, a 30-second step and one
 * step of drift either side, a secret of 32 base32 characters, and eight single-use recovery codes.
 * Both are stored encrypted (the User casts) and leave the server only in the answers of start,
 * confirm and regenerate (screens S1, point 5). Every write locks the user's own row and goes by its
 * id through User::forSignIn(), so the platform owner, who has no company, uses it too.
 */
final class TwoFactorService
{
    public const RECOVERY_CODES = 8;

    /** Steps of drift accepted either side of now. */
    private const WINDOW = 1;

    private const STEP_SECONDS = 30;

    public function __construct(private readonly Google2FA $google2fa, private readonly AuditLogger $audit) {}

    /**
     * A new unconfirmed secret, replacing an earlier unconfirmed one. Refused while two-factor is on.
     *
     * @return array{qr_svg: string, setup_key: string}
     */
    public function start(User $user): array
    {
        $secret = DB::transaction(function () use ($user): string {
            $row = $this->lock($user);
            if ($row->two_factor_confirmed_at !== null) {
                throw new ApiException('state_conflict', 409);
            }
            $secret = $this->google2fa->generateSecretKey(32);
            $this->write($row, ['two_factor_secret' => $secret, 'two_factor_recovery_codes' => null]);

            return $secret;
        });

        return ['qr_svg' => $this->qr($user, $secret), 'setup_key' => $secret];
    }

    /**
     * Turns two-factor on with a code of the secret from start, and makes the recovery codes.
     *
     * @return list<string> the eight recovery codes, shown once
     */
    public function confirm(User $user, #[SensitiveParameter] string $code): array
    {
        return DB::transaction(function () use ($user, $code): array {
            $row = $this->lock($user);
            if ($row->two_factor_confirmed_at !== null) {
                throw new ApiException('state_conflict', 409);
            }
            if ($row->two_factor_secret === null || ! $this->checkCode($row, $code)) {
                throw self::invalid('code');
            }
            $codes = $this->newCodes();
            $this->write($row, ['two_factor_recovery_codes' => json_encode($codes), 'two_factor_confirmed_at' => now()]);
            $this->audit->securityEvent('updated', $row, ['action' => 'two_factor_on']);

            return $codes;
        });
    }

    /**
     * Eight new recovery codes; the old ones stop working. Refused while two-factor is off.
     *
     * @return list<string>
     */
    public function regenerate(User $user): array
    {
        return DB::transaction(function () use ($user): array {
            $row = $this->lock($user);
            if ($row->two_factor_confirmed_at === null) {
                throw new ApiException('state_conflict', 409);
            }
            $codes = $this->newCodes();
            $this->write($row, ['two_factor_recovery_codes' => json_encode($codes)]);
            $this->audit->securityEvent('updated', $row, ['action' => 'recovery_codes_regenerated']);

            return $codes;
        });
    }

    /** Clears the three two-factor columns. */
    public function disable(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $row = $this->lock($user);
            $wasOn = $row->two_factor_confirmed_at !== null; // an unconfirmed secret is not logged (section 1)
            $this->write($row, ['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null]);
            if ($wasOn) {
                $this->audit->securityEvent('updated', $row, ['action' => 'two_factor_off']);
            }
        });
    }

    /**
     * Whether $code, or else $recovery, is right for $user with two-factor on. A code is accepted
     * once; a recovery code is removed under the user's row lock.
     */
    public function verify(User $user, #[SensitiveParameter] ?string $code, #[SensitiveParameter] ?string $recovery): bool
    {
        return DB::transaction(function () use ($user, $code, $recovery): bool {
            $row = $this->lock($user);
            if ($row->two_factor_confirmed_at === null || $row->two_factor_secret === null) {
                return false;
            }
            if ($recovery === null) {
                return $code !== null && $this->checkCode($row, $code);
            }

            $codes = json_decode((string) $row->two_factor_recovery_codes, true);
            $typed = Str::lower(trim($recovery));
            foreach (is_array($codes) ? $codes : [] as $i => $stored) {
                if (is_string($stored) && hash_equals($stored, $typed)) {
                    unset($codes[$i]);
                    $this->write($row, ['two_factor_recovery_codes' => json_encode(array_values($codes))]);

                    return true;
                }
            }

            return false;
        });
    }

    public static function invalid(string $field): ApiException
    {
        return new ApiException('two_factor_invalid', 422, [$field => [__('errors.two_factor_invalid', [], 'ar')]]);
    }

    /**
     * A code of the step now or one step either side, not used before: the matched step is marked
     * with an atomic add until the step leaves the window, so a second request with it is refused.
     */
    private function checkCode(User $row, #[SensitiveParameter] string $code): bool
    {
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return false;
        }
        $now = now()->getTimestamp();
        // With an old step of 0, the library answers the step that matched, or false.
        $step = $this->google2fa->verifyKeyNewer((string) $row->two_factor_secret, $code, 0, self::WINDOW, intdiv($now, self::STEP_SECONDS));
        if (! is_int($step)) {
            return false;
        }

        // Keyed by the secret too, so a mark of an old secret does not refuse the new one's code.
        $secret = substr(hash('sha256', (string) $row->two_factor_secret), 0, 16);

        return Cache::add("two-factor-used|{$row->id}|{$secret}|{$step}", true, ($step + self::WINDOW + 1) * self::STEP_SECONDS - $now);
    }

    /** @return list<string> */
    private function newCodes(): array
    {
        return array_map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)), range(1, self::RECOVERY_CODES));
    }

    private function qr(User $user, #[SensitiveParameter] string $secret): string
    {
        $url = $this->google2fa->getQRCodeUrl((string) config('app.name'), $user->email, $secret);
        $svg = (new Writer(new ImageRenderer(new RendererStyle(192, 1), new SvgImageBackEnd)))->writeString($url);

        return trim((string) preg_replace('/^<\?xml[^>]*>/', '', $svg)); // without the XML declaration, to sit inside HTML
    }

    private function lock(User $user): User
    {
        return User::forSignIn()->whereKey($user->id)->lockForUpdate()->firstOrFail();
    }

    /** @param  array<string, mixed>  $values  set through the casts (encrypted), written by the user's own id */
    private function write(User $row, array $values): void
    {
        $row->forceFill($values);
        User::withoutTimestamps(fn () => User::forSignIn()->whereKey($row->id)->update(Arr::only($row->getAttributes(), array_keys($values))));
    }
}
