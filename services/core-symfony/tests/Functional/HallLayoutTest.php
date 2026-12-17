<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Service\HallLayoutProvider;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * GET /api/events/{id}/hall through the real firewall and PostgreSQL
 * (pulsetick_test). Rows are committed (the client boots its own kernel) and
 * removed in tearDown; every test uses a fresh event id, so the layout cache
 * never serves another test's data.
 */
final class HallLayoutTest extends WebTestCase
{
    private KernelBrowser $client;
    private Connection $db;
    /** @var list<string> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->db = static::getContainer()->get(Connection::class);

        try {
            $this->db->executeQuery('SELECT x, y FROM seats LIMIT 1');
        } catch (\Throwable $e) {
            self::markTestSkipped('PostgreSQL test database with migrations is not available: '.$e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->events as $id) {
                $this->db->executeStatement('DELETE FROM seats WHERE event_id = ?', [$id]);
                $this->db->executeStatement('DELETE FROM events WHERE id = ?', [$id]);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testPublicWithoutTokenAndMatchesFrontendHallLayout(): void
    {
        $event = $this->event('USD');
        $b2 = $this->seat($event, 'B', '1', 2, 3000, 200, 140);
        $a2 = $this->seat($event, 'A', '1', 2, 5000, 60, 40);
        $a1 = $this->seat($event, 'A', '1', 1, 5000, 40, 40);

        $this->client->request('GET', "/api/events/$event/hall");
        $response = $this->client->getResponse();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->headers->get('Content-Type'));
        self::assertSame([
            'concertId' => $event,
            'currency' => 'USD',
            'width' => 200 + HallLayoutProvider::PADDING,
            'height' => 140 + HallLayoutProvider::PADDING,
            'seats' => [
                ['id' => $a1, 'section' => 'A', 'row' => '1', 'number' => 1, 'priceCents' => 5000, 'x' => 40, 'y' => 40],
                ['id' => $a2, 'section' => 'A', 'row' => '1', 'number' => 2, 'priceCents' => 5000, 'x' => 60, 'y' => 40],
                ['id' => $b2, 'section' => 'B', 'row' => '1', 'number' => 2, 'priceCents' => 3000, 'x' => 200, 'y' => 140],
            ],
        ], json_decode((string) $response->getContent(), true));

        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertSame('300', $response->headers->getCacheControlDirective('max-age'));
        self::assertMatchesRegularExpression('/^"[0-9a-f]+"$/', (string) $response->headers->get('ETag'));
    }

    /** The frontend sends its token everywhere once logged in; an expired one must not break the plan. */
    public function testBrokenOrExpiredBearerTokenIsIgnored(): void
    {
        $event = $this->event();
        $this->seat($event, 'A', '1', 1, 5000, 40, 40);

        $this->client->request('GET', "/api/events/$event/hall", server: ['HTTP_AUTHORIZATION' => 'Bearer not.a.valid.jwt']);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    public function testRevalidationWithEtagGives304(): void
    {
        $event = $this->event();
        $this->seat($event, 'A', '1', 1, 5000, 40, 40);

        $this->client->request('GET', "/api/events/$event/hall");
        $etag = (string) $this->client->getResponse()->headers->get('ETag');

        $this->client->request('GET', "/api/events/$event/hall", server: ['HTTP_IF_NONE_MATCH' => $etag]);

        self::assertSame(304, $this->client->getResponse()->getStatusCode());
        self::assertSame('', (string) $this->client->getResponse()->getContent());
    }

    public function testEventWithoutSeatsHasEmptyPlan(): void
    {
        $event = $this->event();

        $this->client->request('GET', "/api/events/$event/hall");
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);

        self::assertSame([], $body['seats']);
        self::assertSame(HallLayoutProvider::PADDING, $body['width']);
        self::assertSame(HallLayoutProvider::PADDING, $body['height']);
    }

    public function testUnknownOrMalformedEventIs404WithoutToken(): void
    {
        $this->client->request('GET', '/api/events/'.Uuid::v7()->toRfc4122().'/hall');
        self::assertSame(404, $this->client->getResponse()->getStatusCode());

        $this->client->request('GET', '/api/events/not-a-uuid/hall');
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    public function testOnlyGetIsPublic(): void
    {
        $event = $this->event();

        $this->client->request('POST', "/api/events/$event/hall");

        self::assertSame(405, $this->client->getResponse()->getStatusCode());
    }

    /** An unpublished plan (prices included) must not leak; the response must not even reveal it exists. */
    public function testDraftEventLooksExactlyLikeAnUnknownOne(): void
    {
        $draft = $this->event(status: 'draft');
        $this->seat($draft, 'VIP', '1', 1, 99900, 40, 40);

        $this->client->request('GET', "/api/events/$draft/hall");
        $draftResponse = $this->client->getResponse();
        $this->client->request('GET', '/api/events/'.Uuid::v7()->toRfc4122().'/hall');
        $unknownResponse = $this->client->getResponse();

        self::assertSame(404, $draftResponse->getStatusCode());
        self::assertSame($unknownResponse->getContent(), $draftResponse->getContent());
        self::assertStringNotContainsString('99900', (string) $draftResponse->getContent());
        self::assertFalse($draftResponse->headers->hasCacheControlDirective('public'), 'A 404 must not be cached by shared caches');
    }

    /** @return iterable<string, array{string}> */
    public static function publishedStatuses(): iterable
    {
        yield 'on_sale' => ['on_sale'];
        yield 'closed' => ['closed'];
        yield 'cancelled' => ['cancelled'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('publishedStatuses')]
    public function testPublishedEventsKeepTheirPlan(string $status): void
    {
        $event = $this->event(status: $status);
        $this->seat($event, 'A', '1', 1, 5000, 40, 40);

        $this->client->request('GET', "/api/events/$event/hall");

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    private function event(string $currency = 'EUR', string $status = 'on_sale'): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->db->executeStatement(
            "INSERT INTO events (id, title, venue, starts_at, currency, status, created_at)
             VALUES (?, 'Hall test', 'Arena', now() + interval '30 days', ?, ?, now())",
            [$id, $currency, $status],
        );
        $this->events[] = $id;

        return $id;
    }

    private function seat(string $event, string $section, string $row, int $number, int $price, int $x, int $y): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->db->executeStatement(
            "INSERT INTO seats (id, event_id, section, row_label, number, price_cents, status, x, y)
             VALUES (?, ?, ?, ?, ?, ?, 'available', ?, ?)",
            [$id, $event, $section, $row, $number, $price, $x, $y],
        );

        return $id;
    }
}
