<?php

namespace App\Modules\Core\Models;

use App\Modules\Core\Abilities;
use App\Support\Audited;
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
 * @property-read Branch|null $branch
 */
#[UseFactory(UserFactory::class)]
class User extends Authenticatable
{
    use Audited;
    use BelongsToTenant;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use Notifiable;

    /** is_owner, is_active, the counters and the two-factor columns are set by their services only. */
    protected $fillable = ['branch_id', 'role_id', 'name', 'email', 'phone', 'password'];

    /**
     * Not audited as a change: the sign-in writes its own event, and the two-factor events write two_factor_confirmed_at (PK-03).
     *
     * @var list<string>
     */
    protected array $auditExcept = ['last_login_at', 'failed_login_count', 'locked_until', 'two_factor_confirmed_at'];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at'];

    /** @var array<int, list<string>> the abilities by role_id, read once per role: the signed-in user is one instance per request */
    private array $abilities = [];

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
     * Every company's users, read by the platform owner's queries only (R-08 allow-list): the owner,
     * the active count and the latest sign-in of each company (screens S5 section 1.2), on routes that
     * never set a company context (conventions C3). Read-only by use: no platform code writes through it.
     *
     * @return TenantBuilder<static>
     */
    public static function forPlatform(): TenantBuilder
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

    /**
     * The user's default branch, if one is set.
     *
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * The abilities of conventions C5 the user's role holds, in the table's order: the role's
     * permissions rows, read once per instance and role. The platform owner has no role and holds none. Reads
     * a company-owned table, so only after the company is set (SetTenantContext).
     *
     * @return list<string>
     */
    public function abilities(): array
    {
        // Keyed by role_id, so a role changed on this instance is read again.
        return $this->role_id === null ? [] : $this->abilities[$this->role_id]
            ??= Abilities::inOrder(Permission::where('role_id', $this->role_id)->get(['ability'])->map(fn (Permission $held) => $held->ability)->all());
    }

    /** SB-02: whether the user's role holds $ability. Policies ask this, never the role's name. */
    public function hasAbility(string $ability): bool
    {
        return in_array($ability, $this->abilities(), true);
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
