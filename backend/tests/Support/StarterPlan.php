<?php

namespace Tests\Support;

/**
 * The registration plan starter that every database starts with (decision 96), put back after a test
 * file that truncates every table (DatabaseTruncation): its migration runs again, inserting the plan
 * once and a trial for any company without a subscription row.
 */
final class StarterPlan
{
    /** Companies written per insert by the migration; a test sets it lower to cross a batch. */
    public static function restore(int $batch = 500): void
    {
        $files = glob(database_path('migrations/*_insert_starter_plan.php')) ?: [];
        if (count($files) !== 1) {
            throw new \LogicException('Expected one *_insert_starter_plan.php migration.');
        }
        $migration = require $files[0];
        $migration->batch = $batch;
        $migration->up();
    }
}
