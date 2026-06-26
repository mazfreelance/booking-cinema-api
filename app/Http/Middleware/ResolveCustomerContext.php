<?php

namespace App\Http\Middleware;

use App\Http\Concerns\ResolvesCustomerContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the customer identity from the bearer token for endpoints that act
 * on behalf of a customer (seat locking, orders, payment, confirmation).
 *
 * Running before the controller, this middleware enforces the statelessness
 * guarantee: identity comes only from the request's own Authorization token,
 * never from server-side session. A missing or malformed context
 * is rejected here, so no persisted booking data is mutated on an invalid
 * context. The resolved id is cached on the request for the controller.
 */
final class ResolveCustomerContext
{
    use ResolvesCustomerContext;

    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set(
            self::CUSTOMER_CONTEXT_ATTRIBUTE,
            $this->requireCustomerContext($request),
        );

        return $next($request);
    }
}
