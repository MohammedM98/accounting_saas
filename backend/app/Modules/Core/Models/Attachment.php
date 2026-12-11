<?php

namespace App\Modules\Core\Models;

use App\Support\Audited;
use App\Support\BelongsToTenant;
use Database\Factories\AttachmentFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One file attached to a document (database section 3). The file lies on the private disk under
 * tenants/{tenant_id}/attachments/ with a random name; this row points to it. attachable_type is the
 * document's table (the morph map, decision 146 (1)). AttachmentService (PK-07-P3-07) is the one writer:
 * it sets the path, the detected type, the cleaned name and uploaded_by.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $attachable_type
 * @property int $attachable_id
 * @property string $disk
 * @property string $path
 * @property string $original_name
 * @property string $mime_type
 * @property int $size
 * @property int $uploaded_by
 * @property-read Model $attachable
 * @property-read User $uploadedBy
 */
#[UseFactory(AttachmentFactory::class)]
class Attachment extends Model
{
    use Audited;
    use BelongsToTenant;

    /** @use HasFactory<AttachmentFactory> */
    use HasFactory;

    // disk keeps the database's default; uploaded_by is set by the service, never filled.
    protected $fillable = ['attachable_type', 'attachable_id', 'path', 'original_name', 'mime_type', 'size'];

    /**
     * The storage path is never in a response (PK-07 contract), the audit log's included (AuditLogResource returns the values as stored).
     *
     * @var list<string>
     */
    protected array $auditExcept = ['path'];

    /** The database's default, so a new model reads the same before and after it is saved. */
    protected $attributes = ['disk' => 'private'];

    protected function casts(): array
    {
        return ['attachable_id' => 'integer', 'size' => 'integer', 'uploaded_by' => 'integer'];
    }

    /**
     * The invoice or journal entry (PK-08: voucher) the file belongs to.
     *
     * @return MorphTo<Model, $this>
     */
    public function attachable(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return BelongsTo<User, $this> */
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
