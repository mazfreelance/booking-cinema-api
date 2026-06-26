<?php

use App\Exceptions\ApiException;
use App\Http\Middleware\ResolveCustomerContext;
use App\Http\Responses\ApiResponse;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        apiPrefix: 'api',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // The API plane is stateless: no session/cookie middleware is applied to
        // API routes (Laravel 11 ships the API group without it), so requests
        // carry no server-side affinity (R14.1, R14.4). Identity is resolved per
        // request from the bearer token by the `customer.context` middleware,
        // applied to the endpoints that act on behalf of a customer (R14.2).
        $middleware->alias([
            'customer.context' => ResolveCustomerContext::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        /**
         * Render all ApiException subclasses as the standard error envelope.
         *
         * This handler is purely read-only: it performs no DB writes, no cache
         * writes, and no application log writes — satisfying the requirement that
         * error paths produce no state changes of any kind.
         */
        $exceptions->render(function (ApiException $e) {
            return ApiResponse::error(
                code: $e->getErrorCode(),
                category: $e->getCategory(),
                message: $e->getMessage(),
                details: $e->getApiDetails(),
            );
        });
    })->create();
