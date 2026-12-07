<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * The query builder of an append-only company model (audit_logs; cheque_events in PK-08): the
 * company scope of TenantBuilder, and no bulk change or delete (R-11). The model refuses its own
 * save of a stored row and its delete with refused().
 *
 * @template TModel of Model
 *
 * @extends TenantBuilder<TModel>
 */
class AppendOnlyBuilder extends TenantBuilder
{
    public static function refused(): LogicException
    {
        return new LogicException('This table is append-only: a row is never changed or deleted (R-11).');
    }

    /** @param  array<mixed>  $values */
    public function update(array $values): int
    {
        throw self::refused();
    }

    /**
     * @param  string  $column
     * @param  float|int  $amount
     * @param  array<mixed>  $extra
     */
    public function increment($column, $amount = 1, array $extra = []): int
    {
        throw self::refused();
    }

    /**
     * @param  string  $column
     * @param  float|int  $amount
     * @param  array<mixed>  $extra
     */
    public function decrement($column, $amount = 1, array $extra = []): int
    {
        throw self::refused();
    }

    /**
     * @param  array<mixed>  $columns
     * @param  array<mixed>  $extra
     */
    public function incrementEach(array $columns, array $extra = []): int
    {
        throw self::refused();
    }

    /**
     * @param  array<mixed>  $columns
     * @param  array<mixed>  $extra
     */
    public function decrementEach(array $columns, array $extra = []): int
    {
        throw self::refused();
    }

    /** @param  array<mixed>|string|null  $column */
    public function touch($column = null)
    {
        throw self::refused();
    }

    public function delete()
    {
        throw self::refused();
    }

    public function forceDelete()
    {
        throw self::refused();
    }
}
