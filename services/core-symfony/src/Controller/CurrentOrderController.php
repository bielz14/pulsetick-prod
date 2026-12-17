<?php

declare(strict_types=1);

namespace App\Controller;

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
 * GET /api/orders/current?concertId=<uuid>   (Authorization: Bearer)
 *
 * The buyer's open basket for a concert — the order core builds asynchronously
 * from SeatReserved events. The client needs its orderId to pay
 * (POST /api/orders/{id}/payments) or cancel. Poll it shortly after /reserve:
 * 404 until core has recorded the first seat.
 *
 * 200 {orderId, concertId, status, totalCents, currency, expiresAt, seats: [{seatId, priceCents}]}
 * 400 missing / invalid concertId | 404 no open order
 * Primary-key / partial-index lookups only (uniq_orders_awaiting_user_event, idx_tickets_order).
 */
#[AsController]
final class CurrentOrderController
{
    public function __construct(private readonly Connection $db)
    {
    }

    #[Route('/orders/current', name: 'order_current', methods: ['GET'], priority: 10)]
    public function __invoke(Request $request, #[CurrentUser] UserInterface $user): JsonResponse
    {
        $concertId = (string) $request->query->get('concertId', '');
        if (!Uuid::isValid($concertId)) {
            return new JsonResponse(['error' => 'Query parameter concertId must be a UUID.'], Response::HTTP_BAD_REQUEST);
        }

        $order = $this->db->fetchAssociative(
            "SELECT id, event_id, status, total_cents, currency, expires_at
               FROM orders
              WHERE user_id = :user AND event_id = :event AND status = 'awaiting_payment'",
            ['user' => $user->getUserIdentifier(), 'event' => Uuid::fromString($concertId)->toRfc4122()],
        );
        if (false === $order) {
            return new JsonResponse(['error' => 'No open order for this concert.'], Response::HTTP_NOT_FOUND, ['Cache-Control' => 'no-store']);
        }

        $seats = $this->db->fetchAllAssociative(
            "SELECT seat_id, price_cents FROM tickets WHERE order_id = :order AND status = 'reserved' ORDER BY seat_id",
            ['order' => $order['id']],
        );

        return new JsonResponse([
            'orderId' => (string) $order['id'],
            'concertId' => (string) $order['event_id'],
            'status' => (string) $order['status'],
            'totalCents' => (int) $order['total_cents'],
            'currency' => (string) $order['currency'],
            'expiresAt' => (new \DateTimeImmutable((string) $order['expires_at']))->format(\DateTimeInterface::RFC3339),
            'seats' => array_map(static fn (array $s): array => ['seatId' => (string) $s['seat_id'], 'priceCents' => (int) $s['price_cents']], $seats),
        ], Response::HTTP_OK, ['Cache-Control' => 'no-store']);
    }
}
