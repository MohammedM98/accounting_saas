<?php

namespace App\Modules\Core;

use InvalidArgumentException;

/**
 * The abilities of conventions C5 and the four fixed roles (config/abilities.php). Policies check
 * these abilities, never a role name (SB-02).
 */
final class Abilities
{
    /** @return list<string> every ability, in the order of conventions C5 */
    public static function all(): array
    {
        /** @var list<string> */
        return config('abilities.abilities');
    }

    /** @return list<string> the four role keys: owner, accountant, data_entry, viewer */
    public static function roles(): array
    {
        /** @var array<string, list<string>> $roles */
        $roles = config('abilities.roles');

        return array_keys($roles);
    }

    /** @return list<string> the abilities of the role $key, in the order of conventions C5 */
    public static function forRole(string $key): array
    {
        // Read as a whole: a dotted key such as owner.0 must not reach into a role's list.
        /** @var array<string, list<string>> $roles */
        $roles = config('abilities.roles');

        return $roles[$key] ?? throw new InvalidArgumentException("No role {$key}: version 1 has the four roles of conventions C5.");
    }
}
