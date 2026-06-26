<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Base class for all domain exceptions in the Cinema Booking API.
 *
 * Concrete subclasses set a fixed $category and default HTTP status.
 * The exception handler renders these using ApiResponse::error() so
 * the error envelope is always consistent.
 *
 * Important: the exception handler is read-only — throwing any of these
 * exceptions must never trigger a DB write, cache write, or application
 * log write beyond what Laravel does natively (i.e. no side effects on
 * error paths).
 */
abstract class ApiException extends RuntimeException
{
    /**
     * One of: validation, not_found, conflict, authorization,
     *         unavailable, payment_failed.
     */
    abstract public function getCategory(): string;

    /**
     * Machine-readable error code, e.g. "MOVIE_NOT_FOUND".
     */
    abstract public function getErrorCode(): string;

    /**
     * Structured details payload (field errors, conflicting ids, …).
     *
     * @return array<string, mixed>
     */
    public function getDetails(): array
    {
        return [];
    }

    // ----------------------------------------------------------------
    // Constructor helpers
    // ----------------------------------------------------------------

    /**
     * @param  string               $message  Human-readable description.
     * @param  array<string, mixed> $details  Optional structured details.
     */
    public function __construct(
        string $message = '',
        private readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    /** @return array<string, mixed> */
    final public function getApiDetails(): array
    {
        return array_merge($this->getDetails(), $this->details);
    }
}
