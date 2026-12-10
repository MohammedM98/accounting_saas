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
        $listening = true;
        DB::listen(function (QueryExecuted $query) use (&$locks, &$listening) {
            $sql = strtolower($query->sql);
            if ($listening && (str_ends_with($sql, 'for update') || str_ends_with($sql, 'lock in share mode'))) {
                $locks[] = $sql;
            }
        });
        try {
            $fn();
        } finally {
            $listening = false;
        }

        return $locks;
    }

    /** The company's tenants row FOR SHARE is the first lock, and a FOR UPDATE on $table follows it. */
    public static function assertCompanyFirst(array $locks, string $table): void
    {
        expect($locks[0] ?? '')->toStartWith('select `id` from `tenants`')->toEndWith('lock in share mode')
            ->and($locks[1] ?? '')->toContain("from `{$table}`")->toEndWith('for update');
    }
}
