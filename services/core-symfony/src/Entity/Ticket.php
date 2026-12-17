<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\TicketStatus;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * One seat in an order. Starts as `reserved`, becomes `issued` (with a code)
 * after payment. The partial unique index on seat_id is the last line of
 * defence against selling the same seat twice.
 */
#[ORM\Entity]
#[ORM\Table(name: 'tickets')]
#[ORM\UniqueConstraint(name: 'uniq_tickets_active_seat', columns: ['seat_id'], options: ['where' => "((status)::text <> 'cancelled'::text)"])]
#[ORM\UniqueConstraint(name: 'uniq_tickets_code', columns: ['code'])]
#[ORM\Index(name: 'idx_tickets_order', columns: ['order_id'])]
#[ORM\Index(name: 'idx_tickets_seat', columns: ['seat_id'])]
class Ticket
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Order::class, inversedBy: 'tickets')]
    #[ORM\JoinColumn(name: 'order_id', nullable: false, onDelete: 'RESTRICT')]
    private Order $order;

    #[ORM\ManyToOne(targetEntity: Seat::class)]
    #[ORM\JoinColumn(name: 'seat_id', nullable: false, onDelete: 'RESTRICT')]
    private Seat $seat;

    /** Price snapshot at reservation time, minor units. */
    #[ORM\Column(type: Types::INTEGER)]
    private int $priceCents;

    #[ORM\Column(length: 16, enumType: TicketStatus::class)]
    private TicketStatus $status = TicketStatus::Reserved;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $code = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $issuedAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(Order $order, Seat $seat)
    {
        $this->id = Uuid::v7();
        $this->order = $order;
        $this->seat = $seat;
        $this->priceCents = $seat->getPriceCents();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getOrder(): Order
    {
        return $this->order;
    }

    public function getSeat(): Seat
    {
        return $this->seat;
    }

    public function getPriceCents(): int
    {
        return $this->priceCents;
    }

    public function getStatus(): TicketStatus
    {
        return $this->status;
    }

    public function getCode(): ?string
    {
        return $this->code;
    }

    public function getIssuedAt(): ?\DateTimeImmutable
    {
        return $this->issuedAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function issue(string $code, \DateTimeImmutable $now): void
    {
        if (TicketStatus::Reserved !== $this->status) {
            throw new \LogicException(sprintf('Ticket %s cannot be issued from status "%s".', $this->id, $this->status->value));
        }

        $this->status = TicketStatus::Issued;
        $this->code = $code;
        $this->issuedAt = $now;
    }
}
