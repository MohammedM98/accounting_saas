<?php

namespace Tests\Rules\R05;

use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Posting\EntryData;
use App\Modules\Core\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\Books;

/*
| R-05: a booked line is on a final, active account of the entry's company (docs/rules.md). PK-05-P3-03
| starts the file with the service's cases (PostingService::post and postNew); PK-05-P6-03 adds the
| API, the raw insert and the invoice.
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());

afterEach(fn () => app(TenantContext::class)->clear());

it('R-05 refuses a group account, a switched-off account and another company\'s account at posting', function () {
    $other = Books::company('owner@other.test');
    $foreign = Account::query()->where('code', '5206')->value('id');
    app(TenantContext::class)->clear();
    Books::company();
    expect(Account::query()->whereKey($foreign)->exists())->toBeFalse()
        ->and(User::query()->whereKey($other->id)->exists())->toBeFalse();

    $draft = Books::draft([Books::line('5206', '100.00'), Books::line('1101', '0', '100.00')]);
    Books::acc('5206')->forceFill(['is_active' => false])->save();
    Books::refused(fn () => Books::posting()->post($draft), 'account_inactive', 'lines.0.account_id');

    $lines = fn (array $first) => [$first, Books::line('3101', '0', '100.00')];
    Books::refused(fn () => Books::posting()->postNew(new EntryData(JournalEntryType::Opening, '2026-03-10', 'أرصدة',
        $lines(Books::line('11', '100.00')))), 'account_not_postable', 'lines.0.account_id');
    Books::refused(fn () => Books::posting()->postNew(new EntryData(JournalEntryType::Opening, '2026-03-10', 'أرصدة',
        $lines([...Books::line('1101', '100.00'), 'account_id' => $foreign]))), 'account_not_postable', 'lines.0.account_id');
});
