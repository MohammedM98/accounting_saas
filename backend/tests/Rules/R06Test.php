<?php

namespace Tests\Rules\R06;

use App\Modules\Accounting\Models\ExchangeRate;
use App\Modules\Accounting\Services\ExchangeRateService;
use App\Modules\Core\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Tests\Support\Books;

/*
| R-06: a line keeps its currency, rate and base amount, never recalculated after posting
| (docs/rules.md). PK-05-P3-03 starts the file with the service's case; PK-05-P6-01 adds a deleted
| rate, the model, the builder, a reversal and the balances.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Books::company();
});

afterEach(fn () => app(TenantContext::class)->clear());

it('R-06 a posted line keeps 3.70 when the rate changes or is added', function () {
    /** @var User $owner */
    $owner = Auth::user();
    $rates = app(ExchangeRateService::class);
    $rates->create(['currency_id' => Books::cur('USD')->id, 'rate_date' => '2026-03-10', 'rate' => '3.70'], $owner);
    $entry = Books::posting()->post(Books::draft([Books::usd('1111', '100.00', '0', '3.70'), Books::line('3101', '0', '370.00')]));

    $rates->update(ExchangeRate::query()->firstOrFail(), ['rate' => '3.80']);
    $rates->create(['currency_id' => Books::cur('USD')->id, 'rate_date' => '2026-03-11', 'rate' => '3.90'], $owner);

    $line = $entry->lines()->firstOrFail();
    expect([$line->exchange_rate, $line->debit, $line->base_debit])->toBe(['3.70000000', '100.0000', '370.0000'])
        ->and($entry->refresh()->total_debit)->toBe('370.0000');
});
