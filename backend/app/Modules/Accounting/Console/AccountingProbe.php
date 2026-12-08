<?php

namespace App\Modules\Accounting\Console;

use App\Modules\Accounting\Services\FiscalYearService;
use App\Support\Exceptions\ApiException;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Test-only (registered in the testing environment, as sequence:probe): runs an accounting write in
 * its own PHP process and MySQL connection, so FiscalYearsTest can race real parallel transactions.
 * create-year {name} {start} {end} prints "created <id> <ms>" or "refused <code> <ms>", with the
 * milliseconds the call took; it keeps its transaction open --hold milliseconds after the year is made.
 */
final class AccountingProbe extends Command
{
    protected $signature = 'accounting:probe {action} {tenant} {args*}
        {--hold=0 : milliseconds to keep the transaction open before it commits}
        {--start-at=0 : unix time in milliseconds to wait for, so parallel probes start together}';

    protected $description = 'Runs an accounting write in its own transaction (FiscalYearsTest only)';

    public function handle(TenantContext $context, FiscalYearService $years): int
    {
        $wait = (int) $this->option('start-at') - (int) (microtime(true) * 1000);
        if ($wait > 0) {
            usleep($wait * 1000);
        }
        /** @var list<string> $args */
        $args = (array) $this->argument('args');

        $context->run((int) $this->argument('tenant'), function () use ($years, $args) {
            $asked = hrtime(true);
            try {
                $line = match ($this->argument('action')) {
                    'create-year' => DB::transaction(function () use ($years, $args) {
                        [$name, $start, $end] = $args + ['', '', ''];
                        $year = $years->create(['name' => $name, 'start_date' => $start, 'end_date' => $end]);
                        usleep((int) $this->option('hold') * 1000);

                        return "created {$year->id}";
                    }),
                    default => throw new InvalidArgumentException('Unknown action.'),
                };
            } catch (ApiException $e) {
                $line = "refused {$e->errorCode}";
            }
            $this->line($line.' '.intdiv(hrtime(true) - $asked, 1_000_000));
        });

        return self::SUCCESS;
    }
}
