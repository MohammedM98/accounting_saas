<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * The query builder of every BelongsToTenant model. Its reads and its update and delete are
 * already limited by the company scope; this guards what bulk writes put into tenant_id (R-08): an
 * update never moves rows to another company, and an insert or upsert writes only rows of the
 * current company, filling tenant_id when it is missing; upsert and updateOrInsert are refused. A
 * model with its own builder extends this.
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
        if (array_key_exists('tenant_id', $values)) {
            throw new LogicException('A bulk update never changes tenant_id.');
        }

        return parent::update($values);
    }

    /** Bulk writes that could reach another company's row, refused on a company model. */
    private const REFUSED = ['upsert', 'updateorinsert', 'insertusing', 'insertorignoreusing', 'insertorignorereturning'];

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
        // updateOrInsert reaches the base query without the company scope; the *Using and
        // *Returning inserts take their rows from elsewhere.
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

    private static function refused(string $method): LogicException
    {
        return new LogicException("{$method} is not allowed on a company model; write through the model.");
    }

    /**
     * One row or a list of rows, each with tenant_id set to the current company.
     *
     * @param  array<mixed>  $values
     * @return list<array<mixed>>
     */
    private function ownRows(array $values): array
    {
        $current = app(TenantContext::class)->id();
        $rows = is_array(reset($values)) ? array_values($values) : [$values];

        return array_map(function (array $row) use ($current): array {
            if (isset($row['tenant_id']) && (int) $row['tenant_id'] !== $current) {
                throw new LogicException("A row of company {$row['tenant_id']} cannot be written as company {$current}.");
            }

            return ['tenant_id' => $current] + $row;
        }, $rows);
    }
}
