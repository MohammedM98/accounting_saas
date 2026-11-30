<?php

use Tests\Arch\Scan;

/*
| R-09: no float type, (float), floatval(, round(, number_format(, no float cast by name, no bc*,
| array_sum(, array_product(, ->sum(, ->avg( or ->average(, and no + - * / on an operand named like
| an amount in app/Modules; no ->float( or ->double( in database/migrations.
*/

it('R-09 no float on money: fails on its fixture', function () {
    $file = 'tests/Arch/fixtures/money/Modules/Trade/Services/Totals.php';
    $migration = 'tests/Arch/fixtures/money/migrations/2026_01_01_000000_create_rates_table.php';

    expect(Scan::money(Scan::fixture('money/Modules'), Scan::fixture('money/migrations')))->toBe([
        "{$file}:10  float type",
        "{$file}:13  float type",
        "{$file}:15  (float)",
        "{$file}:16  arithmetic * on amount",
        "{$file}:16  floatval(",
        "{$file}:17  arithmetic += on total",
        "{$file}:18  number_format(",
        "{$file}:18  round(",
        "{$file}:19  arithmetic - on debit",
        "{$file}:20  arithmetic * on balance",
        "{$file}:21  arithmetic * on amount",
        "{$file}:21  arithmetic * on amount",
        "{$file}:21  arithmetic + on amount",
        "{$file}:22  arithmetic % on amount",
        "{$file}:22  arithmetic ** on amount",
        "{$file}:22  arithmetic + on amount",
        "{$file}:44  float cast 'double'",
        "{$file}:44  float cast 'float'",
        "{$file}:44  float cast 'real'",
        "{$file}:45  ->average(",
        "{$file}:45  ->avg(",
        "{$file}:45  ->sum(",
        "{$file}:46  array_product(",
        "{$file}:46  array_sum(",
        "{$file}:46  bcadd(",
        "{$file}:47  arithmetic - on cost",
        "{$file}:48  ::sum(",
        "{$migration}:13  ->float(",
        "{$migration}:14  ->double(",
    ]);
});

it('R-09 no float on money: passes on app/', function () {
    expect(Scan::money(Scan::backend().'/app/Modules', Scan::backend().'/database/migrations'))->toBe([]);
});
