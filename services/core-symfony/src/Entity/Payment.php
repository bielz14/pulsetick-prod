<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\PaymentStatus;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * One payment attempt for an order (provider-neutral). Mapped for the schema
 * only: every status change goes through atomic SQL in App\Payment\*, so the
 * entity has no mutators.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'payments')]
#[ORM\UniqueConstraint(name: 'uniq_payments_user_key', columns: ['user_id', 'idempotency_key'])]
#[ORM\UniqueConstraint(name: 'uniq_payments_provider_id', columns: ['provider', 'provider_payment_id'], options: ['where' => '(provider_payment_id IS NOT NULL)'])]
#[ORM\UniqueConstraint(name: 'uniq_payments_order_pending', columns: ['order_id'], options: ['where' => "(status = 'pending')"])]
#[ORM\Index(name: 'idx_payments_order', columns: ['order_id'])]
#[ORM\Index(name: 'idx_payments_refund_pending', columns: ['updated_at'], options: ['where' => "(status = 'refund_pending')"])]
class Payment
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Order::class)]
    #[ORM\JoinColumn(name: 'order_id', nullable: false, onDelete: 'RESTRICT')]
    private Order $order;

    #[ORM\Column(length: 64)]
    private string $userId;

    #[ORM\Column(length: 64)]
    private string $idempotencyKey;

    #[ORM\Column(length: 32)]
    private string $provider;

    #[ORM\Column(length: 128, nullable: true)]
    private ?string $providerPaymentId = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $confirmationUrl = null;

    #[ORM\Column(type: Types::INTEGER)]
    private int $amountCents;

    #[ORM\Column(length: 3, options: ['fixed' => true])]
    private string $currency;

    #[ORM\Column(length: 16, enumType: PaymentStatus::class)]
    private PaymentStatus $status = PaymentStatus::Pending;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $failureReason = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    private function __construct()
    {
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getOrder(): Order
    {
        return $this->order;
    }

    public function getUserId(): string
    {
        return $this->userId;
    }

    public function getIdempotencyKey(): string
    {
        return $this->idempotencyKey;
    }

    public function getProvider(): string
    {
        return $this->provider;
    }

    public function getProviderPaymentId(): ?string
    {
        return $this->providerPaymentId;
    }

    public function getConfirmationUrl(): ?string
    {
        return $this->confirmationUrl;
    }

    public function getAmountCents(): int
    {
        return $this->amountCents;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getStatus(): PaymentStatus
    {
        return $this->status;
    }

    public function getFailureReason(): ?string
    {
        return $this->failureReason;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
