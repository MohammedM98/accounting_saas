<?php

namespace Tests\Support;

use Closure;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * R-08 (docs/tests.md section 3): for every route of route:list under /api/v1, but the public list
 * of SB-01 and /api/v1/platform, how company B's owner calls it with company A's ids and what it
 * must answer. R08Test fails on a route with no line here, so a package cannot add a route without
 * its isolation case: each package's P6 step adds its routes.
 *
 * Whatever the line, R08Test also checks that A's rows are unchanged after the call, that the answer
 * holds no email of A and that nothing was sent to a user of A.
 *
 * @phpstan-type IsolationCase array{expect: 'not_found'|'empty'|'refused'|'own', path: array<string, int|string>, query: array<string, mixed>, body: array<string, mixed>, field?: string, sees?: Closure(TestResponse<\Symfony\Component\HttpFoundation\Response>): bool}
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
            'POST /api/v1/logout' => fn () => self::own(),
            'GET /api/v1/me' => fn (TwoCompanies $c) => self::own(fn (TestResponse $r) => $r->json('data.user.id') === $c->b->id
                && $r->json('data.company.id') === $c->b->tenant_id),
            'POST /api/v1/email/verification-notification' => fn () => self::own(),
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
     * @param  array<string, int|string>  $path
     * @return IsolationCase
     */
    public static function emptyList(array $query, array $path = []): array
    {
        return ['expect' => 'empty', 'path' => $path, 'query' => $query, 'body' => []];
    }

    /**
     * A write or a filter naming A's id in $field: 422 on that field (the scoped exists rule).
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $query
     * @param  array<string, int|string>  $path
     * @return IsolationCase
     */
    public static function refused(string $field, array $body, array $query = [], array $path = []): array
    {
        return ['expect' => 'refused', 'path' => $path, 'query' => $query, 'body' => $body, 'field' => $field];
    }

    /**
     * A route that takes no id: it answers with success, about B only. $sees checks the answer is B's.
     *
     * @param  (Closure(TestResponse<Response>): bool)|null  $sees
     * @return IsolationCase
     */
    public static function own(?Closure $sees = null): array
    {
        return ['expect' => 'own', 'path' => [], 'query' => [], 'body' => [], ...($sees === null ? [] : ['sees' => $sees])];
    }
}
