<?php

namespace App\Support;

use BackedEnum;
use DateTimeInterface;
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
            // The skipped columns are dropped before they are read: an encrypted secret is never decrypted here.
            $keys = array_values(array_filter(array_keys($model->auditValues(array_keys($model->getChanges()), null)),
                fn (string $key): bool => self::normalised($model->getOriginal($key)) !== self::normalised($model->getAttribute($key))));
            if ($keys !== []) {
                app(AuditLogger::class)->log($model->auditUpdateEvent(), $model, $model->auditValues($keys, true), $model->auditValues($keys, false));
            }
        });

        static::deleted(function (Model $model): void {
            /** @var Model&self $model */
            app(AuditLogger::class)->log('deleted', $model, $model->auditValues(array_keys($model->getOriginal()), true), null);
        });
    }

    /** The event of a saved change; a model may name it, as a journal entry's post is 'posted' (PK-05 section 1, Events). */
    public function auditUpdateEvent(): string
    {
        return 'updated';
    }

    /**
     * The values of $keys as the model reads them (casts applied: the original ones, or the current
     * ones), without the columns never logged; with $original null, the kept keys only, nothing read.
     *
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function auditValues(array $keys, ?bool $original): array
    {
        $skip = [$this->getCreatedAtColumn(), $this->getUpdatedAtColumn(), ...AuditLogger::SECRETS,
            ...(property_exists($this, 'auditExcept') ? $this->auditExcept : [])];
        $values = [];
        foreach (array_diff($keys, $skip) as $key) {
            $values[$key] = match ($original) {
                null => null,
                true => $this->getOriginal($key),
                false => $this->getAttribute($key),
            };
            // A date column is logged as its day, not as a moment at midnight UTC.
            if ($values[$key] instanceof DateTimeInterface && preg_match('/^(immutable_)?date(:|$)/', $this->getCasts()[$key] ?? '') === 1) {
                $values[$key] = $values[$key]->format('Y-m-d');
            }
        }

        return $values;
    }

    /**
     * A value as compared for a change: a JSON object's keys sorted at every level (key order is no
     * change, a list keeps its order), a date as its moment, an enum as its value. Any other object
     * stays itself, so it always counts as changed.
     */
    private static function normalised(mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s.u e');
        }
        if ($value instanceof BackedEnum) {
            return $value->value;
        }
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
