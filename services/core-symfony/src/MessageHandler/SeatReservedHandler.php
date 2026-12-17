<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Exception\UnprocessableMessageException;
use App\Message\SeatReserved;
use App\Service\SeatReservationRecorder;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

#[AsMessageHandler(fromTransport: 'seat_events')]
final class SeatReservedHandler
{
    public function __construct(
        private readonly SeatReservationRecorder $recorder,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(SeatReserved $message): void
    {
        $context = [
            'eventId' => $message->eventId,
            'concertId' => $message->concertId,
            'seatId' => $message->seatId,
            'userId' => $message->userId,
            'expiresAt' => $message->expiresAt->format(\DateTimeInterface::ATOM),
        ];

        try {
            if ($message->expiresAt <= $this->clock->now()) {
                // Consumer lag outlived the Redis lock: the seat may already be
                // locked by someone else, so recording it would be wrong.
                $this->logger->warning('SeatReserved skipped: lock already expired.', $context);

                return;
            }

            try {
                $outcome = $this->recorder->record($message);
            } catch (UnprocessableMessageException $e) {
                // Seat conflict between Redis and PostgreSQL, or a contract-valid
                // value this schema cannot hold; retrying cannot fix either.
                // Unrecoverable -> no retries, goes to the failure transport for review.
                $this->logger->error('SeatReserved rejected: '.$e->getMessage(), $context);

                throw new UnrecoverableMessageHandlingException($e->getMessage(), 0, $e);
            }

            $this->logger->info('SeatReserved processed.', $context + ['outcome' => $outcome->value]);
        } finally {
            // Long-lived worker: never keep identity-map state between messages.
            $this->entityManager->clear();
        }
    }
}
