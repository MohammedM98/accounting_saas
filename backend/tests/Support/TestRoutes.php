<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/*
| PK-00 has no business endpoint and no table, so the rule tests reach R-09's doors through routes,
| a table and a Resource that live only for the test, built the way a package builds its own: a Form
| Request with the Amount rule, a decimal(18,4) column read through MoneyCast, a Resource that lists
| its fields.
*/
final class TestRoutes
{
    public const TABLE = 'r09_probes';

    /** POST api/v1/test/amounts (the Amount rule) and GET api/v1/test/amounts/{id} (the Resource). */
    public static function amounts(): void
    {
        Schema::dropIfExists(self::TABLE);
        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            $table->decimal('amount', 18, 4);
        });

        Route::post('api/v1/test/amounts', fn (ProbeAmountRequest $request) => new ProbeResource(
            ProbeAmount::query()->create($request->validated())
        ));
        Route::get('api/v1/test/amounts/{id}', fn (string $id) => new ProbeResource(ProbeAmount::query()->findOrFail($id)));
    }

    public static function drop(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
}
