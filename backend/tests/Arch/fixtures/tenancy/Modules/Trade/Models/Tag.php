<?php

namespace Tests\Arch\fixtures\tenancy\Modules\Trade\Models;

use App\Support\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

/** A company model whose pivot relations write the pivot table without the model (attach, sync). */
class Tag extends Model
{
    use BelongsToTenant;

    /** @return BelongsToMany<Invoice, $this> */
    public function invoices(): BelongsToMany
    {
        return $this->belongsToMany(Invoice::class);
    }

    /** @return MorphToMany<Invoice, $this> */
    public function tagged(): MorphToMany
    {
        return $this->morphToMany(Invoice::class, 'taggable');
    }

    /** @return MorphToMany<Invoice, $this> */
    public function taggedBy(): MorphToMany
    {
        return $this->morphedByMany(Invoice::class, 'taggable');
    }
}
