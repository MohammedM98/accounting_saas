<?php

namespace App\Modules\Accounting\Console;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Accounting\Services\FiscalYearService;
use App\Modules\Accounting\Services\PeriodLockService;
use App\Modules\Accounting\Services\PostingService;
use App\Modules\Accounting\Services\TaxService;
use App\Modules\Accounting\Services\YearCloseService;
use App\Modules\Core\Models\Attachment;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\AttachmentService;
use App\Modules\Core\Services\BranchService;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\Partner;
use App\Modules\Trade\Services\CashAccountService;
use App\Modules\Trade\Services\InvoiceService;
use App\Modules\Trade\Services\PartnerService;
use App\Support\Exceptions\ApiException;
use App\Support\Sequence;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;

/**
 * Test-only (registered in the testing environment, as accounting:probe): runs an accounting write in
 * its own PHP process and MySQL connection, so FiscalYearsTest, PeriodsTest, R03Test, R07Test,
 * JournalEntriesTest, TaxLockOrderTest, PartnersTest, CashBoxRaceTest, InvoiceApprovalRaceTest, ReturnApprovalRaceTest, AttachmentRaceTest, BranchRaceTest and DeletedRowRaceTest can race real parallel transactions.
 * Each prints its outcome and the milliseconds the call took, and keeps its transaction open --hold
 * milliseconds after its write: create-year {name} {start} {end} ("created <id>"), delete-year {name}
 * ("deleted <name>"), next-number {type} {series} ("numbered <number>", Sequence::next as a posting
 * takes it), lock {year name} {period number} ("locked <number>", by the company's first user), post {entry id}
 * ("posted <number>", PostingService::post as the company's first user), post-each {entry id …} (post for each
 * entry, one transaction each, one line each), reverse {entry id} {date} ("reversed <number>", PostingService::reverse
 * as the company's first user), close {year name} ("closed <name>", YearCloseService::close as
 * the company's first user), create-tax {code} ("taxed <id>", TaxService::create on the accounts of the
 * company's first tax), approve-invoice {invoice id} ("approved <number>", InvoiceService::approve as the
 * company's first user), create-partner {code} {account code} ("created <id>", PartnerService::create of a
 * customer on that account), move-partner {code} {account code} ("moved <code>", PartnerService::update of the
 * party to that account), create-cash-box {account code} ("created <id>", CashAccountService::create of a cash box on
 * that account in its currency, as the company's first user),
 * attach-invoice {invoice id} {file} ("attached <id>", AttachmentService::store) and delete-invoice
 * {invoice id} ("deleted <id>", InvoiceService::deleteDraft), both in the service's own transaction, held from its last write,
 * rename-branch {code} ("renamed <code>", BranchService::update) and delete-branch {code} ("deleted <code>", BranchService::delete),
 * delete-partner {code} and delete-tax {code} the same with PartnerService and TaxService,
 * all in the service's own transaction, held before its audit row;
 * a refusal prints "refused <code>".
 */
final class AccountingProbe extends Command
{
    protected $signature = 'accounting:probe {action} {tenant} {args*}
        {--hold=0 : milliseconds to keep the transaction open before it commits}
        {--guarded : keep the delete of a party or a tax open before it, not after}
        {--start-at=0 : unix time in milliseconds to wait for, so parallel probes start together}
        {--attempts= : times the transaction runs when a deadlock rolls it back (PostingService::ATTEMPTS); 1 shows a deadlock as a failure}';

    protected $description = 'Runs an accounting write in its own transaction (the race tests only)';

    public function handle(TenantContext $context, FiscalYearService $years, Sequence $sequence, PeriodLockService $locks, PostingService $posting): int
    {
        $wait = (int) $this->option('start-at') - (int) (microtime(true) * 1000);
        if ($wait > 0) {
            usleep($wait * 1000);
        }
        /** @var list<string> $args */
        $args = (array) $this->argument('args');

        // post-each {entry id …} posts each entry in its own transaction, one after the other; any other action runs once.
        $action = $this->argument('action');
        $action = is_string($action) ? $action : throw new InvalidArgumentException('Unknown action.');
        $jobs = $action === 'post-each' ? array_map(fn (string $id) => ['post', $id], $args) : [[$action, ...$args]];

        $context->run((int) $this->argument('tenant'), function () use ($years, $sequence, $locks, $posting, $jobs) {
            foreach ($jobs as $job) {
                [$action, $first, $second, $third] = $job + ['', '', '', ''];
                $this->line($this->once($years, $sequence, $locks, $posting, $action, $first, $second, $third));
            }
        });

        return self::SUCCESS;
    }

    /** One action in one transaction: its outcome and the milliseconds the call took. */
    private function once(FiscalYearService $years, Sequence $sequence, PeriodLockService $locks, PostingService $posting,
        string $action, string $first, string $second, string $third): string
    {
        $asked = hrtime(true);
        try {
            if (in_array($action, ['rename-branch', 'delete-branch', 'delete-partner', 'delete-tax'], true)) {
                return $this->beforeAudit($action, $first).' '.intdiv(hrtime(true) - $asked, 1_000_000);
            }
            if (in_array($action, ['attach-invoice', 'delete-invoice'], true)) {
                return $this->files($action, (int) $first, $second).' '.intdiv(hrtime(true) - $asked, 1_000_000);
            }
            $line = DB::transaction(function () use ($years, $sequence, $locks, $posting, $action, $first, $second, $third) {
                $line = match ($action) {
                    'create-year' => 'created '.$years->create(['name' => $first, 'start_date' => $second, 'end_date' => $third])->id,
                    'delete-year' => $this->deleted($years, $first),
                    'next-number' => 'numbered '.$sequence->next($first, $second),
                    'lock' => 'locked '.$locks->lock(Period::query()->where('number', (int) $second)
                        ->whereHas('fiscalYear', fn ($y) => $y->where('name', $first))->firstOrFail(), User::query()->orderBy('id')->firstOrFail())->number,
                    'post' => 'posted '.$this->post($posting, (int) $first),
                    'reverse' => 'reversed '.$this->reverse($posting, (int) $first, $second),
                    'close' => 'closed '.$this->close($first),
                    'create-tax' => 'taxed '.$this->createTax($first),
                    'approve-invoice' => 'approved '.$this->approveInvoice((int) $first),
                    'create-partner' => 'created '.$this->createPartner($first, $second),
                    'move-partner' => 'moved '.$this->movePartner($first, $second),
                    'create-cash-box' => 'created '.$this->createCashBox($first),
                    default => throw new InvalidArgumentException('Unknown action.'),
                };
                usleep((int) $this->option('hold') * 1000);

                return $line;
            }, max(1, (int) ($this->option('attempts') ?? PostingService::ATTEMPTS))); // a request runs PostingService's own transaction, which retries a deadlock
        } catch (ApiException $e) {
            $line = "refused {$e->errorCode}";
        } catch (ModelNotFoundException) {
            $line = 'refused not_found';
        }

        return $line.' '.intdiv(hrtime(true) - $asked, 1_000_000);
    }

    /**
     * An upload to an invoice, or the delete of a draft with its files. Not in this command's transaction: its reads would come
     * before the service's lock and hide what the other process commits, as they never do in a request.
     */
    private function files(string $action, int $id, string $path): string
    {
        Auth::setUser(User::query()->orderBy('id')->firstOrFail());
        $invoice = Invoice::query()->findOrFail($id);
        $hold = fn () => usleep((int) $this->option('hold') * 1000);
        if ($action === 'attach-invoice') {
            Attachment::created($hold);

            return 'attached '.app(AttachmentService::class)->store($invoice, new UploadedFile($path, basename($path), test: true))->id;
        }
        Invoice::deleted($hold);
        app(InvoiceService::class)->deleteDraft($invoice);

        return "deleted {$id}";
    }

    /**
     * A save of the branch $code, or the delete of the row $code, in its service's own transaction, so a deadlock ends it as it
     * ends a request. Held before its audit row: the row is written and the audit row's user, a lock of the users, still to come;
     * with --guarded held before a party or a tax is deleted, once nothing was found to name it.
     */
    private function beforeAudit(string $action, string $code): string
    {
        Auth::guard('sanctum')->setUser(User::query()->orderBy('id')->firstOrFail());
        $hold = fn () => usleep((int) $this->option('hold') * 1000);
        if ($this->option('guarded')) {
            Event::listen(['eloquent.deleting: '.Partner::class, 'eloquent.deleting: '.Tax::class], $hold);
        } else {
            AuditLog::creating($hold);
        }
        $branch = fn () => Branch::query()->where('code', $code)->firstOrFail();
        match ($action) {
            'rename-branch' => app(BranchService::class)->update($branch(), ['code' => $code, 'name' => "{$branch()->name} 2"]),
            'delete-branch' => app(BranchService::class)->delete($branch()),
            'delete-partner' => app(PartnerService::class)->delete(Partner::query()->where('code', $code)->firstOrFail()),
            'delete-tax' => app(TaxService::class)->delete(Tax::query()->where('code', $code)->firstOrFail()),
            default => throw new InvalidArgumentException('Unknown action.'),
        };

        return ($action === 'rename-branch' ? 'renamed' : 'deleted')." {$code}";
    }

    private function reverse(PostingService $posting, int $entry, string $date): ?string
    {
        Auth::setUser(User::query()->orderBy('id')->firstOrFail());

        return $posting->reverse(JournalEntry::query()->findOrFail($entry), $date, 'عكس القيد')->number;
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

    private function createTax(string $code): int
    {
        $first = Tax::query()->orderBy('id')->firstOrFail();

        return app(TaxService::class)->create(['code' => $code, 'name' => $code, 'rate' => '0',
            'sales_account_id' => $first->sales_account_id, 'purchase_account_id' => $first->purchase_account_id])->id;
    }

    private function approveInvoice(int $invoice): ?string
    {
        Auth::setUser(User::query()->orderBy('id')->firstOrFail());

        return app(InvoiceService::class)->approve(Invoice::query()->findOrFail($invoice))->number;
    }

    private function createPartner(string $code, string $account): int
    {
        return app(PartnerService::class)->create(self::customer($code, $account))->id;
    }

    private function movePartner(string $code, string $account): string
    {
        return app(PartnerService::class)->update(Partner::query()->where('code', $code)->firstOrFail(), self::customer($code, $account))->code;
    }

    private function createCashBox(string $account): int
    {
        // The guard a request signs in on, so the audit row names its user and MySQL checks that key, as in a request.
        Auth::guard('sanctum')->setUser(User::query()->orderBy('id')->firstOrFail());
        $ledger = Account::query()->where('code', $account)->firstOrFail();

        return app(CashAccountService::class)->create(['type' => 'cash', 'name' => $account, 'currency_id' => $ledger->currency_id, 'account_id' => $ledger->id])->id;
    }

    /** @return array<string, mixed> SavePartnerRequest's fields of a customer whose receivable account is $account, a code */
    private static function customer(string $code, string $account): array
    {
        return ['code' => $code, 'name' => $code, 'is_customer' => true, 'is_supplier' => false,
            'receivable_account_id' => Account::query()->where('code', $account)->firstOrFail()->id];
    }

    private function deleted(FiscalYearService $years, string $name): string
    {
        $years->delete(FiscalYear::query()->where('name', $name)->firstOrFail());

        return "deleted {$name}";
    }
}
