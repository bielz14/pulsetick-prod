<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controller\PaymentWebhookController;
use App\Enum\SeatReleaseReason;
use App\Message\OrderPaid;
use App\Message\SeatReleased;
use App\Messenger\ContractEventJsonSerializer;
use App\Payment\Model\StartPaymentResult;
use App\Payment\PaymentStarter;
use App\Payment\SandboxPaymentProvider;
use App\Service\HoldExpirer;
use App\Service\SeatReservationRecorder;
use App\Tests\Contract\EventContract;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Whole payment path against PostgreSQL with the sandbox PSP: start a payment,
 * then deliver a signed webhook through the real controller.
 */
final class PaymentFlowTest extends DatabaseTestCase
{
    private InMemoryTransport $outbox;
    private string $seatA;
    private string $seatB;
    private string $orderId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->outbox = static::getContainer()->get('messenger.transport.outbox');

        $recorder = static::getContainer()->get(SeatReservationRecorder::class);
        [$this->seatA, $this->seatB] = [$this->seat(3000), $this->seat(1500)];
        $recorder->record($this->reserved($this->seatA, 'alice'));
        $recorder->record($this->reserved($this->seatB, 'alice'));
        $this->orderId = (string) $this->db->fetchOne('SELECT id FROM orders WHERE user_id = ? AND event_id = ?', ['alice', $this->concertId]);
    }

    public function testStartCreatesOnePendingAttemptIdempotently(): void
    {
        $first = $this->starter()->start($this->orderId, 'alice', 'key-1');
        self::assertSame(StartPaymentResult::CREATED, $first->outcome);
        self::assertSame(4500, $first->payment->amountCents);
        self::assertSame('pending', $first->payment->status);
        self::assertNotNull($first->payment->confirmationUrl);

        $replay = $this->starter()->start($this->orderId, 'alice', 'key-1');
        self::assertSame(StartPaymentResult::EXISTING, $replay->outcome);
        self::assertSame($first->payment->paymentId, $replay->payment->paymentId);

        // Another key while an attempt is open: the open attempt, not a second charge.
        $other = $this->starter()->start($this->orderId, 'alice', 'key-2');
        self::assertSame($first->payment->paymentId, $other->payment?->paymentId);

        self::assertSame(StartPaymentResult::NOT_FOUND, $this->starter()->start($this->orderId, 'mallory', 'key-3')->outcome);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM payments WHERE order_id = ?', [$this->orderId]));
    }

    public function testSucceededWebhookPaysOrderAndQueuesContractValidOrderPaid(): void
    {
        $payment = $this->starter()->start($this->orderId, 'alice', 'key-1')->payment;

        $response = $this->webhook($payment->paymentId, true, 4500);

        self::assertSame(200, $response['status']);
        self::assertSame('paid', $response['body']['outcome']);
        self::assertSame('paid', $this->db->fetchOne('SELECT status FROM orders WHERE id = ?', [$this->orderId]));
        self::assertSame('succeeded', $this->paymentStatus($payment->paymentId));
        self::assertSame(['sold', 'sold'], $this->db->fetchFirstColumn('SELECT status FROM seats WHERE id IN (?, ?)', [$this->seatA, $this->seatB]));

        $sent = $this->outbox->getSent();
        self::assertCount(1, $sent);
        $event = $sent[0]->getMessage();
        self::assertInstanceOf(OrderPaid::class, $event);
        self::assertEqualsCanonicalizing([$this->seatA, $this->seatB], $event->seatIds);

        $contract = EventContract::load();
        if (null !== $contract) {
            $body = json_decode((new ContractEventJsonSerializer())->encode(new Envelope($event))['body'], true);
            self::assertSame([], $contract->errors(OrderPaid::TYPE, $body));
        }

        // PSP retries the same webhook: nothing changes, no second event.
        self::assertSame('already_settled', $this->webhook($payment->paymentId, true, 4500)['body']['outcome']);
        self::assertCount(1, $this->outbox->getSent());
    }

    public function testFailedWebhookReleasesSeatsAsPaymentFailed(): void
    {
        $payment = $this->starter()->start($this->orderId, 'alice', 'key-1')->payment;

        self::assertSame('failed', $this->webhook($payment->paymentId, false, 4500, 'card declined')['body']['outcome']);

        self::assertSame('failed', $this->paymentStatus($payment->paymentId));
        self::assertSame('cancelled', $this->db->fetchOne('SELECT status FROM orders WHERE id = ?', [$this->orderId]));
        self::assertSame(['available', 'available'], $this->db->fetchFirstColumn('SELECT status FROM seats WHERE id IN (?, ?)', [$this->seatA, $this->seatB]));
        $events = array_map(static fn ($e) => $e->getMessage(), $this->outbox->getSent());
        self::assertCount(2, $events);
        foreach ($events as $event) {
            self::assertInstanceOf(SeatReleased::class, $event);
            self::assertSame(SeatReleaseReason::PaymentFailed, $event->reason);
        }
    }

    /** "Paid" vs "expired": the expirer won, so the late money is refunded — no margin, no double state. */
    public function testMoneyArrivingAfterExpiryIsRefunded(): void
    {
        $payment = $this->starter()->start($this->orderId, 'alice', 'key-1')->payment;
        $this->db->executeStatement("UPDATE seats SET reserved_until = now() - interval '1 second' WHERE id IN (?, ?)", [$this->seatA, $this->seatB]);
        static::getContainer()->get(HoldExpirer::class)->expireBatch($this->db);
        $this->outbox->reset();

        self::assertSame('refund_required', $this->webhook($payment->paymentId, true, 4500)['body']['outcome']);

        self::assertSame('refunded', $this->paymentStatus($payment->paymentId));
        self::assertSame('expired', $this->db->fetchOne('SELECT status FROM orders WHERE id = ?', [$this->orderId]));
        self::assertCount(0, $this->outbox->getSent());
    }

    public function testWrongCapturedAmountIsRefundedAndOrderStaysPayable(): void
    {
        $payment = $this->starter()->start($this->orderId, 'alice', 'key-1')->payment;

        self::assertSame('refund_required', $this->webhook($payment->paymentId, true, 100)['body']['outcome']);
        self::assertSame('refunded', $this->paymentStatus($payment->paymentId));
        self::assertSame('awaiting_payment', $this->db->fetchOne('SELECT status FROM orders WHERE id = ?', [$this->orderId]));
    }

    public function testForgedOrStaleSignatureIsRejected(): void
    {
        $payment = $this->starter()->start($this->orderId, 'alice', 'key-1')->payment;
        $sandbox = static::getContainer()->get(SandboxPaymentProvider::class);
        $signed = $sandbox->buildWebhook('sbx_'.$payment->paymentId, true, 4500, 'EUR');

        $tampered = str_replace('4500', '4501', $signed['body']);
        self::assertSame(400, $this->send($tampered, $signed['signatureHeader'])['status']);
        self::assertSame(400, $this->send($signed['body'], 't=1,v1='.str_repeat('0', 64))['status']);
        self::assertSame(400, $this->send($signed['body'], '')['status']);
        self::assertSame('pending', $this->paymentStatus($payment->paymentId));
    }

    private function starter(): PaymentStarter
    {
        return static::getContainer()->get(PaymentStarter::class);
    }

    private function paymentStatus(string $paymentId): string
    {
        return (string) $this->db->fetchOne('SELECT status FROM payments WHERE id = ?', [$paymentId]);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function webhook(string $paymentId, bool $succeeded, int $amount, ?string $reason = null): array
    {
        $signed = static::getContainer()->get(SandboxPaymentProvider::class)->buildWebhook('sbx_'.$paymentId, $succeeded, $amount, 'EUR', $reason);

        return $this->send($signed['body'], $signed['signatureHeader']);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function send(string $body, string $signature): array
    {
        $request = Request::create('/api/payments/webhook/sandbox', 'POST', content: $body);
        if ('' !== $signature) {
            $request->headers->set(SandboxPaymentProvider::SIGNATURE_HEADER, $signature);
        }
        $response = static::getContainer()->get(PaymentWebhookController::class)('sandbox', $request);

        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true)];
    }
}
