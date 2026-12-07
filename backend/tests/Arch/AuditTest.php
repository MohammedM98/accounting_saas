<?php

use Tests\Arch\Scan;

/*
| R-11: every Eloquent model anywhere in app/ except AuditLog uses the Audited trait, so each create,
| change and delete of it writes its audit row (docs/packages/PK-03.md, PK-03-P3-01).
*/

it('fails on its fixture', function () {
    $fixture = 'Tests\Arch\fixtures\audit\Modules';

    expect(Scan::modelsWithoutAudit(Scan::fixture('audit'), ["{$fixture}\\Core\\Models\\AuditLog"]))
        ->toBe(["{$fixture}\\Trade\\Models\\Invoice", "{$fixture}\\Trade\\Services\\Draft"]);
});

it('every model is audited', function () {
    expect(Scan::modelsWithoutAudit(Scan::backend().'/app', ['App\Modules\Core\Models\AuditLog']))->toBe([]);
});
