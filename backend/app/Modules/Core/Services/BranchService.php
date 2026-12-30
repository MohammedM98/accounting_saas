<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\TenantSetting;
use App\Support\Exceptions\ApiException;
use App\Support\PlanLimits;
use App\Support\ReferenceGuard;
use App\Support\TenantContext;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The branches of the current company (S1-11). Every write is one transaction that first takes the
 * company's tenants row FOR UPDATE, then its branches, so two moves of the default, or a count of active
 * branches (V-32, PK-10), run one after the other, and no user or document is being saved on a branch meanwhile: every
 * such save takes the company's row FOR SHARE first (decision 163). The default branch is kept twice,
 * branches.is_default and the setting default_branch_id, moved together (screens S1, point 15); it
 * is never switched off or deleted (decision 64). A call on a branch already in the state it asks
 * for writes nothing (decision 72). Each write goes through the model, so it has its audit row.
 */
final class BranchService
{
    public function __construct(private readonly PlanLimits $limits, private readonly ReferenceGuard $references, private readonly TenantContext $context) {}

    /**
     * A page of the company's branches; $activeOnly for a user without branches.manage (decision 72).
     *
     * @param  array{page?: int, per_page?: int, sort?: string, search?: string, filter?: array{is_active?: bool|int|string}}  $query
     * @return LengthAwarePaginator<int, Branch>
     */
    public function list(array $query, bool $activeOnly): LengthAwarePaginator
    {
        $sort = $query['sort'] ?? 'code';
        $search = isset($query['search']) ? '%'.addcslashes($query['search'], '\\%_').'%' : null;

        return Branch::query()
            ->when($activeOnly, fn ($branches) => $branches->where('is_active', true))
            ->when(isset($query['filter']['is_active']), fn ($branches) => $branches->where('is_active', (bool) ($query['filter']['is_active'] ?? null)))
            ->when($search !== null, fn ($branches) => $branches->where(fn ($match) => $match->where('code', 'like', $search)->orWhere('name', 'like', $search)))
            ->orderBy(ltrim($sort, '-'), str_starts_with($sort, '-') ? 'desc' : 'asc')->orderBy('id')
            ->paginate(perPage: $query['per_page'] ?? 25, page: $query['page'] ?? 1);
    }

    /** @param  array<string, mixed>  $data  code, name, address, phone */
    public function create(array $data): Branch
    {
        return $this->write(function () use ($data): Branch {
            $this->lockBranches();
            $this->limits->assertCanAddBranch();
            $branch = new Branch($data);
            $branch->is_default = false; // the columns' defaults, set so the answer carries them
            $branch->is_active = true;
            $branch->save();

            return $branch;
        });
    }

    /** @param  array<string, mixed>  $data  as create */
    public function update(Branch $branch, array $data): Branch
    {
        return $this->write(function () use ($branch, $data): Branch {
            $this->lockBranches();
            $branch->refresh()->update($data + ['address' => null, 'phone' => null]); // the form's whole body (PUT)

            return $branch;
        });
    }

    /** In one transaction: the old default cleared, this branch set, the setting default_branch_id moved, or nothing. */
    public function makeDefault(Branch $branch): Branch
    {
        return $this->write(function () use ($branch): Branch {
            $locked = $this->lockBranches();
            if ($branch->refresh()->is_default) {
                return $branch;
            }
            if (! $branch->is_active) {
                throw self::refused('is_active', 'branch_inactive');
            }
            // The old default first: the unique key (tenant_id, default_marker) allows one at a time.
            $locked->first(fn (Branch $row) => $row->is_default)?->update(['is_default' => false]);
            $branch->update(['is_default' => true]);
            TenantSetting::updateOrCreate(['key' => 'default_branch_id'], ['value' => $branch->id]);

            return $branch;
        });
    }

    public function deactivate(Branch $branch): Branch
    {
        return $this->write(function () use ($branch): Branch {
            $this->lockBranches();
            $this->assertNotDefault($branch->refresh());
            $branch->update(['is_active' => false]);

            return $branch;
        });
    }

    public function activate(Branch $branch): Branch
    {
        return $this->write(function () use ($branch): Branch {
            $this->lockBranches();
            if (! $branch->refresh()->is_active) {
                $this->limits->assertCanAddBranch();
                $branch->update(['is_active' => true]);
            }

            return $branch;
        });
    }

    /** Refused for the default branch (decision 64), then for a branch anything points at (R-12). */
    public function delete(Branch $branch): void
    {
        DB::transaction(function () use ($branch): void {
            $this->lockBranches();
            $this->assertNotDefault($branch->refresh());
            $this->references->assertUnused($branch);
            $branch->delete();
        });
    }

    /**
     * Runs $write in one transaction. Two saves of one new code at once both pass the form's check;
     * the unique key refuses one, with the form's answer and message.
     *
     * @param  Closure(): Branch  $write
     */
    private function write(Closure $write): Branch
    {
        try {
            return DB::transaction($write);
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'branches_tenant_id_code_unique')) {
                throw $e;
            }
            throw new ApiException('validation_failed', 422, ['code' => [__('validation.unique', ['attribute' => 'code'])]]);
        }
    }

    /**
     * The company's branches, locked until the transaction ends, after the company's row (decision 163).
     *
     * @return Collection<int, Branch>
     */
    private function lockBranches(): Collection
    {
        Tenant::query()->lockForUpdate()->findOrFail($this->context->id(), ['id']);

        return Branch::query()->lockForUpdate()->get();
    }

    private function assertNotDefault(Branch $branch): void
    {
        if ($branch->is_default) {
            throw self::refused('is_default', 'default_branch');
        }
    }

    private static function refused(string $field, string $message): ApiException
    {
        return new ApiException('validation_failed', 422, [$field => [__("errors.{$message}", [], 'ar')]]);
    }
}
