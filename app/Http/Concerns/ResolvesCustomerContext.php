<?php

namespace App\Http\Concerns;

use App\Exceptions\AuthorizationException;
use Illuminate\Http\Request;

/**
 * Single source of truth for resolving the customer identity of a request.
 *
 * The API is stateless: customer identity is carried exclusively
 * by the `Authorization` bearer token and never read from server-side session
 * memory. No login/registration flow is in scope — the opaque token value
 * itself is the `customer_id`, assumed issued by an auth layer outside this API.
 *
 * A request that reaches an identity-bearing endpoint without a usable token has
 * a missing/malformed customer context and is rejected with an authorization
 * error. Because resolution happens before any controller side effects,
 * an invalid context never mutates persisted data.
 *
 * Used by the {@see \App\Http\Middleware\ResolveCustomerContext} middleware to
 * resolve identity once per request, and by controllers to read the resolved id.
 */
trait ResolvesCustomerContext
{
    /**
     * Request attribute key under which the resolved customer id is cached by
     * the ResolveCustomerContext middleware.
     */
    private const CUSTOMER_CONTEXT_ATTRIBUTE = 'customer_id';

    /**
     * Resolve the customer identity for the current request.
     *
     * Prefers the value resolved once by the middleware (avoiding a re-parse);
     * falls back to validating the bearer token directly when the resolver is
     * used outside the middleware pipeline.
     *
     * @throws AuthorizationException when the bearer context is missing or malformed.
     */
    protected function resolveCustomerId(Request $request): string
    {
        $cached = $request->attributes->get(self::CUSTOMER_CONTEXT_ATTRIBUTE);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        return $this->requireCustomerContext($request);
    }

    /**
     * Validate and extract the opaque customer id from the bearer token.
     *
     * @throws AuthorizationException when no usable bearer token is present.
     */
    protected function requireCustomerContext(Request $request): string
    {
        $token = $request->bearerToken();
        $token = is_string($token) ? trim($token) : null;

        if ($token === null || $token === '') {
            throw new AuthorizationException(
                'A valid customer context is required. Supply a bearer token in the Authorization header.',
                ['context' => 'missing_or_malformed_bearer_token'],
            );
        }

        return $token;
    }
}
