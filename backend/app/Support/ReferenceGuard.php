<?php

namespace App\Support;

use App\Support\Exceptions\ApiException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * R-12, nothing with history is deleted: a DELETE service calls assertUnused first, so a record that
 * a row points at answers 409 has_history instead of the restrict key's database error. The keys
 * are read from information_schema, so a table added later is covered without a line here. Rows are
 * counted inside the current company (R-08): in a table with tenant_id, the company's rows and
 * those with no company (platform audit rows); in a table without it, all of them.
 */
final class ReferenceGuard
{
    /** @throws ApiException has_history (409) when any row points at $model */
    public function assertUnused(Model $model): void
    {
        $current = app(TenantContext::class)->id();
        // A company row is checked only as its own company, as BelongsToTenant writes it.
        if (in_array(BelongsToTenant::class, class_uses_recursive($model), true) && (int) $model->getAttribute('tenant_id') !== $current) {
            throw new LogicException(sprintf('%s of another company cannot be checked as company %d.', $model::class, $current));
        }

        foreach ($this->referencingColumns($model->getTable(), $model->getKeyName()) as $ref) {
            $sql = sprintf('SELECT EXISTS (SELECT 1 FROM `%s` WHERE `%s` = ?', $ref->table_name, $ref->column_name);
            $bindings = [$model->getKey()];
            if ($ref->has_tenant) {
                $sql .= ' AND (`tenant_id` = ? OR `tenant_id` IS NULL)';
                $bindings[] = $current;
            }

            if ((bool) DB::selectOne($sql.') AS used', $bindings)->used) {
                throw new ApiException('has_history', 409);
            }
        }
    }

    /**
     * Each foreign key column that points at $table.$key (the key's column of a composite key too),
     * and whether its table has tenant_id.
     *
     * @return list<object{table_name: string, column_name: string, has_tenant: int}>
     */
    private function referencingColumns(string $table, string $key): array
    {
        $rows = DB::select(
            'SELECT k.TABLE_NAME AS table_name, k.COLUMN_NAME AS column_name, EXISTS (SELECT 1 FROM information_schema.COLUMNS c '
            ."WHERE c.TABLE_SCHEMA = k.TABLE_SCHEMA AND c.TABLE_NAME = k.TABLE_NAME AND c.COLUMN_NAME = 'tenant_id') AS has_tenant "
            .'FROM information_schema.KEY_COLUMN_USAGE k WHERE k.TABLE_SCHEMA = DATABASE() '
            .'AND k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = ? AND k.REFERENCED_COLUMN_NAME = ? '
            .'ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME',
            [$table, $key],
        );

        foreach ($rows as $row) {
            // The names are quoted with backticks above, so only plain identifiers pass.
            if (preg_match('/^\w+$/', $row->table_name.$row->column_name) !== 1) {
                throw new LogicException("Unexpected foreign key {$row->table_name}.{$row->column_name}.");
            }
        }

        /** @var list<object{table_name: string, column_name: string, has_tenant: int}> */
        return $rows;
    }
}
