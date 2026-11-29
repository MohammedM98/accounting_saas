<?php

use Pest\Arch\Exceptions\ArchExpectationFailedException;
use Tests\Arch\Scan;

/*
| R-08: every model in app/Modules/<Module>/Models except Tenant and Plan uses BelongsToTenant (a
| Pest arch() rule), and withoutGlobalScope, withoutGlobalScopes, DB::table( and the other raw
| queries of Scan::tenancy appear only in allow-list.php (a file scan).
*/

it('fails on its fixture', function () {
    $fixture = 'Tests\Arch\fixtures\tenancy\Modules';
    $models = fn () => expect(Scan::modelNamespaces(Scan::fixture('tenancy/Modules'), $fixture))
        ->classes()->toUseTrait(Scan::TENANT_TRAIT)
        ->ignoring(["{$fixture}\\Core\\Models\\Tenant", "{$fixture}\\Platform\\Models\\Plan"]);
    $file = 'tests/Arch/fixtures/tenancy/Modules/Trade/Services/InvoiceList.php';

    expect($models)->toThrow(ArchExpectationFailedException::class, 'tenancy/Modules/Trade/Models/Invoice.php')
        ->and(Scan::tenancy(Scan::fixture('tenancy')))->toBe([
            "{$file}:13  withoutGlobalScopes",
            "{$file}:14  withoutGlobalScope",
            "{$file}:15  DB::table(",
            "{$file}:16  ->table(",
            "{$file}:17  DB::query(",
            "{$file}:18  DB::select(",
        ]);
});

arch('passes on app/: every model uses BelongsToTenant', function () {
    expect(Scan::modelNamespaces(Scan::backend().'/app/Modules', 'App\Modules'))
        ->classes()->toUseTrait(Scan::TENANT_TRAIT)
        ->ignoring(['App\Modules\Core\Models\Tenant', 'App\Modules\Platform\Models\Plan']);
});

it('passes on app/: no query skips the company scope', function () {
    expect(Scan::tenancy(Scan::backend().'/app'))->toBe([]);
});

it('excuses one finding per allow-list reason, no more', function () {
    $findings = ['withoutGlobalScopes' => ['a.php:3  withoutGlobalScopes', 'a.php:9  withoutGlobalScopes']];

    expect(Scan::unexcused($findings, []))->toBe($findings['withoutGlobalScopes'])
        ->and(Scan::unexcused($findings, ['withoutGlobalScopes' => ['PK-10', 'PK-10 again']]))->toBe([])
        ->and(Scan::unexcused($findings, ['withoutGlobalScopes' => ['PK-10']]))->toBe($findings['withoutGlobalScopes'])
        ->and(Scan::unexcused($findings, ['DB::table(' => ['other kind']]))->toBe($findings['withoutGlobalScopes']);
});
