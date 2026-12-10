<?php

namespace App\Modules\Accounting\Support;

/**
 * The flag of R-10: JournalEntry and JournalLine refuse create, update and delete unless a write
 * runs inside run(). Only PostingService opens it (and the factories, for tests); it is closed in
 * finally, so a failed post never leaves it open in a queue worker. Nested runs keep it open.
 */
final class JournalWriteGuard
{
    private static int $depth = 0;

    /**
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     */
    public static function run(callable $write): mixed
    {
        self::$depth++;
        try {
            return $write();
        } finally {
            self::$depth--;
        }
    }

    public static function isOpen(): bool
    {
        return self::$depth > 0;
    }
}
