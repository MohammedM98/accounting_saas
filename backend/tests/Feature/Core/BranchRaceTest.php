<?php

namespace Tests\Feature\Core\BranchRace;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\BranchService;
use App\Modules\Trade\Models\CashAccount;
use App\Modules\Trade\Models\Partner;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Books;
use Tests\Support\Probe;
use Tests\Support\StarterPlan;

use function Pest\Laravel\actingAs;

/*
| AUDIT-FX-10, decision 163: a request that names a branch while a real process (accounting:probe rename-branch or
| delete-branch) saves or deletes it, or another one. The probe has written the branch and waits 1,500 ms before its audit
| row, which needs its user, so a user's save that already held the users and then asked for the branch would deadlock with it.
| The probe must see committed rows, so this file truncates instead of using RefreshDatabase's transaction, and empties
| the tables again after each test.
*/

uses(DatabaseTruncation::class);

beforeEach(function () {
    Notification::fake();
    StarterPlan::restore(); // DatabaseTruncation emptied plans too (decision 96)
    Books::company();
    Branch::create(['code' => 'RAM', 'name' => 'رام الله']);
});

afterEach(function () {
    app(TenantContext::class)->clear();
    Schema::withoutForeignKeyConstraints(function () {
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if ($table !== 'migrations') {
                DB::table($table)->truncate();
            }
        }
    });
    StarterPlan::restore(); // every database has the registration plan (decision 96)
});

function ram(): Branch
{
    return Branch::query()->where('code', 'RAM')->firstOrFail();
}

/**
 * The owner's request, sent while the probe runs $action on the branch $code; it waited for the probe.
 *
 * @param  array<string, mixed>  $body
 * @return array{string, TestResponse<Response>} the probe's outcome and the answer
 */
function beside(string $action, string $code, string $method, string $uri, array $body): array
{
    $owner = User::query()->orderBy('id')->firstOrFail();
    Auth::forgetGuards();
    $answers = [];
    [$done, $waited] = Probe::beside($action, [$code], function () use ($owner, $method, $uri, $body, &$answers) {
        $answers[] = actingAs($owner, 'web')->json($method, "/api/v1/{$uri}", $body);
    });
    app(TenantContext::class)->set((int) $owner->tenant_id); // the request left no company behind
    expect($waited)->toBeGreaterThan(200);

    return [$done, $answers[0]];
}

/** @return array<string, mixed> UpdateUserRequest's body: $user as stored, on $branch */
function on(?Branch $branch, User $user): array
{
    return [...$user->only(['name', 'email', 'phone', 'role_id']), 'branch_id' => $branch?->id];
}

it('a user moved to a branch while it is saved: both land', function () {
    $user = User::factory()->role('viewer')->create();

    [$saved, $answer] = beside('rename-branch', 'RAM', 'PUT', "users/{$user->id}", on(ram(), $user));

    $answer->assertOk()->assertJsonPath('data.branch.id', ram()->id);
    expect($saved)->toBe('renamed RAM')->and(ram()->name)->toBe('رام الله 2')->and($user->refresh()->branch_id)->toBe(ram()->id);
});

it('a user moved to a branch while it is deleted is refused on branch_id', function () {
    $user = User::factory()->role('viewer')->create();

    [$deleted, $answer] = beside('delete-branch', 'RAM', 'PUT', "users/{$user->id}", on(ram(), $user));

    $answer->assertUnprocessable()->assertJsonPath('code', 'validation_failed')->assertJsonStructure(['errors' => ['branch_id']]);
    expect($deleted)->toBe('deleted RAM')->and($user->refresh()->branch_id)->toBeNull();
});

it('a user left with no branch while another branch is deleted: both land', function () {
    // The first branch in the index of users.branch_id: its delete locks the place just before it, where users with no branch end.
    app(BranchService::class)->makeDefault(ram());
    User::query()->update(['branch_id' => ram()->id]);
    $user = User::factory()->role('viewer')->create(['branch_id' => ram()->id]);

    [$deleted, $answer] = beside('delete-branch', 'MAIN', 'PUT', "users/{$user->id}", on(null, $user));

    $answer->assertOk()->assertJsonPath('data.branch', null);
    expect($deleted)->toBe('deleted MAIN')->and($user->refresh()->branch_id)->toBeNull();
});

it('a row saved on a branch while it is deleted is refused on branch_id, as a moment later', function (string $uri, callable $fields) {
    $body = [...$fields(), 'branch_id' => ram()->id];

    [$deleted, $answer] = beside('delete-branch', 'RAM', 'POST', $uri, $body);

    $answer->assertUnprocessable()->assertExactJson(['message' => __('errors.validation_failed', [], 'ar'), 'code' => 'validation_failed',
        'errors' => ['branch_id' => [__('errors.validation_failed', [], 'ar')]]]);
    expect($deleted)->toBe('deleted RAM')->and(DB::table(str_replace('-', '_', $uri))->count())->toBe(0);
})->with([
    'a cash account' => ['cash-accounts', fn () => ['type' => 'bank', 'name' => 'بنك فلسطين', 'currency_id' => Books::cur('USD')->id,
        'account_id' => Books::acc('1111')->id]],
    'a draft entry' => ['journal-entries', fn () => [...Books::head(), 'lines' => [Books::line('1101', '5.00'), Books::line('3101', '0', '5.00')]]],
    'a draft invoice' => ['invoices', fn () => ['type' => 'sales', 'partner_id' => Partner::factory()->customer()->create()->id,
        'invoice_date' => '2026-03-10', 'currency_id' => Books::cur('ILS')->id, 'items' => [Books::item('4101', '5.00')]]],
]);

it('a cash account moved to a branch while it is deleted is refused on branch_id', function () {
    $bank = CashAccount::create(['type' => 'bank', 'name' => 'بنك فلسطين', 'currency_id' => Books::cur('USD')->id, 'account_id' => Books::acc('1111')->id]);

    [$deleted, $answer] = beside('delete-branch', 'RAM', 'PUT', "cash-accounts/{$bank->id}", ['name' => 'بنك فلسطين', 'branch_id' => ram()->id]);

    $answer->assertUnprocessable()->assertJsonPath('code', 'validation_failed')->assertJsonStructure(['errors' => ['branch_id']]);
    expect($deleted)->toBe('deleted RAM')->and($bank->refresh()->branch_id)->toBeNull();
});
