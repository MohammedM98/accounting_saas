<?php

use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Facade;

/*
| The bindings of {user}, {branch}, {account}, {currency}, {exchangeRate}, {fiscalYear} and {period} read the record inside the company and refuse the
| platform owner with 403 (SB-02). Staging runs route:cache, and a cached route list runs no routes
| file: a Route::bind there would be lost, and Laravel's implicit binding would read the record with
| no company (MissingTenant, a 500). So the bindings live in AppServiceProvider.
*/

it('keeps the company bindings when the route list is cached', function () {
    $testing = app();
    Artisan::call('route:cache');
    try {
        /** @var Application $cached a second application, booted as staging boots one, on the cached list */
        $cached = require base_path('bootstrap/app.php');
        $cached->make(Kernel::class)->bootstrap();

        expect($cached->routesAreCached())->toBeTrue();
        foreach (['user', 'branch', 'account', 'currency', 'exchangeRate', 'fiscalYear', 'period'] as $name) {
            expect($cached->make('router')->getBindingCallback($name))->not->toBeNull();
        }
    } finally {
        Container::setInstance($testing);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($testing);
        Artisan::call('route:clear');
    }
});
