<?php

use Tests\Arch\Scan;

/*
| SB-08 and conventions C3: every public method of a controller in app/Modules/<Module>/Http/Controllers
| declares an API Resource (a JsonResource, a ResourceCollection) as its return type, or
| Illuminate\Http\Response for an empty 204 or a file, or the StreamedResponse of an export's file
| (screens S1, point 2), or a union of these; never a model, a collection, an array, a JsonResponse,
| a nullable type or no type. PHPStan (level 8) then holds each method to its declared type. The
| controllers call neither response(…) with a body nor ->json(.
*/

it('SB-08 every controller returns a Resource: fails on its fixture', function () {
    $file = 'tests/Arch/fixtures/response/Modules/Trade/Http/Controllers/InvoiceController.php';

    expect(Scan::responses(Scan::fixture('response/Modules')))->toBe([
        "{$file}:31  model(): Tests\\Arch\\fixtures\\tenancy\\Modules\\Trade\\Models\\Invoice",
        "{$file}:36  collection(): Illuminate\\Database\\Eloquent\\Collection",
        "{$file}:41  totals(): array",
        "{$file}:46  json(): Illuminate\\Http\\JsonResponse",
        "{$file}:48  ->json(",
        "{$file}:51  untyped(): no type",
        "{$file}:53  response(…)",
        "{$file}:56  maybe(): ?Tests\\Arch\\fixtures\\response\\Modules\\Trade\\Http\\Resources\\InvoiceResource",
        "{$file}:61  __invoke(): array",
    ]);
});

it('SB-08 every controller returns a Resource: passes on app/', function () {
    expect(Scan::responses(Scan::backend().'/app/Modules'))->toBe([]);
});
