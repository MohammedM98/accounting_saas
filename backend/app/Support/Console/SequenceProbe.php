<?php

namespace App\Support\Console;

use App\Support\Sequence;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Test-only (registered in the testing environment): takes numbers in its own PHP process and MySQL
 * connection, so R07Test can race real parallel transactions. Prints one number per line.
 */
final class SequenceProbe extends Command
{
    protected $signature = 'sequence:probe {tenant} {type} {series} {count=1}
        {--hold=0 : milliseconds to keep the row lock before each commit}
        {--start-at=0 : unix time to wait for, so parallel probes start together}';

    protected $description = 'Takes document numbers in one transaction each (R07Test only)';

    public function handle(TenantContext $context, Sequence $sequence): int
    {
        $wait = (float) $this->option('start-at') - microtime(true);
        if ($wait > 0) {
            usleep((int) ($wait * 1_000_000));
        }

        $context->run((int) $this->argument('tenant'), function () use ($sequence) {
            for ($i = 0; $i < (int) $this->argument('count'); $i++) {
                $number = DB::transaction(function () use ($sequence) {
                    $number = $sequence->next($this->text('type'), $this->text('series'));
                    usleep((int) $this->option('hold') * 1000);

                    return $number;
                });
                $this->line($number);
            }
        });

        return self::SUCCESS;
    }

    private function text(string $argument): string
    {
        $value = $this->argument($argument);

        return is_string($value) ? $value : throw new InvalidArgumentException("{$argument} must be text.");
    }
}
