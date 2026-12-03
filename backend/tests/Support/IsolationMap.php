<?php

namespace Tests\Support;

use App\Modules\Core\Models\Role;
use App\Support\TenantContext;
use Closure;
use Illuminate\Testing\TestResponse;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * R-08 (docs/tests.md section 3): for every route of route:list under /api/v1, but the public list
 * of SB-01 and /api/v1/platform, how company B's owner calls it with company A's ids and what it
 * must answer. R08Test fails on a route with no line here, so a package cannot add a route without
 * its isolation case: each package's P6 step adds its routes.
 *
 * Whatever the line, R08Test also checks that A's rows are unchanged after the call, that the answer
 * holds no email of A and that no user of A was mailed. A route with an id in its path answers 404.
 *
 * @phpstan-type IsolationCase array{expect: 'not_found'|'empty'|'refused'|'own', path: array<string, int|string>, query: array<string, mixed>, body: array<string, mixed>, field?: string, sees?: Closure(TestResponse<Response>): bool}
 */
final class IsolationMap
{
    /**
     * Keyed "METHOD /uri" as route:list prints the route.
     *
     * @return array<string, Closure(TwoCompanies): IsolationCase>
     */
    public static function routes(): array
    {
        return [
            // PK-01: no route takes an id, so each answers B's own data only.
            'POST /api/v1/logout' => fn () => self::own(fn (TestResponse $r) => $r->json() === ['data' => ['signed_out' => true]]),
            'GET /api/v1/me' => fn (TwoCompanies $c) => self::own(fn (TestResponse $r) => $r->json('data.user.id') === $c->b->id
                && $r->json('data.company.id') === $c->b->tenant_id),
            'POST /api/v1/email/verification-notification' => fn () => self::own(fn (TestResponse $r) => $r->json() === ['data' => ['sent' => true]]),
            // PK-02: the four roles are B's own, and their counts count B's users only.
            'GET /api/v1/roles' => fn (TwoCompanies $c) => self::own(fn (TestResponse $r) => array_column((array) $r->json('data'), 'id')
                === app(TenantContext::class)->run((int) $c->b->tenant_id, fn () => Role::query()->orderBy('id')->pluck('id')->all())
                && array_column((array) $r->json('data'), 'users_count') === [1, 0, 0, 0]),
            // PK-02: the users list holds B's owner alone; a user of A is not found, and A's role is no role of B.
            'GET /api/v1/users' => fn (TwoCompanies $c) => self::own(fn (TestResponse $r) => array_column((array) $r->json('data'), 'id') === [$c->b->id]),
            'POST /api/v1/users' => fn (TwoCompanies $c) => self::refused('role_id', ['name' => 'ليلى حداد', 'email' => 'layla@b.test',
                'role_id' => $c->inA(fn () => (int) Role::query()->where('key', 'viewer')->value('id')),
                'password' => 'Layla-Pass-2026', 'password_confirmation' => 'Layla-Pass-2026']),
            'GET /api/v1/users/{user}' => fn (TwoCompanies $c) => self::notFound(['user' => $c->a->id]),
            'PUT /api/v1/users/{user}' => fn (TwoCompanies $c) => self::notFound(['user' => $c->a->id], ['name' => 'B', 'email' => 'owner@a.test']),
            'POST /api/v1/users/{user}/deactivate' => fn (TwoCompanies $c) => self::notFound(['user' => $c->a->id]),
            'POST /api/v1/users/{user}/activate' => fn (TwoCompanies $c) => self::notFound(['user' => $c->a->id]),
            'DELETE /api/v1/users/{user}/two-factor' => fn (TwoCompanies $c) => self::notFound(['user' => $c->a->id]),
        ];
    }

    /**
     * A route with A's ids in its path (and body): 404 not_found.
     *
     * @param  array<string, int|string>  $path
     * @param  array<string, mixed>  $body
     * @return IsolationCase
     */
    public static function notFound(array $path, array $body = []): array
    {
        return ['expect' => 'not_found', 'path' => $path, 'query' => [], 'body' => $body];
    }

    /**
     * A list filtered by A's ids: 200 with an empty data.
     *
     * @param  array<string, mixed>  $query
     * @return IsolationCase
     */
    public static function emptyList(array $query): array
    {
        return ['expect' => 'empty', 'path' => [], 'query' => $query, 'body' => []];
    }

    /**
     * A write or a filter naming A's id in $field: 422 validation_failed on that field (the scoped exists rule).
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $query
     * @return IsolationCase
     */
    public static function refused(string $field, array $body, array $query = []): array
    {
        if (data_get($body + $query, $field) === null) {
            throw new LogicException("A refused line sends A's id in {$field}, which its body and query do not hold.");
        }

        return ['expect' => 'refused', 'path' => [], 'query' => $query, 'body' => $body, 'field' => $field];
    }

    /**
     * A route that takes no id: it answers with success, about B only. The two companies hold the
     * same data, so only ids tell them apart: $sees checks the answer is exactly B's (its ids, or
     * its whole body).
     *
     * @param  Closure(TestResponse<Response>): bool  $sees
     * @return IsolationCase
     */
    public static function own(Closure $sees): array
    {
        return ['expect' => 'own', 'path' => [], 'query' => [], 'body' => [], 'sees' => $sees];
    }
}
