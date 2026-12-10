<?php

use App\Modules\Core\Http\Middleware\EnsureCompanyActive;
use App\Modules\Core\Http\Middleware\EnsureTwoFactor;
use App\Modules\Core\Http\Middleware\SetTenantContext;
use App\Modules\Platform\Http\Middleware\EnsureCompanyWritable;
use App\Modules\Platform\Http\Middleware\EnsurePlatformOwner;
use App\Support\Exceptions\ApiException;
use App\Support\Http\Middleware\SecurityHeaders;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // SB-10. First, so it also wraps the errors the other global middleware raise (413, 503).
        $middleware->prepend(SecurityHeaders::class);

        // The /api/v1 group of routes/api.php (docs/packages/PK-01.md section 1): Sanctum's cookie
        // session and CSRF for the frontend's origin; the company and its status right after
        // sign-in, so route model binding runs inside the company (another company's id is a 404,
        // not the 500 of MissingTenant), then the company's two-factor requirement (SB-07), then the
        // read-only company (V-33), before any ability check.
        $middleware->statefulApi();
        $middleware->appendToPriorityList(AuthenticatesRequests::class, SetTenantContext::class);
        $middleware->appendToPriorityList(SetTenantContext::class, EnsureCompanyActive::class);
        $middleware->appendToPriorityList(EnsureCompanyActive::class, EnsureTwoFactor::class);
        $middleware->appendToPriorityList(EnsureTwoFactor::class, EnsureCompanyWritable::class);
        // A company user on a platform route gets 403 forbidden before any company check answers (SB-01).
        $middleware->prependToPriorityList(EnsureCompanyActive::class, EnsurePlatformOwner::class);
        // A guest gets 401 unauthenticated whatever it asks for: the API has no login page to send it to.
        $middleware->redirectGuestsTo(null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport(ApiException::class);

        // Every API error in the shapes of conventions C4 (SB-08). Laravel has already turned a
        // missing model into a 404, a denied policy into a 403 and a CSRF mismatch into a 419. Any
        // other error is a 500 with the generic Arabic message only, debug or not (owner's decision 8).
        $exceptions->render(function (Throwable $e, Request $request): ?JsonResponse {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }
            if ($e instanceof HttpResponseException) {
                return null; // a response built on purpose, rendered as it is
            }
            if ($e instanceof ValidationException) {
                return ApiException::fromValidation($e)->render();
            }
            $status = match (true) {
                $e instanceof AuthenticationException => 401,
                $e instanceof HttpExceptionInterface => $e->getStatusCode(),
                default => 500,
            };
            // A wrong method answers as a missing route; a body past the size limit as a refused
            // file on the field file (SB-09); a bare 422 as validation_failed; a 409 or 423 raised
            // without a code as state_conflict or company_read_only, since C4 gives both a code
            // (SB-08). Any other status has no code of its own.
            [$answer, $code] = match ($status) {
                401 => [401, 'unauthenticated'],
                403 => [403, 'forbidden'],
                404, 405 => [404, 'not_found'],
                409 => [409, 'state_conflict'],
                413 => [422, 'file_invalid'],
                419 => [419, 'csrf_mismatch'],
                422 => [422, 'validation_failed'],
                423 => [423, 'company_read_only'],
                429 => [429, 'too_many_attempts'],
                default => [$status, null],
            };
            $errors = $status === 413 ? ['file' => [__('errors.file_invalid', [], 'ar')]] : [];
            $response = $code !== null
                ? (new ApiException($code, $answer, $errors))->render()
                : new JsonResponse(['message' => __('errors.unexpected', [], 'ar')], $answer);
            if ($answer === $status && $e instanceof HttpExceptionInterface) {
                $response->headers->add($e->getHeaders()); // Retry-After of a 429; not the Allow of a 405
            }

            return $response;
        });
    })->create();
