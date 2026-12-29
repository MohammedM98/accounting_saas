<?php

use Tests\Arch\Scan;

/*
| V-23: the calculators (`*Calculator.php` under app/Modules) and the entry builders
| (`*EntryBuilder.php`) make no query: no facade or database import, no DB, no method call on an
| object or model, no static call but on Money, self or static and `::of(` of an exception, no
| container (app(, resolve(), and no attribute read but the plain columns of PURE_ATTRIBUTES, so a
| relation is never loaded lazily. They take arrays and models already read by their caller.
*/

it('fails on its fixture', function () {
    $calculator = 'tests/Arch/fixtures/pure/Modules/Trade/Services/PriceCalculator.php';
    $builder = 'tests/Arch/fixtures/pure/Modules/Trade/Posting/LineEntryBuilder.php';

    expect(Scan::impure(Scan::fixture('pure')))->toBe([
        "{$builder}:5  use Illuminate\\Database\\Eloquent\\Builder",
        "{$builder}:11  ->all(",
        "{$builder}:11  ->get(",
        "{$builder}:11  ->items(",
        "{$calculator}:7  use Illuminate\\Support\\Facades\\DB",
        "{$calculator}:13  ->value(",
        "{$calculator}:13  DB::table(",
        "{$calculator}:14  ->items",
        "{$calculator}:15  ->currency",
        "{$calculator}:16  ->value(",
        "{$calculator}:16  Invoice::query(",
        "{$calculator}:17  ->load(",
        "{$calculator}:18  app(",
        "{$calculator}:21  ->\$name",
        "{$calculator}:21  ->{",
        "{$calculator}:21  Invoice::of(",
        "{$calculator}:21  data_get(",
        "{$calculator}:23  ->paid_amount",
    ]);
});

it('passes on app/', function () {
    expect(Scan::impure(Scan::backend().'/app/Modules'))->toBe([]);
});

it('scans InvoiceCalculator and EntryCalculator', function () {
    expect(Scan::pureFiles(Scan::backend().'/app/Modules'))->toContain(
        'app/Modules/Trade/Services/InvoiceCalculator.php',
        'app/Modules/Accounting/Services/EntryCalculator.php',
    );
});
