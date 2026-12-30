<?php

namespace Tests\Support;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/** The locking reads (FOR UPDATE, LOCK IN SHARE MODE) a call makes, in order: decision 94's and 100's lock order. */
final class Locks
{
    /** @return list<string> the SQL of each locking read $fn ran */
    public static function during(callable $fn): array
    {
        $locks = [];
        DB::listen(function (QueryExecuted $query) use (&$locks) {
            $sql = strtolower($query->sql);
            if (str_ends_with($sql, 'for update') || str_ends_with($sql, 'lock in share mode')) {
                $locks[] = $sql;
            }
        });
        $fn();

        return $locks; // a copy: what later calls lock is not added to it
    }

    /**
     * The company's tenants row is the first lock, FOR SHARE unless $mode says 'for update', and a FOR UPDATE on $table follows it.
     *
     * @param  list<string>  $locks
     * @param  non-empty-string  $mode
     */
    public static function assertCompanyFirst(array $locks, string $table, string $mode = 'lock in share mode'): void
    {
        expect($locks[0] ?? '')->toStartWith('select `id` from `tenants`')->toEndWith($mode)
            ->and($locks[1] ?? '')->toContain("from `{$table}`")->toEndWith('for update');
    }
}
