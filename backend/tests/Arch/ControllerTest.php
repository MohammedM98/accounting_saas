<?php

use Tests\Arch\Scan;

/*
| Conventions C3: a controller authorizes, calls one service method and returns a resource. No
| class in app/Modules/<Module>/Http/Controllers queries (DB::, ::query(, ::where(, ->where(, ::find(,
| ->get(, ->sum( and their kin) or calculates (Money::, bcmath, + - * /).
*/

it('fails on its fixture', function () {
    $file = 'tests/Arch/fixtures/controller/Modules/Trade/Http/Controllers/InvoiceController.php';

    expect(Scan::controllers(Scan::fixture('controller/Modules')))->toBe([
        "{$file}:14  DB::",
        "{$file}:15  ::query(",
        "{$file}:16  ::where(",
        "{$file}:17  ::find(",
        "{$file}:18  ->where(",
        "{$file}:18  ::all(",
        "{$file}:19  ->get(",
        "{$file}:19  arithmetic +",
        "{$file}:21  ->sum(",
        "{$file}:21  Money::",
        "{$file}:21  bcadd(",
    ]);
});

it('passes on app/', function () {
    expect(Scan::controllers(Scan::backend().'/app/Modules'))->toBe([]);
});
