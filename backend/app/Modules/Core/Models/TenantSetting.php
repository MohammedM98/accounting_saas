<?php

namespace App\Modules\Core\Models;

use App\Modules\Core\Policies\SettingsPolicy;
use App\Support\Audited;
use App\Support\BelongsToTenant;
use Database\Factories\TenantSettingFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One company setting, a key and a JSON value (database section 3). The known keys and the check of
 * each value belong to SettingKeys and SettingsService, whose policy is SettingsPolicy. `key` is a reserved word in MySQL;
 * Eloquent quotes it, raw SQL must too.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $key
 * @property mixed $value
 */
#[UseFactory(TenantSettingFactory::class)]
#[UsePolicy(SettingsPolicy::class)]
class TenantSetting extends Model
{
    use Audited;
    use BelongsToTenant;

    /** @use HasFactory<TenantSettingFactory> */
    use HasFactory;

    protected $fillable = ['key', 'value'];

    /** @return array<string, mixed> the current company's settings, key => value */
    public static function values(): array
    {
        return static::query()->pluck('value', 'key')->all();
    }

    /** The current company's value of $key, null when it has none. */
    public static function valueOf(string $key): mixed
    {
        return static::query()->where('key', $key)->value('value');
    }

    protected function casts(): array
    {
        return ['value' => 'json'];
    }
}
