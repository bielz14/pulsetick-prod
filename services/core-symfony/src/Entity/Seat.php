<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\SeatStatus;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Persistent seat state. The live lock is in Redis (booking-node); this row is
 * the source of truth for sold / reserved status. Status changes go through
 * atomic SQL (see SeatReservationRecorder), never ORM read-modify-write.
 */
#[ORM\Entity]
#[ORM\Table(name: 'seats')]
#[ORM\UniqueConstraint(name: 'uniq_seats_event_position', columns: ['event_id', 'section', 'row_label', 'number'])]
#[ORM\Index(name: 'idx_seats_event_status', columns: ['event_id', 'status'])]
#[ORM\Index(name: 'idx_seats_reserved_until', columns: ['reserved_until'], options: ['where' => "((status)::text = 'reserved'::text)"])]
class Seat
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(name: 'event_id', nullable: false, onDelete: 'RESTRICT')]
    private Event $event;

    #[ORM\Column(length: 32)]
    private string $section;

    #[ORM\Column(name: 'row_label', length: 8)]
    private string $row;

    #[ORM\Column(type: Types::INTEGER)]
    private int $number;

    /** Minor units (cents) in the event currency. */
    #[ORM\Column(type: Types::INTEGER)]
    private int $priceCents;

    #[ORM\Column(length: 16, enumType: SeatStatus::class)]
    private SeatStatus $status = SeatStatus::Available;

    /** userId from the booking service while status = reserved. */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $reservedBy = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $reservedUntil = null;

    /**
     * Seat centre on the hall plan, in viewBox units (the frontend draws
     * <circle cx=x cy=y>). DB default 0 only keeps the column NOT NULL for rows
     * created before coordinates existed; new seats always get real ones.
     */
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    private int $x;

    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    private int $y;

    public function __construct(Event $event, string $section, string $row, int $number, int $priceCents, int $x, int $y)
    {
        if ($priceCents < 0) {
            throw new \InvalidArgumentException('Seat price cannot be negative.');
        }
        if ($x < 0 || $y < 0) {
            throw new \InvalidArgumentException('Seat coordinates must be non-negative viewBox units.');
        }

        $this->id = Uuid::v7();
        $this->event = $event;
        $this->section = $section;
        $this->row = $row;
        $this->number = $number;
        $this->priceCents = $priceCents;
        $this->x = $x;
        $this->y = $y;
    }

    public function getX(): int
    {
        return $this->x;
    }

    public function getY(): int
    {
        return $this->y;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getSection(): string
    {
        return $this->section;
    }

    public function getRow(): string
    {
        return $this->row;
    }

    public function getNumber(): int
    {
        return $this->number;
    }

    public function getPriceCents(): int
    {
        return $this->priceCents;
    }

    public function getStatus(): SeatStatus
    {
        return $this->status;
    }

    public function getReservedBy(): ?string
    {
        return $this->reservedBy;
    }

    public function getReservedUntil(): ?\DateTimeImmutable
    {
        return $this->reservedUntil;
    }

    public function isAvailableAt(\DateTimeImmutable $now): bool
    {
        return SeatStatus::Available === $this->status
            || (SeatStatus::Reserved === $this->status && null !== $this->reservedUntil && $this->reservedUntil <= $now);
    }
}
