<?php

namespace App\Modules\Core\Models;

use App\Modules\Core\Enums\TenantStatus;
use App\Support\Audited;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One company, the root of isolation (database section 3). A global table: no company scope.
 *
 * @property int $id
 * @property string $name
 * @property string|null $legal_name
 * @property string|null $tax_number
 * @property string $country_code
 * @property string $base_currency_code
 * @property string $locale
 * @property string $timezone
 * @property TenantStatus $status
 */
#[UseFactory(TenantFactory::class)]
class Tenant extends Model
{
    use Audited;

    /** @use HasFactory<TenantFactory> */
    use HasFactory;

    /** status is set by the platform owner's own service (PK-10), never from input. */
    protected $fillable = ['name', 'legal_name', 'tax_number', 'base_currency_code'];

    protected function casts(): array
    {
        return ['status' => TenantStatus::class];
    }
}
