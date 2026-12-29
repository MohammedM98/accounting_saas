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
     * Runs accounting:probe $command for the current company while $here runs in this process: the probe starts
     * $probeAt milliseconds, and $here $hereAt milliseconds, after a moment three seconds from now (the probe's boot).
     *
     * @param  list<string>  $command  the action and its arguments
     * @return array{string, int} the probe's outcome ("posted JV-2026-00001", "refused <code>") and the milliseconds it took
     */
    public static function beside(array $command, int $probeAt, int $hold, int $hereAt, Closure $here): array
    {
        $start = (int) (microtime(true) * 1000) + 3000;
        $action = array_shift($command);
        $probe = Process::path(base_path())->timeout(60)->env(['DB_DATABASE' => DB::connection()->getDatabaseName()])->start([
            PHP_BINARY, 'artisan', 'accounting:probe', $action, (string) app(TenantContext::class)->id(), ...$command,
            "--hold={$hold}", '--start-at='.($start + $probeAt)]);
        try {
            usleep(max(0, $start + $hereAt - (int) (microtime(true) * 1000)) * 1000);
            $here();
        } finally {
            $result = $probe->wait(); // never leave a probe running into the next test
        }
        if (! $result->successful() || preg_match('/^(\S+ \S+) (\d+)$/m', $result->output(), $line) !== 1) {
            throw new RuntimeException('accounting:probe failed: '.$result->errorOutput().$result->output());
        }

        return [$line[1], (int) $line[2]];
    }
}
