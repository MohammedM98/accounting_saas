<?php

use App\Support\Exceptions\ApiException;
use Illuminate\Auth\AuthenticationException;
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
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport(ApiException::class);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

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
            $code = [401 => 'unauthenticated', 403 => 'forbidden', 404 => 'not_found', 419 => 'csrf_mismatch',
                429 => 'too_many_attempts'][$status] ?? null;
            $response = $code !== null
                ? (new ApiException($code, $status))->render()
                : new JsonResponse(['message' => __('errors.unexpected')], $status);
            $response->headers->add($e instanceof HttpExceptionInterface ? $e->getHeaders() : []);

            return $response;
        });
    })->create();
