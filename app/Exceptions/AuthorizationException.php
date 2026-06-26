<?php

namespace App\Exceptions;

/**
 * Thrown when the authenticated customer is not permitted to perform
 * the requested operation (e.g. releasing another customer's lock).
 * Maps to HTTP 403 Forbidden.
 */
final class AuthorizationException extends ApiException
{
    public function getCategory(): string
    {
        return 'authorization';
    }

    public function getErrorCode(): string
    {
        return 'AUTHORIZATION_ERROR';
    }
}
