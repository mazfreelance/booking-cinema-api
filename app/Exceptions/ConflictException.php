<?php

namespace App\Exceptions;

/**
 * Thrown when a request conflicts with the current state of a resource
 * (e.g. seat already locked, order already confirmed).
 * Maps to HTTP 409 Conflict.
 */
final class ConflictException extends ApiException
{
    public function getCategory(): string
    {
        return 'conflict';
    }

    public function getErrorCode(): string
    {
        return 'CONFLICT';
    }
}
