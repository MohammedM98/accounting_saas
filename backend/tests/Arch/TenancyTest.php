<?php

use Pest\Arch\Exceptions\ArchExpectationFailedException;
use Tests\Arch\Scan;

/*
| R-08: every model in app/Modules/<Module>/Models except Tenant and Plan uses BelongsToTenant (a
| Pest arch() rule), and withoutGlobalScope, withoutGlobalScopes, DB::table( and the other raw
| queries, raw connections and pivot relations of Scan::tenancy appear only in allow-list.php (a
| file scan).
*/

it('fails on its fixture', function () {
    $fixture = 'Tests\Arch\fixtures\tenancy\Modules';
    $models = fn () => expect(Scan::modelNamespaces(Scan::fixture('tenancy/Modules'), $fixture))
        ->classes()->toUseTrait(Scan::TENANT_TRAIT)
        ->ignoring(["{$fixture}\\Core\\Models\\Tenant", "{$fixture}\\Platform\\Models\\Plan"]);
    $file = 'tests/Arch/fixtures/tenancy/Modules/Trade/Services/InvoiceList.php';
    $tag = 'tests/Arch/fixtures/tenancy/Modules/Trade/Models/Tag.php';
    $report = 'tests/Arch/fixtures/tenancy/Modules/Trade/Services/PartnerReport.php';

    expect($models)->toThrow(ArchExpectationFailedException::class, 'tenancy/Modules/Trade/Models/Invoice.php')
        ->and(Scan::tenancy(Scan::fixture('tenancy')))->toBe([
            "{$tag}:18  ->belongsToMany(",
            "{$tag}:24  ->morphToMany(",
            "{$tag}:30  ->morphedByMany(",
            "{$file}:13  withoutGlobalScopes",
            "{$file}:14  withoutGlobalScope",
            "{$file}:15  DB::table(",
            "{$file}:16  ->table(",
            "{$file}:16  DB::connection(",
            "{$file}:17  DB::query(",
            "{$file}:18  DB::select(",
            "{$file}:19  DB::connection(",
            "{$file}:20  DB::getPdo(",
            "{$file}:21  DB::getReadPdo(",
            "{$file}:22  ->getConnection(",
            "{$file}:23  ->getQuery(",
            "{$file}:24  ->toBase(",
            "{$file}:25  DB::getRawPdo(",
            "{$file}:26  DB::selectFromWriteConnection(",
            "{$file}:27  ::resolveConnection(",
            "{$file}:28  newQueryWithoutScopes",
            "{$file}:29  newModelQuery",
            "{$file}:30  withoutGlobalScopesExcept",
            "{$file}:31  newQueryWithoutScope",
            "{$file}:32  newQueryForRestoration",
            "{$file}:33  toQuery",
            "{$file}:34  rawUpdate",
            "{$file}:35  fromQuery",
            "{$file}:36  setAllGlobalScopes",
            "{$file}:37  ->getBaseQuery(",
            "{$report}:5  ConnectionInterface",
            "{$report}:12  ConnectionInterface",
            "{$report}:16  ->join( without tenant_id",
            "{$report}:17  ->leftJoin( without tenant_id",
            "{$report}:19  app('db')",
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

it('names every method of Eloquent that drops the company scope', function () {
    // Every method named after a scope, a query or raw SQL is refused, or listed as keeping the scope.
    expect(array_diff(Scan::eloquentMethods('/scope|query|base|raw/i'), Scan::UNSCOPED, Scan::RAW_METHODS, Scan::KEEPS_SCOPE))
        ->toBe([]);
});

it('excuses one finding per allow-list reason, no more', function () {
    $findings = ['withoutGlobalScopes' => ['a.php:3  withoutGlobalScopes', 'a.php:9  withoutGlobalScopes']];

    expect(Scan::unexcused($findings, []))->toBe($findings['withoutGlobalScopes'])
        ->and(Scan::unexcused($findings, ['withoutGlobalScopes' => ['PK-10', 'PK-10 again']]))->toBe([])
        ->and(Scan::unexcused($findings, ['withoutGlobalScopes' => ['PK-10']]))->toBe($findings['withoutGlobalScopes'])
        ->and(Scan::unexcused($findings, ['DB::table(' => ['other kind']]))->toBe($findings['withoutGlobalScopes']);
});
