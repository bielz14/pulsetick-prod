<?php

declare(strict_types=1);

namespace App\Controller;

use App\Payment\Model\PaymentView;
use App\Payment\Model\StartPaymentResult;
use App\Payment\PaymentStarter;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

/**
 * Buyer-facing payment API (Authorization: Bearer, docs/api-contracts/auth.md).
 *
 * POST /api/orders/{orderId}/payments   Header Idempotency-Key (1-64 printable ASCII)
 *   201 new attempt | 200 existing attempt (same key, or one already open for the order)
 *   body {paymentId, orderId, status, amountCents, currency, confirmationUrl, failureReason, tickets}
 *   -> send the buyer to confirmationUrl (PSP page); the order is paid when the
 *      PSP's webhook arrives (POST /api/payments/webhook/{provider}).
 *   400 bad Idempotency-Key | 404 no such order | 409 not payable
 *   422 key used for another order | 502 PSP error (seats stay held; retry with a NEW key)
 *
 * GET /api/payments/{paymentId}   status polling; tickets listed once succeeded.
 */
#[AsController]
final class PaymentController
{
    private const IDEMPOTENCY_KEY_PATTERN = '/^[\x21-\x7E]{1,64}$/';

    public function __construct(
        private readonly PaymentStarter $starter,
        private readonly Connection $db,
    ) {
    }

    #[Route('/orders/{orderId}/payments', name: 'order_payment_start', methods: ['POST'])]
    public function start(string $orderId, Request $request, #[CurrentUser] UserInterface $user): JsonResponse
    {
        $key = (string) $request->headers->get('Idempotency-Key', '');
        if (1 !== preg_match(self::IDEMPOTENCY_KEY_PATTERN, $key)) {
            return new JsonResponse(['error' => 'Header Idempotency-Key is required: 1-64 printable ASCII characters.'], Response::HTTP_BAD_REQUEST);
        }

        $result = $this->starter->start($orderId, $user->getUserIdentifier(), $key);

        return match ($result->outcome) {
            StartPaymentResult::CREATED => new JsonResponse($result->payment?->toArray(), Response::HTTP_CREATED),
            StartPaymentResult::EXISTING => new JsonResponse($result->payment?->toArray(), Response::HTTP_OK),
            StartPaymentResult::NOT_FOUND => new JsonResponse(['error' => 'Order not found.'], Response::HTTP_NOT_FOUND),
            StartPaymentResult::NOT_PAYABLE => new JsonResponse(['error' => 'Order cannot be paid: it is not awaiting payment, empty, or its seat holds have ended.'], Response::HTTP_CONFLICT),
            StartPaymentResult::KEY_REUSED => new JsonResponse(['error' => 'Idempotency-Key was already used for a different order.'], Response::HTTP_UNPROCESSABLE_ENTITY),
            default => new JsonResponse(['error' => 'Payment provider unavailable, try again with a new Idempotency-Key.'], Response::HTTP_BAD_GATEWAY),
        };
    }

    #[Route('/payments/{paymentId}', name: 'payment_show', methods: ['GET'])]
    public function show(string $paymentId, #[CurrentUser] UserInterface $user): JsonResponse
    {
        if (!Uuid::isValid($paymentId)) {
            return new JsonResponse(['error' => 'Payment not found.'], Response::HTTP_NOT_FOUND);
        }

        $row = $this->db->fetchAssociative(
            'SELECT * FROM payments WHERE id = :id AND user_id = :user',
            ['id' => Uuid::fromString($paymentId)->toRfc4122(), 'user' => $user->getUserIdentifier()],
        );
        if (false === $row) {
            return new JsonResponse(['error' => 'Payment not found.'], Response::HTTP_NOT_FOUND);
        }

        $tickets = 'succeeded' !== $row['status'] ? [] : array_map(
            static fn (array $t): array => ['ticketId' => (string) $t['id'], 'seatId' => (string) $t['seat_id'], 'code' => (string) $t['code']],
            $this->db->fetchAllAssociative(
                "SELECT id, seat_id, code FROM tickets WHERE order_id = :order AND status = 'issued' ORDER BY id",
                ['order' => $row['order_id']],
            ),
        );

        $response = new JsonResponse(PaymentView::fromRow($row, $tickets)->toArray());
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
