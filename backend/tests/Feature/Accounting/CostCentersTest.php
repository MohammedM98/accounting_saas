<?php

namespace Tests\Feature\Accounting\CostCenters;

use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\User;
use App\Modules\Core\Queries\AuditLogQuery;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Books;

use function Pest\Laravel\actingAs;

/*
| The cost centers of S2-08 (docs/packages/PK-05.md section 1, PK-05-P3-08): the list one level per
| call (search hits with their path, filter[postable] for the pickers), one center by id, POST, PUT,
| deactivate, activate and DELETE, through CostCenterService. The list and one center answer
| cost-centers.manage and the pickers' abilities (screens S2, point 1); the writes need
| cost-centers.manage. A parent is a group of the company, never the center or one of its children;
| is_group is fixed once a line names the center; the codes of screens S2, point 4 are
| validation_failed. The company of section 2 (Books): centers 10 "الإدارة" (group) and 11 "فرع رام الله".
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());
afterEach(fn () => app(TenantContext::class)->clear());

function center(string $code): CostCenter
{
    return CostCenter::query()->where('code', $code)->sole();
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function call(User $user, string $method, string $uri, array $body = []): TestResponse
{
    Auth::forgetGuards(); // Sanctum's guard keeps the last user between calls of one test

    return actingAs($user, 'web')->json($method, $uri, $body);
}

/**
 * The body of the dialog of S2-08.
 *
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function centerForm(array $with = []): array
{
    return $with + ['parent_id' => null, 'code' => '20', 'name' => 'المشاريع', 'is_group' => false];
}

/**
 * @param  TestResponse<Response>  $response
 * @param  list<string>  $fields
 */
function refusedOnFields(TestResponse $response, string $code, array $fields): void
{
    $response->assertStatus(422)->assertJsonPath('code', $code);
    expect(array_keys((array) $response->json('errors')))->toBe($fields);
}

/** Posts an entry of 100.00 with its debit line on $center. */
function postOn(CostCenter $center): void
{
    Books::posting()->post(Books::draft([Books::line('1101', '100.00', '0', ['cost_center_id' => $center->id]), Books::line('3101', '0', '100.00')]));
}

// The acceptance examples of S2-08 part 8 by name.

it('Given a center named on a posted line, when it is deleted, then it is refused with has_history', function () {
    $owner = Books::company();
    postOn(center('11'));

    call($owner, 'DELETE', '/api/v1/cost-centers/'.center('11')->id)->assertStatus(409)->assertJsonPath('code', 'has_history');
    expect(CostCenter::query()->where('code', '11')->exists())->toBeTrue();
});

it('Given a final center chosen as parent, when a new center is saved, then it is refused with validation_failed beside the parent', function () {
    $owner = Books::company();

    refusedOnFields(call($owner, 'POST', '/api/v1/cost-centers', centerForm(['parent_id' => center('11')->id])), 'validation_failed', ['parent_id']);
    expect(CostCenter::count())->toBe(2);
});

it('Given a center switched off, when S2-06 opens its cost-center picker, then the center is not offered, and a draft sent with its id is refused with cost_center_not_postable', function () {
    $owner = Books::company();
    $id = center('11')->id;
    call($owner, 'POST', "/api/v1/cost-centers/{$id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);

    $picker = call($owner, 'GET', '/api/v1/cost-centers', ['filter' => ['postable' => '1']])->assertOk();
    expect($picker->json('data'))->toBe([]);

    $draft = call($owner, 'POST', '/api/v1/journal-entries', [...Books::head(), 'lines' => [
        Books::line('1101', '100.00', '0', ['cost_center_id' => $id]), Books::line('3101', '0', '100.00')]]);
    $draft->assertStatus(422)->assertJsonPath('code', 'cost_center_not_postable');
    expect($draft->json('errors'))->toHaveKey('lines.0.cost_center_id');
});

it('Given a data-entry user, when they open /cost-centers, then the 403 page shows (refused)', function () {
    $owner = Books::company();
    $id = center('11')->id;

    foreach (['data_entry', 'viewer'] as $role) {
        $user = User::factory()->role($role)->create();
        call($user, 'POST', '/api/v1/cost-centers', centerForm())->assertForbidden()->assertJsonPath('code', 'forbidden');
        call($user, 'PUT', "/api/v1/cost-centers/{$id}", centerForm(['code' => '11']))->assertForbidden();
        call($user, 'POST', "/api/v1/cost-centers/{$id}/deactivate")->assertForbidden();
        call($user, 'POST', "/api/v1/cost-centers/{$id}/activate")->assertForbidden();
        call($user, 'DELETE', "/api/v1/cost-centers/{$id}")->assertForbidden();
    }
    expect(CostCenter::count())->toBe(2)->and(center('11')->is_active)->toBeTrue();

    // The accountant holds cost-centers.manage too.
    call(User::factory()->role('accountant')->create(), 'POST', '/api/v1/cost-centers', centerForm())->assertCreated();
    expect($owner->tenant_id)->toBe(center('20')->tenant_id);
});

// The cases this step adds.

it('refuses its own child as parent', function () {
    $owner = Books::company();
    $child = CostCenter::create(['parent_id' => center('10')->id, 'code' => '12', 'name' => 'المشاريع', 'is_group' => true]);
    $grandchild = CostCenter::create(['parent_id' => $child->id, 'code' => '121', 'name' => 'مشروع الطريق', 'is_group' => true]);
    $id = center('10')->id;

    // A child, a grandchild and the center itself.
    foreach ([$child->id, $grandchild->id, $id] as $parent) {
        refusedOnFields(call($owner, 'PUT', "/api/v1/cost-centers/{$id}", centerForm(['parent_id' => $parent, 'code' => '10', 'name' => 'الإدارة', 'is_group' => true])),
            'validation_failed', ['parent_id']);
    }
    expect(center('10')->parent_id)->toBeNull();

    // Another company's group is no row here.
    $mine = Books::company('owner@other.test');
    $foreign = center('10')->id;
    refusedOnFields(call($mine, 'POST', '/api/v1/cost-centers', centerForm(['parent_id' => $id])), 'validation_failed', ['parent_id']);
    call($mine, 'POST', '/api/v1/cost-centers', centerForm(['parent_id' => $foreign]))->assertCreated()->assertJsonPath('data.parent_id', $foreign);
});

it('refuses is_group once a line names the center', function () {
    $owner = Books::company();
    $id = center('11')->id;
    // A draft line names it: that line already holds a final center.
    Books::draft([Books::line('1101', '100.00', '0', ['cost_center_id' => $id])]);

    refusedOnFields(call($owner, 'PUT', "/api/v1/cost-centers/{$id}", centerForm(['parent_id' => center('10')->id, 'code' => '11', 'name' => 'فرع رام الله', 'is_group' => true])),
        'validation_failed', ['is_group']);
    expect(center('11')->is_group)->toBeFalse();

    // Its name still changes.
    call($owner, 'PUT', "/api/v1/cost-centers/{$id}", centerForm(['parent_id' => center('10')->id, 'code' => '11', 'name' => 'فرع رام الله الجديد']))
        ->assertOk()->assertJsonPath('data.name', 'فرع رام الله الجديد');

    // A group with children stays a group: its children would sit under a final center.
    refusedOnFields(call($owner, 'PUT', '/api/v1/cost-centers/'.center('10')->id, centerForm(['code' => '10', 'name' => 'الإدارة', 'is_group' => false])),
        'validation_failed', ['is_group']);
    expect(center('10')->is_group)->toBeTrue();
});

it('the picker gives final active centers to data entry', function () {
    Books::company();
    $off = CostCenter::create(['parent_id' => center('10')->id, 'code' => '12', 'name' => 'فرع نابلس']);
    $off->is_active = false;
    $off->save();
    CostCenter::create(['code' => '13', 'name' => 'المستودع']);
    $dataEntry = User::factory()->role('data_entry')->create();

    $picker = call($dataEntry, 'GET', '/api/v1/cost-centers', ['filter' => ['postable' => '1']])->assertOk();
    expect(array_column((array) $picker->json('data'), 'code'))->toBe(['11', '13'])
        ->and($picker->json('data.0'))->toBe(['id' => center('11')->id, 'parent_id' => center('10')->id, 'code' => '11', 'name' => 'فرع رام الله',
            'is_group' => false, 'is_active' => true, 'children_count' => 0, 'path' => null])
        ->and($picker->json('meta'))->toBe(['page' => 1, 'per_page' => 100, 'total' => 2]);

    // The top level, one group's children, and a search with its path.
    expect(array_column((array) call($dataEntry, 'GET', '/api/v1/cost-centers', ['filter' => ['parent_id' => 'null']])->json('data'), 'code'))->toBe(['10', '13'])
        ->and(call($dataEntry, 'GET', '/api/v1/cost-centers', ['filter' => ['parent_id' => 'null']])->json('data.0.children_count'))->toBe(2)
        ->and(array_column((array) call($dataEntry, 'GET', '/api/v1/cost-centers', ['filter' => ['parent_id' => (string) center('10')->id]])->json('data'), 'code'))->toBe(['11', '12'])
        ->and(call($dataEntry, 'GET', '/api/v1/cost-centers', ['search' => 'نابلس'])->json('data.0.path'))->toBe('الإدارة')
        ->and(array_column((array) call($dataEntry, 'GET', '/api/v1/cost-centers', ['filter' => ['is_active' => '0']])->json('data'), 'code'))->toBe(['12'])
        ->and(array_column((array) call($dataEntry, 'GET', '/api/v1/cost-centers', ['sort' => 'name', 'filter' => ['is_group' => '0']])->json('data'), 'code'))->toBe(['13', '11', '12']);

    call($dataEntry, 'GET', '/api/v1/cost-centers', ['filter' => ['postable' => '0']])->assertStatus(422)->assertJsonPath('code', 'validation_failed');
});

it('reads one center by id for the pickers', function () {
    $owner = Books::company();
    $id = center('11')->id;

    foreach (['data_entry', 'viewer'] as $role) {
        call(User::factory()->role($role)->create(), 'GET', "/api/v1/cost-centers/{$id}")->assertOk()
            ->assertJsonPath('data.code', '11')
            ->assertJsonPath('data.parent', ['id' => center('10')->id, 'code' => '10', 'name' => 'الإدارة']);
    }
    call($owner, 'GET', '/api/v1/cost-centers/'.center('10')->id)->assertOk()->assertJsonPath('data.parent', null)->assertJsonPath('data.children_count', 1);

    // Another company's center is not found.
    $other = Books::company('owner@other.test');
    call($other, 'GET', "/api/v1/cost-centers/{$id}")->assertNotFound()->assertJsonPath('code', 'not_found');
});

it('a switch off is audited as updated with is_active', function () {
    $owner = Books::company();
    $id = center('11')->id;
    $rows = fn () => AuditLog::query()->where('auditable_type', 'cost_centers')->where('auditable_id', $id)->orderBy('id')->get();
    $before = $rows()->count();

    call($owner, 'POST', "/api/v1/cost-centers/{$id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
    call($owner, 'POST', "/api/v1/cost-centers/{$id}/deactivate")->assertOk(); // already off: nothing written
    call($owner, 'POST', "/api/v1/cost-centers/{$id}/activate")->assertOk()->assertJsonPath('data.is_active', true);

    $written = $rows()->slice($before)->values();
    expect($written->map(fn (AuditLog $row) => [$row->event, $row->old_values, $row->new_values])->all())->toBe([
        ['updated', ['is_active' => true], ['is_active' => false]],
        ['updated', ['is_active' => false], ['is_active' => true]],
    ]);

    // S1-13 labels a center's rows by its code and name (decision 73).
    expect(AuditLogQuery::LABELS['cost_centers'])->toBe([CostCenter::class, ['code', 'name']]);
    $logged = call($owner, 'GET', '/api/v1/audit-logs', ['filter' => ['date_from' => now()->subDay()->toDateString(), 'date_to' => now()->addDay()->toDateString(),
        'auditable_type' => 'cost_centers', 'auditable_id' => $id]])->assertOk();
    expect(array_unique(array_column((array) $logged->json('data'), 'label')))->toBe(['11-فرع رام الله']);
});

it('creates, edits and deletes a center, its code once in the company and audited', function () {
    $owner = Books::company();
    $group = center('10')->id;

    // parent_id sent as digits answers as the number GET gives.
    $created = call($owner, 'POST', '/api/v1/cost-centers', centerForm(['parent_id' => (string) $group, 'is_active' => false, 'tenant_id' => 999]))->assertCreated();
    expect($created->json('data'))->toBe(['id' => center('20')->id, 'parent_id' => $group, 'code' => '20', 'name' => 'المشاريع', 'is_group' => false,
        'is_active' => true, 'children_count' => 0, 'path' => null, 'parent' => ['id' => $group, 'code' => '10', 'name' => 'الإدارة']]);

    // A code once in the company (screens S2, point 4: validation_failed); another company's code does not matter.
    refusedOnFields(call($owner, 'POST', '/api/v1/cost-centers', centerForm(['code' => '11'])), 'validation_failed', ['code']);
    refusedOnFields(call($owner, 'POST', '/api/v1/cost-centers', centerForm(['code' => '', 'name' => ''])), 'validation_failed', ['code', 'name']);
    $id = center('20')->id;
    call($owner, 'PUT', "/api/v1/cost-centers/{$id}", centerForm(['code' => '20', 'name' => 'المشاريع الكبرى']))->assertOk()
        ->assertJsonPath('data.parent_id', null)->assertJsonPath('data.name', 'المشاريع الكبرى');
    refusedOnFields(call($owner, 'PUT', "/api/v1/cost-centers/{$id}", centerForm(['code' => '11'])), 'validation_failed', ['code']);

    // A group with a child is history (R-12); a center nothing points at is deleted.
    call($owner, 'DELETE', "/api/v1/cost-centers/{$group}")->assertStatus(409)->assertJsonPath('code', 'has_history');
    call($owner, 'DELETE', "/api/v1/cost-centers/{$id}")->assertOk()->assertExactJson(['data' => ['deleted' => true]]);

    $events = AuditLog::query()->where('auditable_type', 'cost_centers')->where('auditable_id', $id)->orderBy('id')->pluck('event')->all();
    expect(CostCenter::query()->whereKey($id)->exists())->toBeFalse()
        ->and($events)->toBe(['created', 'updated', 'deleted']);
});
