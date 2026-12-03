<?php

namespace Database\Factories;

use App\Modules\Core\Models\Role;
use App\Modules\Core\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * A user of the current company (TenantContext set by the test), with no branch and the role viewer,
 * the one that may do least; role() picks another. The company's role with that key is used, or made
 * when the company has none, so make() needs a company too and may write that role. The platform owner has no company, so BelongsToTenant refuses to save
 * one: tests insert that row directly.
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
            'role_id' => fn () => $this->roleId('viewer'),
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'password' => self::$password ??= Hash::make('password'),
        ];
    }

    /** The company's role $key: owner, accountant, data_entry or viewer. */
    public function role(string $key): static
    {
        return $this->state(['role_id' => fn () => $this->roleId($key)]);
    }

    private function roleId(string $key): int
    {
        return Role::where('key', $key)->value('id') ?? Role::factory()->create(['key' => $key])->id;
    }
}
