<?php

use Tests\Arch\Scan;

/*
| R-09: no float type, (float), floatval(, round(, number_format( and no + - * / on an operand
| named like an amount in app/Modules; no ->float( or ->double( in database/migrations.
*/

it('R-09 no float on money: fails on its fixture', function () {
    $file = 'tests/Arch/fixtures/money/Modules/Trade/Services/Totals.php';
    $migration = 'tests/Arch/fixtures/money/migrations/2026_01_01_000000_create_rates_table.php';

    expect(Scan::money(Scan::fixture('money/Modules'), Scan::fixture('money/migrations')))->toBe([
        "{$file}:9  float type",
        "{$file}:12  float type",
        "{$file}:14  (float)",
        "{$file}:15  arithmetic * on amount",
        "{$file}:15  floatval(",
        "{$file}:16  arithmetic += on total",
        "{$file}:17  number_format(",
        "{$file}:17  round(",
        "{$file}:18  arithmetic - on debit",
        "{$file}:19  arithmetic * on balance",
        "{$file}:20  arithmetic * on amount",
        "{$file}:20  arithmetic * on amount",
        "{$file}:20  arithmetic + on amount",
        "{$file}:21  arithmetic % on amount",
        "{$file}:21  arithmetic ** on amount",
        "{$file}:21  arithmetic + on amount",
        "{$migration}:13  ->float(",
        "{$migration}:14  ->double(",
    ]);
});

it('R-09 no float on money: passes on app/', function () {
    expect(Scan::money(Scan::backend().'/app/Modules', Scan::backend().'/database/migrations'))->toBe([]);
});
