<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\OrderStatus;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * A user's basket for one event. A partial unique index allows at most one
 * pending order per (user, event), so concurrent SeatReserved messages for the
 * same user add seats to one order (matching OrderPaid.seatIds[]).
 */
#[ORM\Entity]
#[ORM\Table(name: 'orders')]
#[ORM\UniqueConstraint(name: 'uniq_orders_awaiting_user_event', columns: ['user_id', 'event_id'], options: ['where' => "((status)::text = 'awaiting_payment'::text)"])]
#[ORM\UniqueConstraint(name: 'uniq_orders_payment_idempotency_key', columns: ['payment_idempotency_key'], options: ['where' => '(payment_idempotency_key IS NOT NULL)'])]
#[ORM\Index(name: 'idx_orders_event', columns: ['event_id'])]
#[ORM\Index(name: 'idx_orders_user_created', columns: ['user_id', 'created_at'])]
#[ORM\Index(name: 'idx_orders_awaiting_expires', columns: ['expires_at'], options: ['where' => "((status)::text = 'awaiting_payment'::text)"])]
class Order
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(name: 'event_id', nullable: false, onDelete: 'RESTRICT')]
    private Event $event;

    #[ORM\Column(length: 64)]
    private string $userId;

    #[ORM\Column(length: 16, enumType: OrderStatus::class)]
    private OrderStatus $status = OrderStatus::AwaitingPayment;

    /** Sum of reserved/issued ticket prices, minor units. */
    #[ORM\Column(type: Types::INTEGER)]
    private int $totalCents = 0;

    #[ORM\Column(length: 3, options: ['fixed' => true])]
    private string $currency;

    /** Earliest seat-lock expiry among the order's reserved tickets. */
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $paidAt = null;

    /** payments.id of the payment that paid this order (set by App\Payment\PaymentSettlement). */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $paymentIdempotencyKey = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /** @var Collection<int, Ticket> */
    #[ORM\OneToMany(targetEntity: Ticket::class, mappedBy: 'order')]
    private Collection $tickets;

    public function __construct(Event $event, string $userId, \DateTimeImmutable $expiresAt)
    {
        $this->id = Uuid::v7();
        $this->event = $event;
        $this->userId = $userId;
        $this->currency = $event->getCurrency();
        $this->expiresAt = $expiresAt;
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
        $this->tickets = new ArrayCollection();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getUserId(): string
    {
        return $this->userId;
    }

    public function getStatus(): OrderStatus
    {
        return $this->status;
    }

    public function getTotalCents(): int
    {
        return $this->totalCents;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getPaidAt(): ?\DateTimeImmutable
    {
        return $this->paidAt;
    }

    public function getPaymentIdempotencyKey(): ?string
    {
        return $this->paymentIdempotencyKey;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /** @return Collection<int, Ticket> */
    public function getTickets(): Collection
    {
        return $this->tickets;
    }

    public function isPayableAt(\DateTimeImmutable $now): bool
    {
        return OrderStatus::AwaitingPayment === $this->status && $this->expiresAt > $now && $this->totalCents > 0;
    }
}
