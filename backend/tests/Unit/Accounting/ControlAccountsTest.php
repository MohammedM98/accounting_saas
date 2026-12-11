<?php

namespace Tests\Unit\Accounting\ControlAccounts;

use App\Modules\Accounting\Support\ControlAccounts;
use App\Modules\Trade\Models\Partner;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\Books;

/*
| The control accounts of the rules' "Words used" (docs/packages/PK-06.md section 1, PK-06-P3-01):
| receivables, payables, and every account a partner of the company names as its receivable or
| payable account, read with one query and kept for the request.
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());
afterEach(fn () => app(TenantContext::class)->clear());

it('receivables and payables are always control accounts', function () {
    Books::company();
    $control = app(ControlAccounts::class);

    expect($control->ids())->toEqualCanonicalizing([Books::acc('1102')->id, Books::acc('2101')->id])
        ->and($control->isControl(Books::acc('1102')->id))->toBeTrue()
        ->and($control->isControl(Books::acc('2101')->id))->toBeTrue()
        ->and($control->isControl(Books::acc('1101')->id))->toBeFalse()
        ->and($control->isControl(Books::acc('1106')->id))->toBeFalse();
});

it('an account a partner names becomes one', function () {
    Books::company();
    $control = app(ControlAccounts::class);
    [$advances, $accrued] = [Books::acc('1106')->id, Books::acc('2105')->id];
    expect($control->isControl($advances))->toBeFalse(); // read once, before the parties exist

    Partner::factory()->customer()->create(['code' => 'C-001', 'receivable_account_id' => $advances]);
    Partner::factory()->supplier()->create(['code' => 'S-001', 'payable_account_id' => $accrued]);

    // A saved party is seen in the same request, not only in the next one.
    expect($control->isControl($advances))->toBeTrue()
        ->and($control->isControl($accrued))->toBeTrue()
        ->and($control->ids())->toEqualCanonicalizing([Books::acc('1102')->id, Books::acc('2101')->id, $advances, $accrued]);

    // Another company's party makes nothing a control account here, and this company's makes nothing there.
    $other = Books::company('owner@other.test');
    expect($control->ids())->toEqualCanonicalizing([Books::acc('1102')->id, Books::acc('2101')->id])
        ->and(app(TenantContext::class)->run((int) $other->tenant_id, fn () => $control->isControl($advances)))->toBeFalse();
});

it('one query per request', function () {
    $owner = Books::company();
    Partner::factory()->customer()->create(['code' => 'C-001', 'receivable_account_id' => Books::acc('1106')->id]);
    $ids = [Books::acc('1101')->id, Books::acc('1102')->id, Books::acc('1106')->id, Books::acc('2101')->id];

    app()->forgetScopedInstances(); // a new request: nothing read yet
    app(TenantContext::class)->set((int) $owner->tenant_id);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $control = app(ControlAccounts::class);
    $answers = array_map(fn (int $id) => $control->isControl($id), $ids);
    $all = app(ControlAccounts::class)->ids();
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queries)->toBe(1)
        ->and($answers)->toBe([false, true, true, true])
        ->and($all)->toHaveCount(3);
});
