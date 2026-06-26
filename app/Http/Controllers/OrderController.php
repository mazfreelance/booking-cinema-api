<?php

namespace App\Http\Controllers;

use App\Enums\PaymentStatus;
use App\Exceptions\ValidationException;
use App\Http\Concerns\ResolvesCustomerContext;
use App\Http\Responses\ApiResponse;
use App\Services\OrderService;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @OA\Tag(
 *     name="Orders",
 *     description="Order assembly, pricing, payment, and confirmation"
 * )
 */
class OrderController extends Controller
{
    use ResolvesCustomerContext;

    public function __construct(
        private readonly OrderService $orderService,
        private readonly PaymentService $paymentService,
    ) {}

    /**
     * Assemble a priced order summary for a set of locked seats and FNB items.
     *
     *
     * - Ownership gate: every seat must be live-locked by the requester, else 409
     * listing the conflicting seats with no total.
     * - Non-empty seat gate: at least one ticket seat required, else 422.
     * - One TICKET line per seat + one FNB line per item (qty 1–99).
     * - Showtime details (screen format, cinema, location, date, seats, start/end).
     * - Validated promo code or 422.
     * - Total = tickets + fnb + service charge − clamped discount (≥ 0), computed
     * in integer minor units (kobo).
     *
     * @OA\Post(
     *     path="/orders",
     *     operationId="assembleOrder",
     *     summary="Assemble and price an order",
     *     description="Builds a priced order from locked seats and selected FNB items, applies the service charge and an optional validated promo code, and returns the order summary with the total payable.",
     *     tags={"Orders"},
     *     security={{"bearerAuth": {}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"showtime_id", "seat_ids"},
     *             @OA\Property(property="showtime_id", type="string", format="uuid"),
     *             @OA\Property(
     *                 property="seat_ids",
     *                 type="array",
     *                 @OA\Items(type="string", format="uuid")
     *             ),
     *             @OA\Property(
     *                 property="fnb",
     *                 type="array",
     *                 @OA\Items(
     *                     @OA\Property(property="fnb_item_id", type="string", format="uuid"),
     *                     @OA\Property(property="quantity", type="integer", minimum=1, maximum=99)
     *                 )
     *             ),
     *             @OA\Property(property="promo_code", type="string", nullable=true)
     *         )
     *     ),
     *     @OA\Response(
     *         response=201,
     *         description="Order assembled and priced successfully",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 type="object",
     *                 @OA\Property(property="order_id", type="string", format="uuid"),
     *                 @OA\Property(property="status", type="string", example="PENDING"),
     *                 @OA\Property(property="showtime", type="object"),
     *                 @OA\Property(property="line_items", type="array", @OA\Items(type="object")),
     *                 @OA\Property(property="pricing", type="object"),
     *                 @OA\Property(property="promo_code", type="string", nullable=true)
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=409,
     *         description="One or more seats are not locked by the requester",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="error",
     *                 type="object",
     *                 @OA\Property(property="code", type="string", example="CONFLICT"),
     *                 @OA\Property(property="category", type="string", example="conflict"),
     *                 @OA\Property(property="message", type="string"),
     *                 @OA\Property(property="details", type="object")
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=422,
     *         description="Empty seat set, malformed input, or invalid promo code",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="error",
     *                 type="object",
     *                 @OA\Property(property="code", type="string", example="VALIDATION_ERROR"),
     *                 @OA\Property(property="category", type="string", example="validation"),
     *                 @OA\Property(property="message", type="string"),
     *                 @OA\Property(property="details", type="object")
     *             )
     *         )
     *     )
     * )
     */
    public function store(Request $request): JsonResponse
    {
        $payload = $this->validatePayload($request);

        $summary = $this->orderService->assemble(
            $payload['showtime_id'],
            $payload['seat_ids'],
            $payload['fnb'],
            $payload['promo_code'],
            $this->resolveCustomerId($request),
        );

        return ApiResponse::success($summary, 201);
    }

    /**
     * Process a simulated payment for an assembled order.
     *
     *
     * - Method validation: method ∈ {debit_card, bank_transfer, crypto_wallet}, else 422
     * with no charge recorded.
     * - Lock validity: every ticket seat must still hold a live lock owned by the
     * customer, else 409 with no charge and the order unchanged.
     * - Idempotency: an order already CONFIRMED returns 409 "already paid" with no
     * additional charge.
     * - Simulated outcome (deterministic, configurable):
     *     - SUCCEEDED → 200 with the payment result; the payment is recorded and the
     * order is set to CONFIRMED.
     *     - FAILED → 200 with a payment_failed body carrying the failure reason; the
     * payment is recorded and the order is left unchanged.
     *
     * @OA\Post(
     *     path="/orders/{orderId}/payment",
     *     operationId="processPayment",
     *     summary="Process a simulated payment",
     *     description="Submits a simulated payment for an assembled order. Validates the payment method and that every seat lock is still valid, is idempotent against already-confirmed orders, and returns a SUCCEEDED or FAILED result.",
     *     tags={"Orders"},
     *     security={{"bearerAuth": {}}},
     *     @OA\Parameter(
     *         name="orderId",
     *         in="path",
     *         required=true,
     *         description="UUID of the order to pay for",
     *         @OA\Schema(type="string", format="uuid")
     *     ),
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"method"},
     *             @OA\Property(property="method", type="string", enum={"debit_card", "bank_transfer", "crypto_wallet"})
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Payment processed; SUCCEEDED confirms the order, FAILED leaves it unchanged",
     *         @OA\JsonContent(
     *             oneOf={
     *                 @OA\Schema(
     *                     @OA\Property(
     *                         property="data",
     *                         type="object",
     *                         @OA\Property(property="status", type="string", example="SUCCEEDED"),
     *                         @OA\Property(property="payment_id", type="string", format="uuid"),
     *                         @OA\Property(property="order_id", type="string", format="uuid"),
     *                         @OA\Property(property="order_status", type="string", example="CONFIRMED"),
     *                         @OA\Property(property="method", type="string", example="debit_card"),
     *                         @OA\Property(property="booking_reference", type="string", example="BK-AB12CD34EF")
     *                     )
     *                 ),
     *                 @OA\Schema(
     *                     @OA\Property(
     *                         property="error",
     *                         type="object",
     *                         @OA\Property(property="code", type="string", example="PAYMENT_FAILED"),
     *                         @OA\Property(property="category", type="string", example="payment_failed"),
     *                         @OA\Property(property="message", type="string"),
     *                         @OA\Property(property="details", type="object")
     *                     )
     *                 )
     *             }
     *         )
     *     ),
     *     @OA\Response(
     *         response=409,
     *         description="Order already confirmed, or a seat lock has expired",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="error",
     *                 type="object",
     *                 @OA\Property(property="code", type="string", example="CONFLICT"),
     *                 @OA\Property(property="category", type="string", example="conflict"),
     *                 @OA\Property(property="message", type="string"),
     *                 @OA\Property(property="details", type="object")
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=422,
     *         description="Unsupported payment method",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="error",
     *                 type="object",
     *                 @OA\Property(property="code", type="string", example="VALIDATION_ERROR"),
     *                 @OA\Property(property="category", type="string", example="validation"),
     *                 @OA\Property(property="message", type="string"),
     *                 @OA\Property(property="details", type="object")
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=404,
     *         description="Order not found",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="error",
     *                 type="object",
     *                 @OA\Property(property="code", type="string", example="NOT_FOUND"),
     *                 @OA\Property(property="category", type="string", example="not_found"),
     *                 @OA\Property(property="message", type="string"),
     *                 @OA\Property(property="details", type="object")
     *             )
     *         )
     *     )
     * )
     */
    public function payment(Request $request, string $orderId): JsonResponse
    {
        if (! $this->isValidUuid($orderId)) {
            throw new ValidationException(
                'The order identifier is invalid. A valid UUID is required.',
                ['order_id' => 'Must be a valid UUID.'],
            );
        }

        $result = $this->paymentService->process(
            $orderId,
            $request->input('method'),
            $this->resolveCustomerId($request),
        );

        // A FAILED simulated payment is surfaced as HTTP 200 with a payment_failed
        // body (not an HTTP error) so the client can distinguish a declined
        // transaction from a transport/server error.
        if ($result['status'] === PaymentStatus::Failed->value) {
            return ApiResponse::paymentFailed($result['failure_reason']);
        }

        return ApiResponse::success($result);
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Validate and normalise the request body.
     *
     * @return array{showtime_id: string, seat_ids: array<int, string>, fnb: array<int, array{fnb_item_id: string, quantity: int}>, promo_code: string|null}
     *
     * @throws ValidationException
     */
    private function validatePayload(Request $request): array
    {
        $showtimeId = $request->input('showtime_id');

        if (! $this->isValidUuid($showtimeId)) {
            throw new ValidationException(
                'The showtime identifier is invalid. A valid UUID is required.',
                ['showtime_id' => 'Must be a valid UUID.'],
            );
        }

        $seatIds = $request->input('seat_ids', []);

        if (! is_array($seatIds)) {
            throw new ValidationException(
                'The seat identifiers must be provided as a list.',
                ['seat_ids' => 'Must be an array of UUIDs.'],
            );
        }

        foreach ($seatIds as $seatId) {
            if (! $this->isValidUuid($seatId)) {
                throw new ValidationException(
                    'One or more seat identifiers are invalid. Each must be a valid UUID.',
                    ['seat_ids' => 'Each seat identifier must be a valid UUID.'],
                );
            }
        }

        $fnb = $this->normaliseFnb($request->input('fnb', []));

        $promoCode = $request->input('promo_code');

        if ($promoCode !== null && ! is_string($promoCode)) {
            throw new ValidationException(
                'The promo code must be a string.',
                ['promo_code' => 'Must be a string.'],
            );
        }

        return [
            'showtime_id' => $showtimeId,
            'seat_ids'    => array_values($seatIds),
            'fnb'         => $fnb,
            'promo_code'  => $promoCode,
        ];
    }

    /**
     * Validate the optional FNB selection structure.
     *
     * @return array<int, array{fnb_item_id: string, quantity: int}>
     *
     * @throws ValidationException
     */
    private function normaliseFnb(mixed $fnb): array
    {
        if ($fnb === null || $fnb === []) {
            return [];
        }

        if (! is_array($fnb)) {
            throw new ValidationException(
                'The FNB selection must be provided as a list.',
                ['fnb' => 'Must be an array of {fnb_item_id, quantity} objects.'],
            );
        }

        $normalised = [];

        foreach ($fnb as $row) {
            $itemId   = is_array($row) ? ($row['fnb_item_id'] ?? null) : null;
            $quantity = is_array($row) ? ($row['quantity'] ?? null) : null;

            if (! $this->isValidUuid($itemId)) {
                throw new ValidationException(
                    'Each FNB selection must include a valid fnb_item_id.',
                    ['fnb' => 'fnb_item_id must be a valid UUID.'],
                );
            }

            if (! is_numeric($quantity) || (int) $quantity != $quantity) {
                throw new ValidationException(
                    'Each FNB selection must include an integer quantity.',
                    ['fnb' => 'quantity must be an integer between 1 and 99.'],
                );
            }

            $normalised[] = [
                'fnb_item_id' => $itemId,
                'quantity'    => (int) $quantity,
            ];
        }

        return $normalised;
    }

    /**
     * Check whether the given value is a valid UUID (v1–v5, case-insensitive).
     */
    private function isValidUuid(mixed $value): bool
    {
        if (! is_string($value) || $value === '') {
            return false;
        }

        return (bool) preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $value,
        );
    }
}
