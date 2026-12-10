<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Core\Models\Tenant;
use App\Support\Exceptions\ApiException;
use App\Support\ReferenceGuard;
use App\Support\TenantContext;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The writes of the cost centers of S2-08, as AccountService does for the chart, for a tree without
 * types or levels. Each runs in one transaction under a lock of the company's tenants row, so two
 * moves at once cannot make a loop (decision 83). Inside it the parent is read again: a group of the
 * company, never the center itself or one of its descendants. is_group does not change once a line
 * names the center (a line holds only a final center, V-13), nor while a group has children. The
 * codes of screens S2, point 4 are validation_failed on the field. A switch on or off is audited as
 * updated with is_active; one that changes nothing writes nothing.
 */
final class CostCenterService
{
    public function __construct(private readonly ReferenceGuard $references, private readonly TenantContext $context) {}

    /** @param  array<string, mixed>  $data  parent_id, code, name, is_group */
    public function create(array $data): CostCenter
    {
        return $this->write(function () use ($data): CostCenter {
            $center = new CostCenter($data);
            $this->assertParent($center);
            $center->save();

            return $center;
        });
    }

    /** @param  array<string, mixed>  $data  as create; a field left out is kept */
    public function update(CostCenter $center, array $data): CostCenter
    {
        return $this->write(function () use ($center, $data): CostCenter {
            // The row FOR UPDATE: a draft saving a line on it (LineRules reads it FOR SHARE) finishes first, so the line check below sees its line.
            $center = CostCenter::query()->lockForUpdate()->findOrFail($center->id)->fill($data);
            if ($center->isDirty('parent_id')) {
                $this->assertParent($center);
            }
            if ($center->isDirty('is_group')) {
                $this->assertGroupFlagFree($center);
            }
            $center->save();

            return $center;
        });
    }

    public function deactivate(CostCenter $center): CostCenter
    {
        return $this->switch($center, false);
    }

    public function activate(CostCenter $center): CostCenter
    {
        return $this->switch($center, true);
    }

    /** Refused for a center anything points at, a line or a child included (R-12). */
    public function delete(CostCenter $center): void
    {
        $this->write(function () use ($center): CostCenter {
            // The row is locked before the guard (ReferenceGuard), so no reference arrives before the delete.
            $center = CostCenter::query()->lockForUpdate()->findOrFail($center->id);
            $this->references->assertUnused($center);
            $center->delete();

            return $center;
        });
    }

    private function switch(CostCenter $center, bool $active): CostCenter
    {
        return $this->write(function () use ($center, $active): CostCenter {
            $center->refresh()->is_active = $active;
            $center->save();

            return $center;
        });
    }

    /**
     * Runs $write in one transaction under the company's lock. The form's unique check has passed for
     * two saves of one code at once; the unique key answers the second as the form would.
     *
     * @param  Closure(): CostCenter  $write
     */
    private function write(Closure $write): CostCenter
    {
        try {
            return DB::transaction(function () use ($write): CostCenter {
                Tenant::query()->lockForUpdate()->findOrFail($this->context->id());

                return $write();
            });
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'cost_centers_tenant_id_code_unique')) {
                throw $e;
            }
            throw new ApiException('validation_failed', 422, ['code' => [__('validation.unique', ['attribute' => 'code'])]]);
        }
    }

    /** The parent, read again under the lock: a group of the company, not the center itself or below it. */
    private function assertParent(CostCenter $center): void
    {
        if ($center->parent_id === null) {
            return;
        }
        $parent = CostCenter::query()->find($center->parent_id);
        $seen = [];
        for ($above = $parent; $above instanceof CostCenter; $above = $above->parent_id ? CostCenter::query()->find($above->parent_id) : null) {
            if ($above->id === $center->id || isset($seen[$above->id])) {
                $parent = null; // a loop: the center itself or one of its descendants
                break;
            }
            $seen[$above->id] = true;
        }
        if (! $parent instanceof CostCenter || ! $parent->is_group) {
            throw new ApiException('validation_failed', 422, ['parent_id' => [__('errors.cost_center_parent', [], 'ar')]]);
        }
    }

    /** is_group is fixed once a line names the center, and a group with children stays a group. */
    private function assertGroupFlagFree(CostCenter $center): void
    {
        // PK-07 adds the invoice lines here.
        $message = match (true) {
            JournalLine::query()->where('cost_center_id', $center->id)->sharedLock()->exists() => 'errors.cost_center_used',
            ! $center->is_group && $center->children()->exists() => 'errors.cost_center_has_children',
            default => null,
        };
        if ($message !== null) {
            throw new ApiException('validation_failed', 422, ['is_group' => [__($message, [], 'ar')]]);
        }
    }
}
