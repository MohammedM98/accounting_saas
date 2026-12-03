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
});

PublicRoutes::open();

// SB-05: Sanctum's own public route starts a session (a row of `sessions`), so it runs under the api
// limiter too. Sanctum registers it when its provider boots, after this file is loaded.
app()->booted(function () {
    Route::getRoutes()->refreshNameLookups(); // the route is named after it is added
    Route::getRoutes()->getByName('sanctum.csrf-cookie')?->middleware('throttle:api');
});
