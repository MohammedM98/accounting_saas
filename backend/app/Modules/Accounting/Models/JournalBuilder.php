<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Accounting\Support\JournalWriteGuard;
use App\Support\TenantBuilder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * The query builder of JournalEntry and JournalLine (R-10, R-02): no bulk write, even inside
 * JournalWriteGuard, because a bulk write fires no model event and could reach a posted row. The one
 * exception is the single-row insert, update or delete Laravel runs for a model's own save() or
 * delete(), which the model marks with ownRowWrite() once its event has checked the write.
 *
 * @template TModel of Model
 *
 * @extends TenantBuilder<TModel>
 */
class JournalBuilder extends TenantBuilder
{
    private bool $ownRow = false;

    /** Lets the next insert, update or delete through: called only by the model, for its own row. */
    public function ownRowWrite(): static
    {
        $this->ownRow = true;

        return $this;
    }

    /** @param  array<mixed>  $values */
    public function update(array $values): int
    {
        $this->takeOwnRow('update');

        return parent::update($values);
    }

    public function delete()
    {
        $this->takeOwnRow('delete');

        return parent::delete();
    }

    /** @param  array<mixed>  $values */
    public function insertGetId(array $values, ?string $sequence = null): int
    {
        $this->takeOwnRow('insertGetId');

        return parent::insertGetId($values, $sequence);
    }

    /** @param  array<mixed>  $values */
    public function insert(array $values): bool
    {
        throw self::bulk('insert');
    }

    /** @param  array<mixed>  $values */
    public function insertOrIgnore(array $values): int
    {
        throw self::bulk('insertOrIgnore');
    }

    /**
     * @param  array<mixed>  $values
     * @param  array<mixed>|string  $uniqueBy
     * @param  array<mixed>|null  $update
     */
    public function upsert(array $values, $uniqueBy, $update = null): int
    {
        throw self::bulk('upsert');
    }

    /**
     * @param  string  $column
     * @param  float|int  $amount
     * @param  array<mixed>  $extra
     */
    public function increment($column, $amount = 1, array $extra = []): int
    {
        throw self::bulk('increment');
    }

    /**
     * @param  string  $column
     * @param  float|int  $amount
     * @param  array<mixed>  $extra
     */
    public function decrement($column, $amount = 1, array $extra = []): int
    {
        throw self::bulk('decrement');
    }

    /**
     * @param  array<mixed>  $columns
     * @param  array<mixed>  $extra
     */
    public function incrementEach(array $columns, array $extra = []): int
    {
        throw self::bulk('incrementEach');
    }

    /**
     * @param  array<mixed>  $columns
     * @param  array<mixed>  $extra
     */
    public function decrementEach(array $columns, array $extra = []): int
    {
        throw self::bulk('decrementEach');
    }

    /** @param  array<mixed>|string|null  $column */
    public function touch($column = null)
    {
        throw self::bulk('touch');
    }

    public function forceDelete()
    {
        throw self::bulk('forceDelete');
    }

    /** The mark is good for one write only, and only inside the guard. */
    private function takeOwnRow(string $method): void
    {
        if (! $this->ownRow || ! JournalWriteGuard::isOpen()) {
            throw self::bulk($method);
        }
        $this->ownRow = false;
    }

    private static function bulk(string $method): LogicException
    {
        return new LogicException("{$method} is not allowed on the journal: PostingService writes row by row through the models (R-10).");
    }
}
