<?php

namespace App\Modules\Core\Models;

use App\Support\Audited;
use App\Support\BelongsToTenant;
use Database\Factories\PermissionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One ability of conventions C5 held by one role (database section 3). There is no pivot table.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $role_id
 * @property string $ability
 */
#[UseFactory(PermissionFactory::class)]
class Permission extends Model
{
    use Audited;
    use BelongsToTenant;

    /** @use HasFactory<PermissionFactory> */
    use HasFactory;

    protected $fillable = ['role_id', 'ability'];
}
