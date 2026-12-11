<?php

namespace App\Modules\Accounting\Console;

use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Services\FiscalYearService;
use App\Modules\Accounting\Services\PeriodLockService;
use App\Modules\Accounting\Services\PostingService;
use App\Modules\Accounting\Services\YearCloseService;
use App\Modules\Core\Models\User;
use App\Support\Exceptions\ApiException;
use App\Support\Sequence;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Test-only (registered in the testing environment, as sequence:probe): runs an accounting write in
 * its own PHP process and MySQL connection, so FiscalYearsTest and PeriodsTest can race real parallel transactions.
 * Each prints its outcome and the milliseconds the call took, and keeps its transaction open --hold
 * milliseconds after its write: create-year {name} {start} {end} ("created <id>"), delete-year {name}
 * ("deleted <name>"), next-number {type} {series} ("numbered <number>", Sequence::next as a posting
 * takes it), lock {year name} {period number} ("locked <number>", by the company's first user), post {entry id}
 * ("posted <number>", PostingService::post as the company's first user), close {year name} ("closed <name>", YearCloseService::close as
 * the company's first user); a refusal prints "refused <code>".
 */
final class AccountingProbe extends Command
{
    protected $signature = 'accounting:probe {action} {tenant} {args*}
        {--hold=0 : milliseconds to keep the transaction open before it commits}
        {--start-at=0 : unix time in milliseconds to wait for, so parallel probes start together}';

    protected $description = 'Runs an accounting write in its own transaction (the race tests only)';

    public function handle(TenantContext $context, FiscalYearService $years, Sequence $sequence, PeriodLockService $locks, PostingService $posting): int
    {
        $wait = (int) $this->option('start-at') - (int) (microtime(true) * 1000);
        if ($wait > 0) {
            usleep($wait * 1000);
        }
        /** @var list<string> $args */
        $args = (array) $this->argument('args');

        $context->run((int) $this->argument('tenant'), function () use ($years, $sequence, $locks, $posting, $args) {
            $asked = hrtime(true);
            [$first, $second, $third] = $args + ['', '', ''];
            try {
                $line = DB::transaction(function () use ($years, $sequence, $locks, $posting, $first, $second, $third) {
                    $line = match ($this->argument('action')) {
                        'create-year' => 'created '.$years->create(['name' => $first, 'start_date' => $second, 'end_date' => $third])->id,
                        'delete-year' => $this->deleted($years, $first),
                        'next-number' => 'numbered '.$sequence->next($first, $second),
                        'lock' => 'locked '.$locks->lock(Period::query()->where('number', (int) $second)
                            ->whereHas('fiscalYear', fn ($y) => $y->where('name', $first))->firstOrFail(), User::query()->orderBy('id')->firstOrFail())->number,
                        'post' => 'posted '.$this->post($posting, (int) $first),
                        'close' => 'closed '.$this->close($first),
                        default => throw new InvalidArgumentException('Unknown action.'),
                    };
                    usleep((int) $this->option('hold') * 1000);

                    return $line;
                });
            } catch (ApiException $e) {
                $line = "refused {$e->errorCode}";
            }
            $this->line($line.' '.intdiv(hrtime(true) - $asked, 1_000_000));
        });

        return self::SUCCESS;
    }

    private function post(PostingService $posting, int $entry): ?string
    {
        Auth::setUser(User::query()->orderBy('id')->firstOrFail());

        return $posting->post(JournalEntry::query()->findOrFail($entry))->number;
    }

    private function close(string $name): string
    {
        Auth::setUser(User::query()->orderBy('id')->firstOrFail());

        return app(YearCloseService::class)->close(FiscalYear::query()->where('name', $name)->firstOrFail())->name;
    }

    private function deleted(FiscalYearService $years, string $name): string
    {
        $years->delete(FiscalYear::query()->where('name', $name)->firstOrFail());

        return "deleted {$name}";
    }
}
