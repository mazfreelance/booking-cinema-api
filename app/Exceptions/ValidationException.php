<?php

namespace App\Exceptions;

/**
 * Thrown when a request contains invalid or malformed input.
 * Maps to HTTP 422 Unprocessable Entity.
 */
final class ValidationException extends ApiException
{
    public function getCategory(): string
    {
        return 'validation';
    }

    public function getErrorCode(): string
    {
        return 'VALIDATION_ERROR';
    }
}
