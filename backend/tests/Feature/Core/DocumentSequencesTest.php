<?php

namespace Tests\Feature\Core\DocumentSequences;

use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Support\DocumentSequences;
use App\Support\Sequence;
use App\Support\TenantContext;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

/*
| The numbering tab of S1-12 (docs/packages/PK-03.md PK-03-P3-05): GET /api/v1/document-sequences
| lists the seven rows of one series with their example number, read-only (screens S1, point 14).
| Without filter[series] it answers the fiscal year that contains today in the company's time zone
| (decision 71; until PK-04-P3-07 the calendar year of today). FiscalYearsTest covers no year.
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());
afterEach(fn () => app(TenantContext::class)->clear());

function registered(string $email): User
{
    $owner = app(RegistrationService::class)->register(['name' => 'شركة النور للتجارة', 'legal_name' => null,
        'tax_number' => '562345678', 'base_currency_code' => 'ILS'],
        ['name' => 'سامي خليل', 'email' => $email, 'phone' => '0599123456', 'password' => 'Nour-Trade-2026!']);
    Auth::forgetGuards(); // registration signs its owner in

    return $owner;
}

/**
 * Runs $fn as $user's company inside one transaction, as PK-04's year and PK-05's posting do.
 *
 * @param  Closure(): mixed  $fn
 */
function inTransactionOf(User $user, Closure $fn): mixed
{
    return app(TenantContext::class)->run((int) $user->tenant_id, fn () => DB::transaction($fn));
}

/** @return TestResponse<Response> the rows of $series, or of the year that contains today */
function sequences(User $user, ?string $series = null): TestResponse
{
    Auth::forgetGuards(); // Sanctum's guard keeps the last user between calls of one test

    return actingAs($user, 'web')->getJson('/api/v1/document-sequences'.($series === null ? '' : '?'.http_build_query(['filter' => ['series' => $series]])));
}

it('lists seven rows with SI-2026-00001 as example', function () {
    $owner = registered('owner@nour.test');
    $other = registered('owner@other.test');
    inTransactionOf($owner, fn () => app(DocumentSequences::class)->createForYear('2026'));
    inTransactionOf($owner, fn () => app(DocumentSequences::class)->createForYear('2027'));
    inTransactionOf($other, fn () => app(DocumentSequences::class)->createForYear('2026'));
    // The owner's fiscal years 2026 and 2027, whose names are the series (decision 71).
    inTransactionOf($owner, fn () => [FiscalYear::factory()->create(),
        FiscalYear::factory()->create(['name' => '2027', 'start_date' => '2027-01-01', 'end_date' => '2027-12-31'])]);
    // Two journal numbers taken in 2026, one in the other company.
    inTransactionOf($owner, fn () => [app(Sequence::class)->next('journal_entry', '2026'), app(Sequence::class)->next('journal_entry', '2026')]);
    inTransactionOf($other, fn () => app(Sequence::class)->next('sales_invoice', '2026'));
    travelTo('2026-06-15 09:00:00');

    $rows = sequences($owner)->assertOk()->json('data');

    // The rows of the database file's order, with exactly the fields of the contract.
    expect(array_column($rows, 'document_type'))->toBe(array_keys(DocumentSequences::PREFIXES))
        ->and(array_keys($rows[0]))->toBe(['id', 'document_type', 'series', 'prefix', 'next_number', 'padding', 'example'])
        ->and(array_column($rows, 'example'))->toBe(['JV-2026-00003', 'SI-2026-00001', 'PI-2026-00001', 'SR-2026-00001',
            'PR-2026-00001', 'RV-2026-00001', 'PV-2026-00001'])
        ->and($rows[1])->toMatchArray(['document_type' => 'sales_invoice', 'series' => '2026', 'prefix' => 'SI', 'next_number' => 1,
            'padding' => 5, 'example' => 'SI-2026-00001'])
        ->and(array_column($rows, 'id'))->toBe(app(TenantContext::class)->run((int) $owner->tenant_id,
            fn () => DB::table('document_sequences')->where('tenant_id', $owner->tenant_id)->where('series', '2026')
                ->orderByRaw("FIELD(document_type, 'journal_entry', 'sales_invoice', 'purchase_invoice', 'sales_return', 'purchase_return', 'receipt_voucher', 'payment_voucher')")
                ->pluck('id')->all()));

    // A series by its name; a series with no rows is an empty list.
    expect(array_column(sequences($owner, '2027')->assertOk()->json('data'), 'example')[0])->toBe('JV-2027-00001');
    sequences($owner, '2030')->assertOk()->assertExactJson(['data' => []]);
    // An empty series is the year that contains today.
    expect(sequences($owner, '')->assertOk()->json('data.0.example'))->toBe('JV-2026-00003');
    sequences($owner, str_repeat('9', 21))->assertStatus(422)->assertJsonPath('code', 'validation_failed');

    // Today in the company's time zone (Asia/Hebron, UTC+2 in winter): 31/12/2026 23:30 UTC is already 2027 there.
    travelTo('2026-12-31 23:30:00');
    expect(sequences($owner)->json('data.0.example'))->toBe('JV-2027-00001');
    travelTo('2026-12-31 21:30:00');
    expect(sequences($owner)->json('data.0.example'))->toBe('JV-2026-00003');

    // The other company sees its own numbers only.
    expect(array_column(sequences($other, '2026')->json('data'), 'example')[1])->toBe('SI-2026-00002')
        ->and(sequences($other, '2027')->json('data'))->toBe([]);
})->group('books-unchecked'); // takes numbers with no document (books:check query 9; docs/tests.md section 6)

it('is the owner\'s and read-only', function () {
    $owner = registered('owner@nour.test');
    foreach (['accountant', 'data_entry', 'viewer'] as $role) {
        $user = app(TenantContext::class)->run((int) $owner->tenant_id, fn () => User::factory()->role($role)->create(['email' => "{$role}@nour.test"]));
        sequences($user)->assertForbidden()->assertJsonPath('code', 'forbidden');
    }
    $id = DB::table('users')->insertGetId(['tenant_id' => null, 'is_platform_owner' => true, 'name' => 'Owner',
        'email' => 'owner@platform.test', 'password' => Hash::make('password')]);
    sequences(User::forSignIn()->findOrFail($id))->assertForbidden();

    // No write route (screens S1, point 14).
    $methods = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'api/v1/document-sequences'))
        ->flatMap(fn ($route) => $route->methods())->values()->all();
    expect($methods)->toBe(['GET', 'HEAD']);
});
