<?php

namespace App\Exceptions;

/**
 * Thrown when a seat-lock request conflicts with the current seat state.
 *
 * Unlike the generic ConflictException, this carries a specific error code
 * describing exactly why the lock was rejected:
 * SEAT_ALREADY_LOCKED — another customer holds a live lock
 * SEAT_ALREADY_BOOKED — the seat has been permanently booked
 * SEAT_UNAVAILABLE — the seat cannot be locked
 *
 * Maps to HTTP 409 Conflict.
 */
final class SeatConflictException extends ApiException
{
    /**
     * @param  string               $errorCode  One of SEAT_ALREADY_LOCKED | SEAT_ALREADY_BOOKED | SEAT_UNAVAILABLE
     * @param  string               $message    Human-readable description
     * @param  array<string, mixed> $details    Optional structured details
     */
    public function __construct(
        private readonly string $errorCode,
        string $message,
        array $details = [],
    ) {
        parent::__construct($message, $details);
    }

    public function getCategory(): string
    {
        return 'conflict';
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }
}
