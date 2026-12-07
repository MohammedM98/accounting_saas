<?php

namespace App\Modules\Core\Models;

use App\Support\Audited;
use App\Support\BelongsToTenant;
use Database\Factories\RoleFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One of a company's four fixed roles (database section 3, plan section A6). Seeded with the company
 * and never renamed or deleted: there are no custom roles in version 1. `key` is a reserved word in
 * MySQL; Eloquent quotes it, raw SQL must too.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $key
 * @property string $name_ar
 * @property bool $is_system
 * @property int|null $users_count
 */
#[UseFactory(RoleFactory::class)]
class Role extends Model
{
    use Audited;
    use BelongsToTenant;

    /** @use HasFactory<RoleFactory> */
    use HasFactory;

    /** is_system is always 1 in version 1, never from input. */
    protected $fillable = ['key', 'name_ar'];

    /** The column's default, also on a new instance before it is read back. */
    protected $attributes = ['is_system' => true];

    /**
     * The abilities the role holds, one row each.
     *
     * @return HasMany<Permission, $this>
     */
    public function permissions(): HasMany
    {
        return $this->hasMany(Permission::class);
    }

    /**
     * The users with this role.
     *
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    protected function casts(): array
    {
        return ['is_system' => 'boolean'];
    }
}
