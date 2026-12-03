<?php

namespace Tests\Support;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\User;
use App\Support\PublicRoutes;
use App\Support\TenantContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Auth;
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

    /**
     * Routes inside the /api/v1 group of routes/api.php, with its middleware and its public list:
     * GET test/context (the company the request runs as), GET test/branches/{branch} (a company
     * model bound from the path), POST test/echo (a write, for CSRF) and POST login, a stand-in for
     * PK-01-P3-03's sign-in that signs in the user it is given.
     */
    public static function company(): void
    {
        Route::middleware('api')->prefix('api/v1')->group(function () {
            Route::middleware(PublicRoutes::GROUP)->group(function () {
                Route::get('test/context', fn () => new JsonResource([
                    'tenant_id' => app(TenantContext::class)->has() ? app(TenantContext::class)->id() : null,
                ]));
                Route::get('test/branches/{branch}', fn (Branch $branch) => new JsonResource(['id' => $branch->id]));
                Route::post('test/echo', fn () => new JsonResource(['ok' => true]));
                Route::post('login', function (Request $request) {
                    Auth::guard('web')->login(User::forSignIn()->findOrFail($request->integer('user_id')));
                    $request->session()->regenerate();

                    return new JsonResource(['two_factor' => false]);
                });
            });
        });
        PublicRoutes::open();
    }

    public static function drop(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
}
