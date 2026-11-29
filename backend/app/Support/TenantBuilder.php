<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use LogicException;

/**
 * The query builder of every BelongsToTenant model. Its reads and its update and delete are
 * already limited by the company scope; this guards what bulk writes put into tenant_id (R-08): an
 * update, increment, decrement or touch never names tenant_id (qualified or quoted included), an
 * insert writes only rows of the current company (filling tenant_id when it is missing, nothing for
 * an empty list), forceDelete keeps the company scope, and the writes that reach past the scope
 * (upsert, updateOrInsert, truncate, ...) are refused. Raw connections and pivot tables are out of
 * its sight; the scan of tests/Arch/TenancyTest.php refuses those. A model with its own builder
 * extends this.
 *
 * @template TModel of Model
 *
 * @extends Builder<TModel>
 */
class TenantBuilder extends Builder
{
    /** @param  array<mixed>  $values */
    public function update(array $values): int
    {
        $this->keepTenant(array_keys($values), $values);

        return parent::update($values);
    }

    /**
     * @param  string  $column
     * @param  float|int  $amount
     * @param  array<mixed>  $extra
     */
    public function increment($column, $amount = 1, array $extra = []): int
    {
        $this->keepTenant([$column, ...array_keys($extra)], $extra);

        return parent::increment($column, $amount, $extra);
    }

    /**
     * @param  string  $column
     * @param  float|int  $amount
     * @param  array<mixed>  $extra
     */
    public function decrement($column, $amount = 1, array $extra = []): int
    {
        $this->keepTenant([$column, ...array_keys($extra)], $extra);

        return parent::decrement($column, $amount, $extra);
    }

    /**
     * @param  array<mixed>  $columns
     * @param  array<mixed>  $extra
     */
    public function incrementEach(array $columns, array $extra = []): int
    {
        $this->keepTenant([...array_keys($columns), ...array_keys($extra)], $extra);

        return parent::incrementEach($columns, $extra);
    }

    /**
     * @param  array<mixed>  $columns
     * @param  array<mixed>  $extra
     */
    public function decrementEach(array $columns, array $extra = []): int
    {
        $this->keepTenant([...array_keys($columns), ...array_keys($extra)], $extra);

        return parent::decrementEach($columns, $extra);
    }

    /** @param  array<mixed>|string|null  $column */
    public function touch($column = null)
    {
        $this->keepTenant(Arr::wrap($column));

        return parent::touch($column);
    }

    /**
     * The parent deletes through the base query without any scope, so every company's rows. This
     * keeps the company scope and drops only the soft-delete one, so trashed rows are still reached.
     */
    public function forceDelete()
    {
        $query = clone $this;
        unset($query->scopes[SoftDeletingScope::class]);

        return $query->toBase()->delete();
    }

    /** Bulk writes that could reach another company's row, refused on a company model. */
    private const REFUSED = ['upsert', 'updateorinsert', 'insertusing', 'insertorignoreusing', 'insertorignorereturning',
        'truncate', 'updatefrom'];

    /**
     * Refused: on MySQL the update half of an upsert hits any unique key, the primary key included,
     * so it can overwrite another company's row. updateOrCreate goes through the model instead.
     *
     * @param  array<mixed>  $values
     * @param  array<mixed>|string  $uniqueBy
     * @param  array<mixed>|null  $update
     */
    public function upsert(array $values, $uniqueBy, $update = null): int
    {
        throw self::refused('upsert');
    }

    /** @param  array<mixed>  $parameters */
    public function __call($method, $parameters)
    {
        // updateOrInsert, truncate and updateFrom reach the base query without the company scope;
        // the *Using and *Returning inserts take their rows from elsewhere.
        if (in_array(strtolower($method), self::REFUSED, true)) {
            throw self::refused($method);
        }

        return parent::__call($method, $parameters);
    }

    /** @param  array<mixed>  $values */
    public function insert(array $values): bool
    {
        return $this->toBase()->insert($this->ownRows($values));
    }

    /** @param  array<mixed>  $values */
    public function insertOrIgnore(array $values): int
    {
        return $this->toBase()->insertOrIgnore($this->ownRows($values));
    }

    /** @param  array<mixed>  $values */
    public function insertGetId(array $values, ?string $sequence = null): int
    {
        return $this->toBase()->insertGetId($this->ownRows([$values])[0], $sequence);
    }

    /**
     * A bulk write sets no tenant_id, however it is written (invoices.tenant_id, `tenant_id`), no raw
     * SQL value (DB::raw can hold "x', tenant_id = 9"), and joins no table (on MySQL an update with
     * a join also writes the joined table, whose rows the company scope does not filter).
     *
     * @param  array<mixed>  $columns
     * @param  array<mixed>  $values
     */
    private function keepTenant(array $columns, array $values = []): void
    {
        if ($this->query->joins) {
            throw new LogicException('A bulk write on a company model joins no other table.');
        }
        foreach ($values as $value) {
            if ($value instanceof Expression) {
                throw new LogicException('A bulk write on a company model takes no raw SQL value.');
            }
        }
        foreach ($columns as $column) {
            if (is_string($column) && self::isTenantColumn($column)) {
                throw new LogicException('A bulk write never changes tenant_id.');
            }
        }
    }

    private static function isTenantColumn(string $column): bool
    {
        return strtolower(trim(Str::afterLast($column, '.'), '`" ')) === 'tenant_id';
    }

    private static function refused(string $method): LogicException
    {
        return new LogicException("{$method} is not allowed on a company model; write through the model.");
    }

    /**
     * One row or a list of rows, each with tenant_id set to the current company and no raw SQL
     * value (DB::raw can close the row and open one of another company).
     *
     * @param  array<mixed>  $values
     * @return list<array<mixed>>
     */
    private function ownRows(array $values): array
    {
        $current = app(TenantContext::class)->id();
        if ($values === []) {
            return [];
        }
        $rows = is_array(reset($values)) ? array_values($values) : [$values];

        return array_map(function (array $row) use ($current): array {
            foreach ($row as $key => $value) {
                if ($key !== 'tenant_id' && is_string($key) && self::isTenantColumn($key)) {
                    throw new LogicException("An insert names tenant_id only as tenant_id, not {$key}.");
                }
                if ($value instanceof Expression) {
                    throw new LogicException('An insert on a company model takes no raw SQL value.');
                }
            }
            if (isset($row['tenant_id']) && (int) $row['tenant_id'] !== $current) {
                throw new LogicException("A row of company {$row['tenant_id']} cannot be written as company {$current}.");
            }

            return ['tenant_id' => $current] + $row;
        }, $rows);
    }
}
