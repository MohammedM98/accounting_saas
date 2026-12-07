<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * R-11: a model's created, updated and deleted events each write one audit row through AuditLogger.
 * Never written: created_at, updated_at, the secrets of AuditLogger, and the columns a model lists in
 * $auditExcept (written by their own events, or not logged at all). An update with nothing left, or
 * whose values only look changed (a JSON object read back with its keys in another order), writes no
 * row. Only model events reach it: a write through a query logs itself through AuditLogger.
 */
trait Audited
{
    public static function bootAudited(): void
    {
        static::created(function (Model $model): void {
            /** @var Model&self $model */
            app(AuditLogger::class)->log('created', $model, null, $model->auditValues(array_keys($model->getAttributes()), false));
        });

        static::updated(function (Model $model): void {
            /** @var Model&self $model */
            $keys = array_values(array_filter(array_keys($model->getChanges()),
                fn (string $key): bool => json_encode(self::normalised($model->getOriginal($key))) !== json_encode(self::normalised($model->getAttribute($key)))));
            $new = $model->auditValues($keys, false);
            if ($new !== []) {
                app(AuditLogger::class)->log('updated', $model, $model->auditValues(array_keys($new), true), $new);
            }
        });

        static::deleted(function (Model $model): void {
            /** @var Model&self $model */
            app(AuditLogger::class)->log('deleted', $model, $model->auditValues(array_keys($model->getOriginal()), true), null);
        });
    }

    /**
     * The values of $keys as the model reads them (casts applied), without the columns never logged.
     *
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function auditValues(array $keys, bool $original): array
    {
        $skip = [$this->getCreatedAtColumn(), $this->getUpdatedAtColumn(), ...AuditLogger::SECRETS,
            ...(property_exists($this, 'auditExcept') ? $this->auditExcept : [])];
        $values = [];
        foreach (array_diff($keys, $skip) as $key) {
            $values[$key] = $original ? $this->getOriginal($key) : $this->getAttribute($key);
        }

        return $values;
    }

    /**
     * A JSON object's keys sorted at every level, so key order is no change; a list keeps its order.
     * Compared as JSON, so a date read twice is the same date.
     */
    private static function normalised(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(self::normalised(...), $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
