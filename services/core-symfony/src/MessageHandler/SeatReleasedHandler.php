<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\SeatReleased;
use App\Service\SeatReleaseRecorder;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(fromTransport: 'seat_events')]
final class SeatReleasedHandler
{
    public function __construct(
        private readonly SeatReleaseRecorder $recorder,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(SeatReleased $message): void
    {
        try {
            // Transient DB errors propagate and are retried by Messenger.
            $outcome = $this->recorder->record($message);

            $this->logger->info('SeatReleased processed.', [
                'eventId' => $message->eventId,
                'concertId' => $message->concertId,
                'seatId' => $message->seatId,
                'userId' => $message->userId,
                'reason' => $message->reason->value,
                'releasedAt' => $message->releasedAt->format(\DateTimeInterface::ATOM),
                'outcome' => $outcome->value,
            ]);
        } finally {
            // Long-lived worker: never keep identity-map state between messages.
            $this->entityManager->clear();
        }
    }
}
