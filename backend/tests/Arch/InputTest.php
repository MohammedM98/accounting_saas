<?php

use Tests\Arch\Scan;

/*
| SB-04: all input passes a Form Request. No controller method in app/Modules/<Module>/Http/Controllers
| takes Illuminate\Http\Request or the bare FormRequest (read by reflection, so however imported),
| and no controller names them or the Request facade or calls request(. Nothing in app/ reads the
| whole input (->all(), ->input(), ->post(), ->query(), ->collect(), ->json() without a key,
| ->except( at all) on $request, request() or the facade, nor a controller on any receiver. No
| model has $guarded = [] and nothing calls Model::unguard().
*/

it('SB-04 every controller with input takes a Form Request: fails on its fixture', function () {
    $controller = 'tests/Arch/fixtures/input/Modules/Trade/Http/Controllers/InvoiceController.php';
    $invoice = 'tests/Arch/fixtures/input/Modules/Trade/Models/Invoice.php';
    $partner = 'tests/Arch/fixtures/input/Modules/Trade/Models/Partner.php';

    expect(Scan::input(Scan::fixture('input'), Scan::fixture('input/Modules')))->toBe([
        "{$controller}:5  Illuminate\\Foundation\\Http\\FormRequest",
        "{$controller}:6  Illuminate\\Http\\Request",
        "{$controller}:7  Illuminate\\Http\\Request",
        "{$controller}:8  Illuminate\\Support\\Facades\\Request",
        "{$controller}:19  update(Illuminate\\Http\\Request \$request)",
        "{$controller}:21  approve(Illuminate\\Http\\Request \$input)",
        "{$controller}:25  request(",
        "{$controller}:31  \$request->all()",
        "{$controller}:32  \$request->input()",
        "{$controller}:33  request(",
        "{$controller}:33  request()->all()",
        "{$controller}:34  \$request->except(",
        "{$controller}:37  destroy(Illuminate\\Foundation\\Http\\FormRequest \$request)",
        "{$controller}:39  Request::",
        "{$controller}:39  Request::all()",
        "{$controller}:44  ->all()",
        "{$controller}:45  ->except(",
        "{$invoice}:9  \$guarded = []",
        "{$partner}:13  unguard(",
    ]);
});

it('SB-04 every controller with input takes a Form Request: passes on app/', function () {
    expect(Scan::input(Scan::backend().'/app', Scan::backend().'/app/Modules'))->toBe([]);
});
