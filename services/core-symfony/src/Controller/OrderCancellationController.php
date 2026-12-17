<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\OrderCancellation;
use Doctrine\DBAL\Exception\RetryableException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The buyer gives held seats back (Authorization: Bearer).
 *
 * POST   /api/orders/{orderId}/cancel             all held seats of the order
 * DELETE /api/orders/{orderId}/seats/{seatId}     one seat
 *
 * 200 {orderId, orderStatus, releasedSeatIds}  | 404 no such order | 409 nothing to cancel
 * Seats are announced as SeatReleased "cancelled"; booking-node frees the Redis locks.
 * Idempotent in effect: a repeated call finds nothing held and answers 409.
 */
#[AsController]
final class OrderCancellationController
{
    public function __construct(private readonly OrderCancellation $cancellation)
    {
    }

    #[Route('/orders/{orderId}/cancel', name: 'order_cancel', methods: ['POST'])]
    public function cancelOrder(string $orderId, #[CurrentUser] UserInterface $user): JsonResponse
    {
        return $this->respond($orderId, fn (): array => $this->cancellation->cancelOrder($orderId, $user->getUserIdentifier()));
    }

    #[Route('/orders/{orderId}/seats/{seatId}', name: 'order_cancel_seat', methods: ['DELETE'])]
    public function cancelSeat(string $orderId, string $seatId, #[CurrentUser] UserInterface $user): JsonResponse
    {
        return $this->respond($orderId, fn (): array => $this->cancellation->cancelSeat($orderId, $seatId, $user->getUserIdentifier()));
    }

    /** @param \Closure(): array{outcome: string, releasedSeatIds: list<string>, orderStatus: ?string} $cancel */
    private function respond(string $orderId, \Closure $cancel): JsonResponse
    {
        try {
            $result = $cancel();
        } catch (RetryableException) {
            return new JsonResponse(['error' => 'Temporary conflict, retry.'], Response::HTTP_SERVICE_UNAVAILABLE, ['Retry-After' => '1']);
        }

        return match ($result['outcome']) {
            OrderCancellation::CANCELLED => new JsonResponse([
                'orderId' => $orderId,
                'orderStatus' => $result['orderStatus'],
                'releasedSeatIds' => $result['releasedSeatIds'],
            ]),
            OrderCancellation::NOT_FOUND => new JsonResponse(['error' => 'Order not found.'], Response::HTTP_NOT_FOUND),
            default => new JsonResponse(['error' => 'Nothing to cancel: the order is not awaiting payment or the seat is not held in it.'], Response::HTTP_CONFLICT),
        };
    }
}
