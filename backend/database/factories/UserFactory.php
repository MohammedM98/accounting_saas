<?php

namespace Database\Factories;

use App\Modules\Core\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * A user of the current company (TenantContext set by the test), with no branch. The platform owner
 * has no company, so BelongsToTenant refuses to save one: tests insert that row directly.
 *
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected $model = User::class;

    /** Hashed once per run: bcrypt is slow on purpose. */
    private static ?string $password = null;

    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'password' => self::$password ??= Hash::make('password'),
        ];
    }
}
