<?php

namespace Tests\Rules\R08;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\User;
use App\Modules\Core\Notifications\VerifyEmail;
use App\Support\PublicRoutes;
use App\Support\Rules\TenantRules;
use App\Support\TenantContext;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\Support\IsolationMap;
use Tests\Support\TwoCompanies;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\json;
use function Pest\Laravel\withoutMiddleware;

/*
| R-08: companies are isolated (docs/rules.md; docs/tests.md section 3). Company B's owner calls
| every route of route:list under /api/v1, but the public list of SB-01 and /api/v1/platform, with
| company A's ids from tests/Support/IsolationMap.php, and gets 404, an empty list, a refusal on the
| field, or, on a route that takes no id, only its own data. After each call A's rows are unchanged,
| the answer holds no email of A and no user of A was mailed. A route missing from the map
| fails, so every later package adds its routes. The export, report and queued-job parts of R-08
| are PK-09's and PK-11's.
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

/**
 * Walks every route of the isolation test as company B with the lines of $map, and lists what went
 * wrong: a route with no line, a line with no route, and each route that answered A's data.
 *
 * @param  array<string, Closure(TwoCompanies): array<string, mixed>>  $map
 * @return list<string>
 */
function isolationFailures(TwoCompanies $companies, array $map): array
{
    // One user calls every route: the api limiter (120 a minute per user) would answer 429 after 120 routes.
    withoutMiddleware(ThrottleRequests::class);
    // Every address a call mails, through a notification, on demand or directly (the array mailer, sync queue).
    $mailed = [];
    Event::listen(MessageSending::class, function (MessageSending $sending) use (&$mailed) {
        foreach ([...$sending->message->getTo(), ...$sending->message->getCc(), ...$sending->message->getBcc()] as $address) {
            $mailed[] = $address->getAddress();
        }
    });
    $failures = $walked = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/') || preg_match('#^api/v1/platform(/|$)#', $route->uri())) {
            continue;
        }
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $name = "{$method} /{$route->uri()}";
            if (in_array($name, PublicRoutes::LIST, true)) {
                continue;
            }
            $walked[] = $name;
            $failure = isset($map[$name]) ? callAsB($companies, $method, $route, $map[$name]($companies), $mailed) : 'is missing from tests/Support/IsolationMap.php';
            if ($failure !== null) {
                $failures[] = "{$name} {$failure}";
            }
        }
    }
    foreach (array_diff(array_keys($map), $walked) as $line) {
        $failures[] = "{$line} is in tests/Support/IsolationMap.php but is no route of the test";
    }

    return $failures;
}

/**
 * Calls $route as B's owner as $case says, and answers what went wrong, or null. $mailed collects
 * the addresses mailed during the call.
 *
 * @param  array<string, mixed>  $case
 * @param  list<string>  $mailed
 */
function callAsB(TwoCompanies $companies, string $method, RouteDefinition $route, array $case, array &$mailed): ?string
{
    // An id of A in the path must not be found (docs/tests.md section 3); a list or a write takes A's ids in its query or body.
    if ($route->parameterNames() !== [] && $case['expect'] !== 'not_found') {
        return 'has an id in its path, so it must answer 404 not_found';
    }
    if ($missing = array_diff($route->parameterNames(), array_keys($case['path']))) {
        return 'has no id of A for {'.implode('}, {', $missing).'}';
    }
    $uri = '/'.preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => (string) $case['path'][$m[1]], $route->uri());
    $uri .= $case['query'] === [] ? '' : '?'.http_build_query($case['query']);

    $before = $companies->rowsOfA();
    $mailed = [];
    Auth::forgetGuards();
    actingAs($companies->b, 'web');
    $response = json($method, $uri, $case['body']);
    $status = $response->status();

    $answered = match ($case['expect']) {
        'not_found' => $status === 404 && $response->json('code') === 'not_found' ?: "answered {$status}, not 404 not_found",
        'empty' => $status === 200 && $response->json('data') === [] ?: "answered {$status} with data, not an empty list",
        'refused' => $status === 422 && $response->json('code') === 'validation_failed' && array_key_exists($case['field'], (array) $response->json('errors')) ?: "answered {$status}, not 422 validation_failed on {$case['field']}",
        'own' => $response->isSuccessful() && $case['sees']($response) ?: "answered {$status}, not B's own data",
        default => throw new LogicException("Unknown expectation {$case['expect']} in tests/Support/IsolationMap.php."),
    };
    $leaked = array_filter($companies->emailsOfA(), fn (string $email) => str_contains((string) $response->getContent(), $email));
    $sent = array_values(array_intersect($companies->emailsOfA(), $mailed));

    $problems = array_filter([
        $answered === true ? null : $answered,
        $leaked === [] ? null : 'answered with an email of A ('.implode(', ', $leaked).')',
        $companies->rowsOfA() === $before ? null : 'changed a row of A',
        $sent === [] ? null : 'mailed a user of A ('.implode(', ', $sent).')',
    ]);

    return $problems === [] ? null : implode('; ', $problems);
}

/** Routes in the /api/v1 group that live only for this test, built by $routes. */
function testRoutes(Closure $routes): void
{
    Route::middleware('api')->prefix('api/v1')->group(fn () => Route::middleware(PublicRoutes::GROUP)->group($routes));
}

it('R-08 every route answers 404 or empty to another company', function () {
    expect(isolationFailures(TwoCompanies::make(), IsolationMap::routes()))->toBe([]);
});

it('R-08 a route missing from the map fails', function () {
    testRoutes(fn () => Route::get('test/r08/branches/{branch}', fn (Branch $branch) => new JsonResource(['id' => $branch->id])));

    expect(isolationFailures(TwoCompanies::make(), IsolationMap::routes()))
        ->toBe(['GET /api/v1/test/r08/branches/{branch} is missing from tests/Support/IsolationMap.php']);
});

it('R-08 a map line with no route fails', function () {
    $map = IsolationMap::routes() + ['GET /api/v1/test/r08/gone' => fn () => IsolationMap::own(fn () => true)];

    expect(isolationFailures(TwoCompanies::make(), $map))
        ->toBe(['GET /api/v1/test/r08/gone is in tests/Support/IsolationMap.php but is no route of the test']);
});

it('R-08 checks each kind of answer and finds the routes that answer with company A', function () {
    testRoutes(function () {
        // Isolated: bound inside the company, filtered inside it, validated inside it.
        Route::get('test/r08/branches/{branch}', fn (Branch $branch) => new JsonResource(['id' => $branch->id]));
        Route::get('test/r08/branches', fn () => JsonResource::collection(Branch::query()->whereKey(request()->query('filter')['id'] ?? null)->get()));
        Route::post('test/r08/picks', fn () => new JsonResource(request()->validate(['branch_id' => ['required', TenantRules::exists('branches')]])));
        // Not isolated: each reads or writes past the company scope.
        Route::get('test/r08/leaks/{id}', fn (string $id) => new JsonResource(['id' => Branch::query()->withoutGlobalScope('tenant')->findOrFail($id)->id]));
        Route::post('test/r08/renames/{id}', function (string $id) {
            Branch::query()->withoutGlobalScope('tenant')->whereKey($id)->update(['name' => 'renamed']);

            return new JsonResource([]);
        });
        Route::get('test/r08/lists', fn () => JsonResource::collection(Branch::query()->withoutGlobalScope('tenant')->get(['id'])));
        Route::get('test/r08/peeks', fn () => new JsonResource(['email' => User::forSignIn()->orderBy('id')->value('email')]));
        Route::post('test/r08/mails', function () {
            User::forSignIn()->orderBy('id')->firstOrFail()->notify(new VerifyEmail);

            return new JsonResource([]);
        });
    });
    $companies = TwoCompanies::make();
    $branchOfA = $companies->inA(fn () => Branch::query()->value('id'));
    $branchOfB = Branch::query()->withoutGlobalScope('tenant')->where('tenant_id', $companies->b->tenant_id)->value('id');
    $map = IsolationMap::routes() + [
        'GET /api/v1/test/r08/branches/{branch}' => fn () => IsolationMap::notFound(['branch' => $branchOfA]),
        'GET /api/v1/test/r08/branches' => fn () => IsolationMap::emptyList(['filter' => ['id' => $branchOfA]]),
        'POST /api/v1/test/r08/picks' => fn () => IsolationMap::refused('branch_id', ['branch_id' => $branchOfA]),
        'GET /api/v1/test/r08/leaks/{id}' => fn () => IsolationMap::notFound(['id' => $branchOfA]),
        'POST /api/v1/test/r08/renames/{id}' => fn () => IsolationMap::notFound(['id' => $branchOfA]),
        'GET /api/v1/test/r08/lists' => fn () => IsolationMap::own(fn (TestResponse $r) => $r->json('data.*.id') === [$branchOfB]),
        'GET /api/v1/test/r08/peeks' => fn () => IsolationMap::own(fn () => true),
        'POST /api/v1/test/r08/mails' => fn () => IsolationMap::own(fn () => true),
    ];

    expect(isolationFailures($companies, $map))->toBe([
        'GET /api/v1/test/r08/leaks/{id} answered 200, not 404 not_found',
        'POST /api/v1/test/r08/renames/{id} answered 200, not 404 not_found; changed a row of A',
        "GET /api/v1/test/r08/lists answered 200, not B's own data",
        'GET /api/v1/test/r08/peeks answered with an email of A (owner@a.test)',
        'POST /api/v1/test/r08/mails mailed a user of A (owner@a.test)',
    ]);
});
