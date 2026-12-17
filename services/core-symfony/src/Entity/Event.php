<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\EventStatus;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * A concert / show. In RabbitMQ contracts its id travels as `concertId`
 * (`eventId` there is the message id used for deduplication).
 *
 * Intentionally no OneToMany to seats: a hall has thousands of seats and the
 * collection must never be lazy-loaded by accident. Query seats explicitly.
 */
#[ORM\Entity]
#[ORM\Table(name: 'events')]
#[ORM\Index(name: 'idx_events_status_starts_at', columns: ['status', 'starts_at'])]
class Event
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(length: 255)]
    private string $title;

    #[ORM\Column(length: 255)]
    private string $venue;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $startsAt;

    /** ISO 4217; all seat prices of the event are in this currency. */
    #[ORM\Column(length: 3, options: ['fixed' => true])]
    private string $currency;

    #[ORM\Column(length: 16, enumType: EventStatus::class)]
    private EventStatus $status = EventStatus::Draft;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /** When SalesClosed was queued (App\Service\HoldExpirer::closeSales); set by SQL only. */
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $salesClosedAt = null;

    public function __construct(string $title, string $venue, \DateTimeImmutable $startsAt, string $currency)
    {
        $this->id = Uuid::v7();
        $this->title = $title;
        $this->venue = $venue;
        $this->startsAt = $startsAt;
        $this->currency = strtoupper($currency);
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getVenue(): string
    {
        return $this->venue;
    }

    public function getStartsAt(): \DateTimeImmutable
    {
        return $this->startsAt;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getStatus(): EventStatus
    {
        return $this->status;
    }

    public function openSales(): void
    {
        $this->status = EventStatus::OnSale;
    }

    public function closeSales(): void
    {
        $this->status = EventStatus::Closed;
    }

    public function cancel(): void
    {
        $this->status = EventStatus::Cancelled;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getSalesClosedAt(): ?\DateTimeImmutable
    {
        return $this->salesClosedAt;
    }
}
