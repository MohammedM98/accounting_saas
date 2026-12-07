<?php

namespace App\Modules\Core\Models;

use App\Support\Audited;
use App\Support\BelongsToTenant;
use Database\Factories\TenantSettingFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One company setting, a key and a JSON value (database section 3). The known keys and the check of
 * each value belong to the settings service (PK-03-P3-01). `key` is a reserved word in MySQL;
 * Eloquent quotes it, raw SQL must too.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $key
 * @property mixed $value
 */
#[UseFactory(TenantSettingFactory::class)]
class TenantSetting extends Model
{
    use Audited;
    use BelongsToTenant;

    /** @use HasFactory<TenantSettingFactory> */
    use HasFactory;

    protected $fillable = ['key', 'value'];

    protected function casts(): array
    {
        return ['value' => 'json'];
    }
}
