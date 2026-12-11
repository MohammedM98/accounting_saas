<?php

use App\Support\PublicRoutes;
use Illuminate\Support\Facades\Route;

/*
| The /api/v1 group (docs/packages/PK-01.md section 1). bootstrap/app.php loads this file under the
| prefix api and the api middleware group, which Sanctum's statefulApi() starts with the cookie
| session and CSRF of a request from the frontend's origin. Each module's routes.php holds its routes;
| every one of them needs a signed-in user except those on the public list of SB-01.
*/

Route::prefix('v1')->middleware(PublicRoutes::GROUP)->group(function () {
    require app_path('Modules/Core/routes.php');
    require app_path('Modules/Accounting/routes.php');
    require app_path('Modules/Trade/routes.php');
    require app_path('Modules/Platform/routes.php');
});

PublicRoutes::open();

// SB-05: Sanctum's own public route runs under the api limiter like every other route. It caps the
// work, not the `sessions` rows: StartSession runs before any route limiter. Sanctum registers the
// route when its provider boots, after this file is loaded, and names it after adding it.
app()->booted(function () {
    Route::getRoutes()->refreshNameLookups();
    (Route::getRoutes()->getByName('sanctum.csrf-cookie') ?? throw new LogicException('Sanctum\'s csrf-cookie route is missing.'))
        ->middleware('throttle:api');
});
