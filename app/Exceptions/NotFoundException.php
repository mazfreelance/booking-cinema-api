<?php

namespace App\Exceptions;

/**
 * Thrown when a well-formed identifier refers to a resource that does not exist.
 * Maps to HTTP 404 Not Found.
 */
final class NotFoundException extends ApiException
{
    public function getCategory(): string
    {
        return 'not_found';
    }

    public function getErrorCode(): string
    {
        return 'NOT_FOUND';
    }
}
