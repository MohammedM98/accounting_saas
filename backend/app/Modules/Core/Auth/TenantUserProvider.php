<?php

namespace App\Modules\Core\Auth;

use App\Modules\Core\Models\User;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Arrayable;
use SensitiveParameter;

/**
 * The users provider of the session guard. It reads the signed-in user before the company is known
 * (on every request, before SetTenantContext), and the platform owner has no company at all, so
 * every read and write goes through User::forSignIn(), the one allow-listed lookup without the
 * company scope (R-08). Writes go by the user's own id. Laravel's provider would read through the
 * company scope and save() through BelongsToTenant, which both need a company.
 */
final class TenantUserProvider extends EloquentUserProvider
{
    /** @param  mixed  $identifier */
    public function retrieveById($identifier): ?User
    {
        return User::forSignIn()->whereKey($identifier)->first();
    }

    /**
     * @param  mixed  $identifier
     * @param  string  $token
     */
    public function retrieveByToken($identifier, #[SensitiveParameter] $token): ?User
    {
        $user = $this->retrieveById($identifier);
        $remembered = $user?->getRememberToken();

        return is_string($remembered) && $remembered !== '' && hash_equals($remembered, $token) ? $user : null;
    }

    /** @param  array<string, mixed>  $credentials */
    public function retrieveByCredentials(#[SensitiveParameter] array $credentials): ?User
    {
        $credentials = array_filter($credentials, fn ($key) => ! str_contains((string) $key, 'password'), ARRAY_FILTER_USE_KEY);
        if ($credentials === []) {
            return null;
        }

        $query = User::forSignIn();
        foreach ($credentials as $key => $value) {
            is_array($value) || $value instanceof Arrayable ? $query->whereIn($key, $value) : $query->where($key, $value);
        }

        return $query->first();
    }

    /** @param  string  $token */
    public function updateRememberToken(Authenticatable $user, #[SensitiveParameter] $token): void
    {
        $user->setRememberToken($token);
        $this->writeOwnRow($user, [$user->getRememberTokenName() => $token]);
    }

    /** @param  array<string, mixed>  $credentials */
    public function rehashPasswordIfRequired(Authenticatable $user, #[SensitiveParameter] array $credentials, bool $force = false): void
    {
        if (! $this->hasher->needsRehash($user->getAuthPassword()) && ! $force) {
            return;
        }

        $values = [$user->getAuthPasswordName() => $this->hasher->make($credentials['password'])];
        assert($user instanceof User);
        $user->forceFill($values);
        $this->writeOwnRow($user, $values);
    }

    /**
     * Writes $values to the user's own row only, with no company context and without touching
     * updated_at, then marks them saved on the model.
     *
     * @param  array<string, mixed>  $values
     */
    private function writeOwnRow(Authenticatable $user, array $values): void
    {
        assert($user instanceof User);
        User::withoutTimestamps(fn () => User::forSignIn()->whereKey($user->getKey())->update($values));
        $user->syncOriginalAttributes(array_keys($values));
    }
}
