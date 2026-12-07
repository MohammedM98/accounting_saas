<?php

namespace App\Modules\Core\Models;

use App\Support\AppendOnlyBuilder;
use App\Support\BelongsToTenant;
use Database\Factories\AuditLogFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * One recorded action (database section 3), append-only (R-11): a row is written once and never
 * changed or deleted, by the model or by a query. A company's rows are read and written through the
 * company scope (R-08); a platform event and a failed sign-in of an unknown email have no company and
 * are written only through writeWithoutCompany(), and read only by PK-10's platform queries.
 * AuditLogger (PK-03-P3-01) is the one writer.
 *
 * @property int $id
 * @property int|null $tenant_id
 * @property int|null $user_id
 * @property string $event
 * @property string|null $auditable_type
 * @property int|null $auditable_id
 * @property array<string, mixed>|null $old_values
 * @property array<string, mixed>|null $new_values
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property Carbon $created_at
 */
#[UseFactory(AuditLogFactory::class)]
class AuditLog extends Model
{
    use BelongsToTenant {
        save as private saveForCompany;
    }

    /** @use HasFactory<AuditLogFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'event', 'auditable_type', 'auditable_id', 'old_values', 'new_values', 'ip_address', 'user_agent'];

    protected function casts(): array
    {
        return ['old_values' => 'array', 'new_values' => 'array'];
    }

    /**
     * Writes one row with no company (tenant_id NULL): a platform event, the platform owner's own
     * event, or a failed sign-in of an unknown email. The company scope cannot write a row without a
     * company, so this inserts it directly (R-08 allow-list).
     *
     * @param  array<string, mixed>  $attributes  the fillable columns
     */
    public static function writeWithoutCompany(array $attributes): self
    {
        if (array_key_exists('tenant_id', $attributes)) {
            throw new LogicException('A row of a company is written through the model, not writeWithoutCompany().');
        }

        $log = new self;
        $log->fill($attributes)->setCreatedAt($log->freshTimestamp());
        $log->setAttribute('id', DB::table('audit_logs')->insertGetId($log->getAttributes()));
        $log->exists = true;
        $log->wasRecentlyCreated = true;
        $log->syncOriginal();

        return $log;
    }

    /** @param  array<string, mixed>  $options */
    public function save(array $options = []): bool
    {
        if ($this->exists) {
            throw AppendOnlyBuilder::refused();
        }

        return $this->saveForCompany($options);
    }

    public function delete(): never
    {
        throw AppendOnlyBuilder::refused();
    }

    /**
     * The company's builder, refusing every bulk change and delete as well.
     *
     * @param  Builder  $query
     * @return AppendOnlyBuilder<$this>
     */
    public function newEloquentBuilder($query): AppendOnlyBuilder
    {
        return (new AppendOnlyBuilder($query))->setModel($this);
    }
}
