<?php

namespace App\Exceptions;

/**
 * Thrown when a downstream service or resource is temporarily unavailable
 * (e.g. FNB catalog retrieval failure).
 * Maps to HTTP 503 Service Unavailable.
 */
final class ServiceUnavailableException extends ApiException
{
    public function getCategory(): string
    {
        return 'unavailable';
    }

    public function getErrorCode(): string
    {
        return 'SERVICE_UNAVAILABLE';
    }
}
