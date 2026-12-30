<?php

namespace App\Support;

use Closure;
use Illuminate\Database\QueryException;

/**
 * A draft saved on a row in the instant another request deletes it (decision 165). Each request looks first (the draft that
 * the row is there, the delete that nothing names it) and the foreign key then waits for the other one's transaction, so it
 * alone sees what was committed: MySQL's errors 1452 and 1451, which would answer 500.
 */
final class ForeignKeyRace
{
    /**
     * Runs $write, a whole transaction, and once more when a foreign key refused it: the second run reads what the other
     * request committed and its own checks refuse it, on the field or with the code of a moment later. It takes no lock $write does not.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    public static function settle(Closure $write): mixed
    {
        try {
            return $write();
        } catch (QueryException $e) {
            if (! in_array($e->errorInfo[1] ?? null, [1451, 1452], true)) {
                throw $e;
            }

            return $write();
        }
    }
}
