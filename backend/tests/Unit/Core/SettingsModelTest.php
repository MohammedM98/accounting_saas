<?php

namespace Tests\Unit\Core\SettingsModel;

use App\Modules\Core\Models\DocumentSequence;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\TenantSetting;
use App\Support\MissingTenant;
use App\Support\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| The tenant_settings and document_sequences tables of database section 3 (PK-03): company-owned
| (BelongsToTenant), one setting per key and one sequence per type and series in a company, and the
| keys and indexes database.md gives them.
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

/** Runs $fn as $tenant. */
function asCompany(Tenant $tenant, callable $fn): mixed
{
    return app(TenantContext::class)->run($tenant->id, $fn);
}

/**
 * The unique keys of $table as comma-joined column lists, and its foreign keys.
 *
 * @return array{unique: array<int, string>, foreign: array<int, array{list<string>, string, string|null, string|null}>}
 */
function keysOf(string $table): array
{
    return [
        'unique' => collect(Schema::getIndexes($table))->where('unique', true)->map(fn (array $i) => implode(',', $i['columns']))->sort()->values()->all(),
        'foreign' => collect(Schema::getForeignKeys($table))
            ->map(fn (array $f) => [$f['columns'], $f['foreign_table'], $f['on_delete'], $f['on_update']])->values()->all(),
    ];
}

it('R-08 settings and sequences are scoped to the company', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $ours = asCompany($a, fn () => TenantSetting::factory()->create(['key' => 'require_two_factor', 'value' => true]));
    $theirs = asCompany($b, fn () => TenantSetting::factory()->create(['key' => 'require_two_factor', 'value' => false]));
    $ourSequence = asCompany($a, fn () => DocumentSequence::factory()->create());
    $theirSequence = asCompany($b, fn () => DocumentSequence::factory()->create());

    asCompany($a, function () use ($a, $ours, $theirs, $ourSequence, $theirSequence) {
        expect(TenantSetting::pluck('id')->all())->toBe([$ours->id])
            ->and(TenantSetting::find($theirs->id))->toBeNull()
            ->and(DocumentSequence::pluck('id')->all())->toBe([$ourSequence->id])
            ->and(DocumentSequence::find($theirSequence->id))->toBeNull()
            // tenant_id comes from the company, never from input.
            ->and(TenantSetting::create(['key' => 'company_phone', 'value' => '0599000000', 'tenant_id' => 999])->tenant_id)->toBe($a->id)
            ->and(DocumentSequence::create(['document_type' => 'sales_invoice', 'series' => '2026', 'prefix' => 'SI', 'tenant_id' => 999])->tenant_id)->toBe($a->id);
    });

    // value is JSON: what is saved is read back with its type, and NULL stays NULL.
    $values = ['company_address' => ['line' => 'رام الله', 'po_box' => 12], 'default_branch_id' => 7, 'fiscal_year_start_month' => 1, 'invoice_footer' => null];
    asCompany($a, fn () => collect($values)->each(fn ($value, $key) => TenantSetting::create(['key' => $key, 'value' => $value])));
    asCompany($a, function () use ($values) {
        foreach ($values as $key => $value) {
            expect(TenantSetting::where('key', $key)->sole()->value)->toBe($value);
        }
        expect(TenantSetting::where('key', 'require_two_factor')->sole()->value)->toBeTrue();
    });
    expect(DB::table('tenant_settings')->where(['tenant_id' => $a->id, 'key' => 'invoice_footer'])->value('value'))->toBeNull()
        ->and(DB::table('tenant_settings')->where(['tenant_id' => $b->id, 'key' => 'require_two_factor'])->value('value'))->toBe('false');

    expect(fn () => TenantSetting::count())->toThrow(MissingTenant::class)
        ->and(fn () => DocumentSequence::count())->toThrow(MissingTenant::class);
});

it('one row per key per company', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    asCompany($a, fn () => TenantSetting::factory()->create(['key' => 'company_email', 'value' => 'a@example.com']));
    asCompany($b, fn () => TenantSetting::factory()->create(['key' => 'company_email', 'value' => 'b@example.com']));

    expect(fn () => asCompany($a, fn () => TenantSetting::factory()->create(['key' => 'company_email'])))
        ->toThrow(UniqueConstraintViolationException::class)
        // key is a reserved word in MySQL: raw SQL quotes it (database, point 8).
        ->and(DB::select('select `key`, value from tenant_settings where tenant_id = ?', [$a->id]))
        ->toEqual([(object) ['key' => 'company_email', 'value' => '"a@example.com"']])
        ->and(DB::table('tenant_settings')->count())->toBe(2)
        ->and(keysOf('tenant_settings'))->toBe([
            'unique' => ['id', 'tenant_id,id', 'tenant_id,key'],
            'foreign' => [[['tenant_id'], 'tenants', 'restrict', 'restrict']],
        ]);
});

it('one row per type and series per company', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $first = asCompany($a, fn () => DocumentSequence::factory()->create(['document_type' => 'journal_entry', 'series' => '2026', 'prefix' => 'JV']));
    asCompany($a, fn () => DocumentSequence::factory()->create(['document_type' => 'journal_entry', 'series' => '2027', 'prefix' => 'JV']));
    asCompany($b, fn () => DocumentSequence::factory()->create(['document_type' => 'journal_entry', 'series' => '2026', 'prefix' => 'JV']));

    expect(fn () => asCompany($a, fn () => DocumentSequence::factory()->create(['document_type' => 'journal_entry', 'series' => '2026', 'prefix' => 'JV'])))
        ->toThrow(UniqueConstraintViolationException::class)
        ->and(DB::table('document_sequences')->count())->toBe(3)
        // The columns' defaults: series '', next_number 1, padding 5, also on a new instance.
        ->and((array) DB::selectOne('select series, next_number, padding from document_sequences where id = ?', [
            DB::table('document_sequences')->insertGetId(['tenant_id' => $a->id, 'document_type' => 'sales_invoice', 'prefix' => 'SI']),
        ]))->toBe(['series' => '', 'next_number' => 1, 'padding' => 5])
        ->and($first->only('next_number', 'padding'))->toBe(['next_number' => 1, 'padding' => 5])
        ->and(keysOf('document_sequences'))->toBe([
            'unique' => ['id', 'tenant_id,document_type,series', 'tenant_id,id'],
            'foreign' => [[['tenant_id'], 'tenants', 'restrict', 'restrict']],
        ]);
});
