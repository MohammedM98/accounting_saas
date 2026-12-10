<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Accounting\Support\JournalWriteGuard;
use App\Support\Exceptions\ApiException;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * The guard of JournalEntry and JournalLine (R-10, R-02): creating, updating and deleting throw
 * unless JournalWriteGuard is open, and the model's assertDraft() refuses a change to a posted entry.
 * Only after that check does the model mark its own single-row write for JournalBuilder; a quiet
 * write (saveQuietly, deleteQuietly, withoutEvents) skips the check and is refused by the builder.
 */
trait GuardsJournalWrites
{
    /** Set by the event's check, taken by the one write that follows it. */
    private bool $writeChecked = false;

    /**
     * Throws ApiException entry_not_draft when $event ('creating', 'updating', 'deleting') reaches a
     * posted entry. The stored row is read FOR UPDATE: a plain read inside a transaction sees its
     * snapshot, which may still show a draft that another request has since posted.
     */
    abstract protected function assertDraft(string $event): void;

    public static function bootGuardsJournalWrites(): void
    {
        foreach (['creating', 'updating', 'deleting'] as $event) {
            static::registerModelEvent($event, function (self $model) use ($event): void {
                $model->writeChecked = false;
                if (! JournalWriteGuard::isOpen()) {
                    throw new LogicException(static::class.' is written only through PostingService (R-10).');
                }
                $model->assertDraft($event);
                $model->writeChecked = true;
            });
        }
    }

    protected static function notDraft(): ApiException
    {
        return new ApiException('entry_not_draft', 409);
    }

    /**
     * Laravel's own update and delete of this row: allowed once, after the event's check.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSaveQuery($query)
    {
        $this->ownRowWrite($query);
        parent::setKeysForSaveQuery($query);

        return $query;
    }

    /**
     * Laravel's own insert of this row: allowed once, after the event's check.
     *
     * @param  Builder<static>  $query
     * @param  array<string, mixed>  $attributes
     */
    protected function insertAndSetId(Builder $query, $attributes)
    {
        $this->ownRowWrite($query);
        parent::insertAndSetId($query, $attributes);
    }

    /** @param  Builder<static>  $query */
    private function ownRowWrite(Builder $query): void
    {
        if (! $this->writeChecked || ! $query instanceof JournalBuilder) {
            throw new LogicException(static::class.' is written only through its checked save() and delete() (R-10).');
        }
        $this->writeChecked = false;
        $query->ownRowWrite();
    }
}
