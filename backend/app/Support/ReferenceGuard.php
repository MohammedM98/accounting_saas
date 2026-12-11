<?php

namespace App\Support;

use App\Support\Exceptions\ApiException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * R-12, nothing with history is deleted: a DELETE service calls assertUnused first, so a record that
 * a row points at answers 409 has_history instead of the restrict key's database error. The keys
 * are read from information_schema, so a table added later is covered without a line here. Rows are
 * counted inside the current company (R-08): in a table with tenant_id, the company's rows and
 * those with no company (platform audit rows); in a table without it, all of them. The service locks
 * the row (lockForUpdate) in its transaction before calling this, so no reference can be added
 * between the check and the delete.
 */
final class ReferenceGuard
{
    /** @throws ApiException has_history (409) when any row points at $model */
    public function assertUnused(Model $model): void
    {
        $current = app(TenantContext::class)->id();
        // A row is checked only as its own company: a company row by its tenant_id, a company by its id.
        $owner = match (true) {
            $model->getTable() === 'tenants' => $model->getKey(),
            in_array(BelongsToTenant::class, class_uses_recursive($model), true) => $model->getAttribute('tenant_id'),
            default => $current,
        };
        if ((int) $owner !== $current) {
            throw new LogicException(sprintf('%s of another company cannot be checked as company %d.', $model::class, $current));
        }

        $db = $model->getConnection();
        foreach ($this->referencingColumns($db, $db->getTablePrefix().$model->getTable(), $model->getKeyName()) as $ref) {
            $sql = sprintf('SELECT EXISTS (SELECT 1 FROM `%s` WHERE `%s` = ?', $ref->table_name, $ref->column_name);
            $bindings = [$model->getKey()];
            if ($ref->has_tenant) {
                $sql .= ' AND (`tenant_id` = ? OR `tenant_id` IS NULL)';
                $bindings[] = $current;
            }

            if ((bool) $db->selectOne($sql.') AS used', $bindings)->used) {
                throw new ApiException('has_history', 409);
            }
        }
    }

    /**
     * Which of $models any row points at, read in one pass for a page (a resource's in_use flag): the
     * keys are read once and each referencing column is asked once for all the ids, counted inside
     * the current company as assertUnused counts them. The models are rows of one table of the
     * current company.
     *
     * @param  array<int, Model>  $models
     * @return list<int|string> the keys of the used ones
     */
    public function usedKeys(array $models): array
    {
        $models = array_values($models);
        if ($models === []) {
            return [];
        }
        $current = app(TenantContext::class)->id();
        $first = $models[0];
        $db = $first->getConnection();
        $ids = array_map(fn (Model $model) => $model->getKey(), $models);
        $used = [];
        foreach ($this->referencingColumns($db, $db->getTablePrefix().$first->getTable(), $first->getKeyName()) as $ref) {
            $left = array_values(array_diff($ids, $used));
            if ($left === []) {
                break;
            }
            $sql = sprintf('SELECT DISTINCT `%1$s` AS id FROM `%2$s` WHERE `%1$s` IN (%3$s)', $ref->column_name, $ref->table_name,
                implode(', ', array_fill(0, count($left), '?')));
            $bindings = $left;
            if ($ref->has_tenant) {
                $sql .= ' AND (`tenant_id` = ? OR `tenant_id` IS NULL)';
                $bindings[] = $current;
            }
            $used = [...$used, ...array_column($db->select($sql, $bindings), 'id')];
        }

        return array_values(array_filter($ids, fn (int|string $id) => in_array($id, $used, false)));
    }

    /**
     * Each foreign key column that points at $table.$key (the key's column of a composite key too),
     * and whether its table has tenant_id.
     *
     * @return list<object{table_name: string, column_name: string, has_tenant: int}>
     */
    private function referencingColumns(ConnectionInterface $db, string $table, string $key): array
    {
        $rows = $db->select(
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
