<?php

namespace Tests\Rules\R10;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Support\JournalWriteGuard;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use LogicException;
use RuntimeException;
use Tests\Support\Books;

/*
| R-10: only PostingService creates, changes or deletes journal rows (docs/rules.md). The models refuse
| every write unless JournalWriteGuard, opened only by PostingService, is open, and close it in finally.
| The static scan of app/ is tests/Arch/PostingGatewayTest.php.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Books::company();
});

afterEach(fn () => app(TenantContext::class)->clear());

/** @return array<string, mixed> */
function head(): array
{
    return ['entry_date' => '2026-03-10', 'description' => 'من خارج الخدمة', 'type' => 'manual', 'status' => 'draft'];
}

/** Every write from outside PostingService (create, the model, the builder) is refused and changes no row. */
function assertCreatesRefused(JournalEntry $draft): void
{
    $line = ['journal_entry_id' => $draft->id, 'line_no' => 9, 'account_id' => Books::acc('1101')->id,
        'currency_id' => Books::cur('ILS')->id, 'debit' => '1.0000'];
    $entries = JournalEntry::count();
    $lines = JournalLine::count();

    expect(fn () => JournalEntry::create(head()))->toThrow(LogicException::class, 'JournalEntry is written only through PostingService (R-10)')
        ->and(fn () => (new JournalEntry)->forceFill(head())->save())->toThrow(LogicException::class, 'JournalEntry is written only through PostingService (R-10)')
        ->and(fn () => JournalLine::create($line))->toThrow(LogicException::class, 'JournalLine is written only through PostingService (R-10)')
        ->and(fn () => $draft->lines()->create($line))->toThrow(LogicException::class, 'JournalLine is written only through PostingService (R-10)')
        ->and(fn () => JournalEntry::query()->insert([...head(), 'tenant_id' => $draft->tenant_id]))->toThrow(LogicException::class, 'insert is not allowed on the journal')
        ->and(fn () => JournalLine::query()->insert([...$line, 'tenant_id' => $draft->tenant_id]))->toThrow(LogicException::class, 'insert is not allowed on the journal')
        ->and(fn () => JournalEntry::query()->whereKey($draft->id)->update(['description' => 'تعديل']))->toThrow(LogicException::class, 'update is not allowed on the journal')
        ->and(fn () => JournalEntry::query()->whereKey($draft->id)->delete())->toThrow(LogicException::class, 'delete is not allowed on the journal')
        ->and(JournalEntry::count())->toBe($entries)
        ->and(JournalLine::count())->toBe($lines)
        ->and(JournalWriteGuard::isOpen())->toBeFalse();
}

it('R-10 only PostingService writes the journal', function () {
    $draft = Books::draft([Books::line('1101', '5.00')]);

    assertCreatesRefused($draft);
    // A draft's own model, outside the service, is refused too: the guard asks who writes, not what state.
    expect(fn () => $draft->forceFill(['description' => 'تعديل'])->save())->toThrow(LogicException::class, 'is written only through PostingService (R-10)')
        ->and(fn () => $draft->delete())->toThrow(LogicException::class, 'is written only through PostingService (R-10)')
        ->and($draft->refresh()->description)->toBe('قيد يدوي');
});

it('R-10 the guard is closed after a post that throws', function () {
    $draft = Books::draft([Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')]);
    // The post writes line 1's base amounts, then throws on line 2: half-way, inside the guard.
    JournalLine::updating(function (JournalLine $line): void {
        if ($line->line_no === 2) {
            throw new RuntimeException('half-way');
        }
    });

    expect(fn () => Books::posting()->post($draft))->toThrow(RuntimeException::class, 'half-way')
        ->and(JournalWriteGuard::isOpen())->toBeFalse();

    // The same process again: still refused, and the half-way post left nothing.
    assertCreatesRefused($draft);
    expect($draft->refresh()->status)->toBe(JournalEntryStatus::Draft)
        ->and($draft->number)->toBeNull()
        ->and($draft->lines()->pluck('base_debit')->all())->toBe(['0.0000', '0.0000']);
});
