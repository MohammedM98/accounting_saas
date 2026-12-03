<?php

namespace App\Modules\Core\Models;

use App\Support\BelongsToTenant;
use App\Support\TenantBuilder;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A person who signs in (database section 3). A company user belongs to one company; the platform
 * owner has none (tenant_id NULL, the check of the migration). The secrets are hidden from every
 * array and JSON form, and the two-factor ones are stored encrypted.
 *
 * @property int $id
 * @property int|null $tenant_id
 * @property int|null $branch_id
 * @property int|null $role_id
 * @property string $name
 * @property string $email
 * @property string|null $phone
 * @property string $password
 * @property bool $is_owner
 * @property bool $is_platform_owner
 * @property bool $is_active
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property Carbon|null $email_verified_at
 * @property Carbon|null $last_login_at
 * @property int $failed_login_count
 * @property Carbon|null $locked_until
 * @property-read Tenant|null $tenant
 * @property-read Role|null $role
 */
#[UseFactory(UserFactory::class)]
class User extends Authenticatable
{
    use BelongsToTenant;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use Notifiable;

    /** is_owner, is_active, the counters and the two-factor columns are set by their services only. */
    protected $fillable = ['branch_id', 'role_id', 'name', 'email', 'phone', 'password'];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at'];

    /**
     * The one query without the company scope (R-08 allow-list): a user is read before the company
     * is known, at sign-in and by the email link. Every other scope stays.
     *
     * @return TenantBuilder<static>
     */
    public static function forSignIn(): TenantBuilder
    {
        return static::query()->withoutGlobalScope('tenant');
    }

    /**
     * The user's company; none for the platform owner.
     *
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * The user's role in their company; none for the platform owner.
     *
     * @return BelongsTo<Role, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_owner' => 'boolean',
            'is_platform_owner' => 'boolean',
            'is_active' => 'boolean',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted',
            'two_factor_confirmed_at' => 'datetime',
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'failed_login_count' => 'integer',
            'locked_until' => 'datetime',
        ];
    }

    /**
     * Stored lower-case: the email is unique across the platform whatever case it is typed in.
     *
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::set(fn (string $value): string => Str::lower($value));
    }
}
