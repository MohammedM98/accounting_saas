<?php

namespace Tests\Support;

use App\Support\TenantContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/** One accounting:probe process beside this test's own connection: the races of a post and a party's save (V-15, V-17). */
final class Probe
{
    /**
     * Runs accounting:probe $action $args for the current company, kept open 1,500 ms after its write, and $here
     * 800 ms after the probe starts, so $here meets the locks of a transaction not committed yet.
     *
     * @param  list<string>  $args
     * @return array{string, int} the probe's outcome ("posted JV-2026-00001", "refused <code>") and the milliseconds $here took
     */
    public static function beside(string $action, array $args, Closure $here): array
    {
        $start = (int) (microtime(true) * 1000) + 5000; // milliseconds: the probe's boot, on a slow runner too
        $probe = Process::path(base_path())->timeout(60)->env(['DB_DATABASE' => DB::connection()->getDatabaseName()])->start([PHP_BINARY,
            'artisan', 'accounting:probe', $action, (string) app(TenantContext::class)->id(), ...$args, '--hold=1500', "--start-at={$start}"]);
        try {
            usleep(max(0, $start + 800 - (int) (microtime(true) * 1000)) * 1000);
            $asked = hrtime(true);
            $here();
            $took = intdiv(hrtime(true) - $asked, 1_000_000);
        } finally {
            $result = $probe->wait(); // never leave a probe running into the next test
        }
        if (! $result->successful() || preg_match('/^(\S+ \S+) \d+$/m', $result->output(), $line) !== 1) {
            throw new RuntimeException('accounting:probe failed: '.$result->errorOutput().$result->output());
        }

        return [$line[1], $took];
    }
}
