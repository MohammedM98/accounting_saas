<?php

namespace Tests\Feature\Security\AccountPicker;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Core\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\PdfText;
use Tests\Support\TwoCompanies;

use function Pest\Laravel\actingAs;

/*
| The account list of S2-01 is also every picker's (PK-04-P5-01): a filter by an id of another
| company finds nothing, in the list and in the export (SB-03), and a user who reads it for a picker,
| without accounts.view, gets the picker's fields and never a balance (screens S2, point 1).
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

/** @return TestResponse<Response> */
function listAs(User $user, string $uri): TestResponse
{
    Auth::forgetGuards();

    return actingAs($user, 'web')->getJson($uri)->assertOk();
}

it('SB-03 a filter by a group or a currency of another company lists nothing and exports no row', function () {
    $c = TwoCompanies::make();
    [$group, $usd] = $c->inA(function () {
        $usd = Currency::query()->where('code', 'USD')->sole();
        $banks = Account::query()->where('code', '1110')->sole();
        Account::create(['parent_id' => $banks->id, 'code' => '1111', 'name_ar' => 'بنك فلسطين دولار', 'name_en' => 'Bank of Palestine USD',
            'type' => $banks->type, 'normal_balance' => $banks->normal_balance, 'level' => $banks->level + 1, 'currency_id' => $usd->id]);

        return [$banks->id, $usd->id];
    });
    // A sees its own account through both filters, so the filters are not empty on their own.
    expect(array_column(listAs($c->a, "/api/v1/accounts?filter[currency_id]={$usd}")->json('data'), 'code'))->toBe(['1111'])
        ->and(array_column(listAs($c->a, "/api/v1/accounts?filter[parent_id]={$group}")->json('data'), 'code'))->toBe(['1111']);

    foreach (["filter[currency_id]={$usd}", "filter[parent_id]={$group}"] as $filter) {
        expect(listAs($c->b, "/api/v1/accounts?{$filter}")->json('data'))->toBe([]);
        $pdf = PdfText::of((string) listAs($c->b, "/api/v1/accounts/export?format=pdf&{$filter}")->getContent());
        expect($pdf)->not->toContain('بنك فلسطين دولار')->and($pdf)->not->toContain('1111');
    }
});

it('a picker user without accounts.view gets no balance and no export', function () {
    $c = TwoCompanies::make();
    $clerk = $c->inA(fn () => User::factory()->role('data_entry')->create(['email' => 'clerk@a.test']));

    $rows = listAs($clerk, '/api/v1/accounts?include=balance&balance_date=2026-12-31&filter[postable]=1')->json('data');

    expect($rows)->not->toBeEmpty();
    foreach ($rows as $row) {
        expect($row)->not->toHaveKey('balance')->and($row)->not->toHaveKey('balance_side');
    }
    Auth::forgetGuards();
    actingAs($clerk, 'web')->get('/api/v1/accounts/export?format=xlsx', ['Accept' => 'application/json'])->assertForbidden();
});
