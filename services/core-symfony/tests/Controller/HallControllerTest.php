<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\HallController;
use App\Service\HallLayoutProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Unit test of the HTTP layer. The response body (DQL, width / height) and the
 * public access through the firewall are covered by tests/Functional/HallLayoutTest.
 */
final class HallControllerTest extends TestCase
{
    private const EVENT = '0193a1b2-0000-7000-8000-000000000002';
    private const JSON = '{"concertId":"0193a1b2-0000-7000-8000-000000000002","currency":"EUR","width":140,"height":80,"seats":[{"id":"s1","section":"A","row":"1","number":1,"priceCents":5000,"x":120,"y":60}]}';
    private const ETAG = 'abc123';

    public function testReturnsLayoutAsCacheableJson(): void
    {
        $response = $this->controller()(self::EVENT, Request::create('/api/events/'.self::EVENT.'/hall'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->headers->get('Content-Type'));
        self::assertSame(self::JSON, $response->getContent());
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertSame('300', $response->headers->getCacheControlDirective('max-age'));
        self::assertSame('"'.self::ETAG.'"', $response->headers->get('ETag'));
    }

    public function testMatchingIfNoneMatchGives304WithoutBody(): void
    {
        $request = Request::create('/api/events/'.self::EVENT.'/hall');
        $request->headers->set('If-None-Match', '"'.self::ETAG.'"');

        $response = $this->controller()(self::EVENT, $request);

        self::assertSame(304, $response->getStatusCode());
        self::assertSame('', (string) $response->getContent());
        self::assertSame('"'.self::ETAG.'"', $response->headers->get('ETag'));
    }

    public function testStaleIfNoneMatchGivesFullBody(): void
    {
        $request = Request::create('/api/events/'.self::EVENT.'/hall');
        $request->headers->set('If-None-Match', '"outdated"');

        self::assertSame(200, $this->controller()(self::EVENT, $request)->getStatusCode());
    }

    public function testUnknownEventIs404(): void
    {
        $layouts = $this->createStub(HallLayoutProvider::class);
        $layouts->method('get')->willReturn(null);

        $response = (new HallController($layouts))(self::EVENT, Request::create('/'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(['error' => 'Event not found.'], json_decode((string) $response->getContent(), true));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
    }

    public function testNonUuidIdIs404WithoutLookup(): void
    {
        $layouts = $this->createMock(HallLayoutProvider::class);
        $layouts->expects(self::never())->method('get');

        self::assertSame(404, (new HallController($layouts))('not-a-uuid', Request::create('/'))->getStatusCode());
    }

    private function controller(): HallController
    {
        $layouts = $this->createStub(HallLayoutProvider::class);
        $layouts->method('get')->willReturn(['json' => self::JSON, 'etag' => self::ETAG]);

        return new HallController($layouts);
    }
}
