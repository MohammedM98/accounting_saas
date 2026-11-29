<?php

use Pest\Arch\Exceptions\ArchExpectationFailedException;
use Tests\Arch\Scan;

/*
| R-08: every model in app/Modules/<Module>/Models except Tenant and Plan uses BelongsToTenant, and
| withoutGlobalScope, withoutGlobalScopes and DB::table( appear only in allow-list.php.
*/

it('fails on its fixture', function () {
    $fixture = 'Tests\Arch\fixtures\tenancy\Modules';
    $models = fn () => expect(Scan::modelNamespaces(Scan::fixture('tenancy/Modules'), $fixture))
        ->classes()->toUseTrait(Scan::TENANT_TRAIT)
        ->ignoring(["{$fixture}\\Core\\Models\\Tenant", "{$fixture}\\Platform\\Models\\Plan"]);

    expect($models)->toThrow(ArchExpectationFailedException::class, 'tenancy/Modules/Trade/Models/Invoice.php')
        ->and(Scan::tenancy(Scan::fixture('tenancy')))->toBe([
            'tests/Arch/fixtures/tenancy/Modules/Trade/Services/InvoiceList.php:13  withoutGlobalScopes',
            'tests/Arch/fixtures/tenancy/Modules/Trade/Services/InvoiceList.php:14  withoutGlobalScope',
            'tests/Arch/fixtures/tenancy/Modules/Trade/Services/InvoiceList.php:15  DB::table(',
            'tests/Arch/fixtures/tenancy/Modules/Trade/Services/InvoiceList.php:16  DB::table(',
        ]);
});

it('passes on app/', function () {
    expect(Scan::modelNamespaces(Scan::backend().'/app/Modules', 'App\Modules'))
        ->classes()->toUseTrait(Scan::TENANT_TRAIT)
        ->ignoring(['App\Modules\Core\Models\Tenant', 'App\Modules\Platform\Models\Plan'])
        ->and(Scan::tenancy(Scan::backend().'/app'))->toBe([]);
});
