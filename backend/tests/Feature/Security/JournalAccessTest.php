<?php

namespace Tests\Feature\Security\JournalAccess;

use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Posting\EntryData;
use App\Modules\Core\Abilities;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Permission;
use App\Modules\Core\Models\Role;
use App\Modules\Core\Models\User;
use App\Modules\Trade\Models\Partner;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\Books;

use function Pest\Laravel\actingAs;

/*
| The security walk of PK-05 (PK-05-P5-01) where a special-care point had no test of its own:
| SB-02, the `can` of an entry (what S2-06 and S2-07 show) agrees with what its routes answer, for the
| four roles and for a role holding one journal ability, on manual, opening and document entries in every state; SB-03, every id of the entry form, the head's
| and each line's, and the ledger's branch and cost-center filters, is read inside the company.
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());
afterEach(fn () => app(TenantContext::class)->clear());

/**
 * A user of the company in context whose own role holds only $abilities.
 *
 * @param  list<string>  $abilities
 */
function holding(string $key, array $abilities): User
{
    $role = Role::factory()->create(['key' => $key]);
    foreach ($abilities as $ability) {
        Permission::factory()->create(['role_id' => $role->id, 'ability' => $ability]);
    }

    return User::factory()->create(['role_id' => $role->id]);
}

/**
 * A new entry of the owner's, in $state: draft, posted, reversed (the original), reversal (the reversing entry),
 * opening (posted by the import's postNew), or document (a sales invoice's entry, which has a source, as the
 * closing entry has its year).
 */
function entryIn(User $owner, string $state): JournalEntry
{
    Auth::forgetGuards();
    Auth::setUser($owner); // PostingService writes created_by and posted_by from the signed-in user
    $lines = [Books::line('1101', '100.00'), Books::line('3101', '0', '100.00')];
    if (in_array($state, ['opening', 'document'], true)) {
        $source = null;
        if ($state === 'document') {
            $source = new class extends Model {};
            $source->setTable('invoices')->forceFill(['id' => 7])->exists = true;
        }

        return Books::posting()->postNew(new EntryData($state === 'opening' ? JournalEntryType::Opening : JournalEntryType::SalesInvoice,
            '2026-03-10', 'قيد', $lines, source: $source));
    }
    $draft = Books::draft($lines);
    if ($state === 'draft') {
        return $draft;
    }
    $posted = Books::posting()->post($draft);
    if ($state === 'posted') {
        return $posted;
    }
    $reversal = Books::posting()->reverse($posted, '2026-03-20', 'عكس');

    return $state === 'reversal' ? $reversal : $posted->refresh();
}

it('SB-02 an entry\'s can agrees with what its routes answer, for every role', function () {
    $owner = Books::company();
    $users = ['owner' => $owner];
    foreach (Abilities::roles() as $role) {
        $users[$role] ??= User::factory()->role($role)->create();
    }
    foreach (['journal.create', 'journal.post', 'journal.reverse'] as $ability) {
        $users[$ability] = holding("only {$ability}", ['journal.view', $ability]);
    }
    $actions = [
        'update' => fn (int $id) => ['PUT', "/api/v1/journal-entries/{$id}", Books::head() + ['lines' => [Books::line('1101', '5.00')]]],
        'delete' => fn (int $id) => ['DELETE', "/api/v1/journal-entries/{$id}", []],
        'post' => fn (int $id) => ['POST', "/api/v1/journal-entries/{$id}/post", []],
        'reverse' => fn (int $id) => ['POST', "/api/v1/journal-entries/{$id}/reverse", ['entry_date' => '2026-03-25', 'description' => 'عكس']],
    ];

    foreach ($users as $who => $user) {
        foreach (['draft', 'posted', 'reversed', 'reversal', 'opening', 'document'] as $state) {
            $id = null; // one entry per user and state, until an action succeeds and changes it
            foreach ($actions as $action => $call) {
                $id ??= entryIn($owner, $state)->id;
                Auth::forgetGuards();
                $read = actingAs($user)->getJson("/api/v1/journal-entries/{$id}");
                // A user who cannot read the entry is shown no action, so every route must refuse them.
                $can = $read->isOk() ? $read->json("data.can.{$action}") : false;
                [$method, $path, $body] = $call($id);
                Auth::forgetGuards();
                $status = actingAs($user)->json($method, $path, $body)->getStatusCode();
                $done = $status >= 200 && $status < 300;
                expect($done)->toBe($can, "{$who} on a {$state} entry: can.{$action} is ".json_encode($can).", the route answered {$status}");
                if ($done) {
                    $id = null;
                }
            }
        }
    }
});

it('SB-03 every id of the entry form and of the ledger filters is read inside the company', function () {
    Books::company('owner@other.test');
    $theirs = ['branch_id' => Branch::query()->sole()->id, 'account_id' => Books::acc('1101')->id,
        'cost_center_id' => CostCenter::query()->where('code', '11')->sole()->id, 'currency_id' => Books::cur('ILS')->id];
    $owner = Books::company();
    $draft = entryIn($owner, 'draft');
    $form = fn (array $head = [], array $line = []) => Books::head($head) + ['lines' => [Books::line('1101', '100.00', '0', $line), Books::line('3101', '0', '100.00')]];
    $before = DB::table('journal_entries')->get()->all();

    $cases = [
        'branch_id' => $form(['branch_id' => $theirs['branch_id']]),
        'lines.0.account_id' => $form([], ['account_id' => $theirs['account_id']]),
        'lines.0.cost_center_id' => $form([], ['cost_center_id' => $theirs['cost_center_id']]),
        'lines.0.currency_id' => $form([], ['currency_id' => $theirs['currency_id']]),
    ];
    foreach ($cases as $field => $body) {
        foreach (['POST' => '/api/v1/journal-entries', 'PUT' => "/api/v1/journal-entries/{$draft->id}"] as $method => $path) {
            actingAs($owner)->json($method, $path, $body)->assertStatus(422)->assertJsonPath('code', 'validation_failed')
                ->assertJsonValidationErrors([$field]);
        }
    }
    expect(DB::table('journal_entries')->get()->all())->toEqual($before)
        ->and(DB::table('journal_lines')->where('journal_entry_id', $draft->id)->value('debit'))->toBe('100.0000');

    // The ledger: another company's branch and cost center are refused on their own field, as its account is.
    $ledger = ['account_id' => Books::acc('1101')->id, 'date_from' => '2026-03-01', 'date_to' => '2026-03-31'];
    foreach (['branch_id', 'cost_center_id'] as $filter) {
        foreach (['/api/v1/reports/general-ledger' => [], '/api/v1/reports/general-ledger/export' => ['format' => 'xlsx']] as $path => $extra) {
            $query = http_build_query([...$extra, 'filter' => [...$ledger, $filter => $theirs[$filter]]]);
            actingAs($owner)->getJson("{$path}?{$query}")->assertStatus(422)
                ->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors(["filter.{$filter}"]);
        }
    }
});

it('SB-02 a reader of entries alone sees the source invoice\'s number, as the description says it, and nothing more of the invoice', function () {
    Books::company();
    $invoice = Books::invoices()->approve(Books::invoice('sales', Partner::factory()->customer()->create(), [Books::item('4101', '100.00')]));
    $reader = holding('entries only', ['journal.view']);

    Auth::forgetGuards();
    actingAs($reader)->getJson("/api/v1/journal-entries/{$invoice->journal_entry_id}")->assertOk()
        ->assertJsonPath('data.source_number', 'SI-2026-00001')->assertJsonPath('data.description', 'فاتورة مبيعات SI-2026-00001');
    actingAs($reader)->getJson("/api/v1/invoices/{$invoice->id}")->assertForbidden();
});
