<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Inbox table for idempotent RabbitMQ consumers: a row keyed by the message's
 * eventId is inserted in the same transaction as the handler's side effects.
 * Rows older than the maximum redelivery window can be purged by processed_at.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'processed_messages')]
#[ORM\Index(name: 'idx_processed_messages_processed_at', columns: ['processed_at'])]
class ProcessedMessage
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: UuidType::NAME)]
        private Uuid $messageId,
        #[ORM\Column(length: 64)]
        private string $messageType,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $processedAt,
    ) {
    }

    public function getMessageId(): Uuid
    {
        return $this->messageId;
    }

    public function getMessageType(): string
    {
        return $this->messageType;
    }

    public function getProcessedAt(): \DateTimeImmutable
    {
        return $this->processedAt;
    }
}
