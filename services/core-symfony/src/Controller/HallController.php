<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\HallLayoutProvider;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * GET /api/events/{id}/hall — public, no access token (security.yaml: firewall
 * "public_hall" + PUBLIC_ACCESS rule). Called by frontend/src/api/core.ts.
 *
 *   {"concertId", "currency", "width", "height",
 *    "seats": [{"id", "section", "row", "number", "priceCents", "x", "y"}]}
 *   = HallLayout / HallSeat in frontend/src/types/seat.ts.
 *   x / y are seat centres in viewBox units; viewBox = "0 0 width height".
 *
 * 200  plan, Cache-Control: public, max-age=300 + ETag
 * 304  If-None-Match matches the current ETag (no body)
 * 404  unknown event, draft (unpublished) event, or id is not a UUID — indistinguishable
 *
 * Static geometry and prices only; live seat statuses come from realtime-node.
 */
#[AsController]
final class HallController
{
    /** The plan does not change during a sale; after max-age clients revalidate with the ETag. */
    public const MAX_AGE_SECONDS = 300;

    public function __construct(private readonly HallLayoutProvider $layouts)
    {
    }

    #[Route('/events/{id}/hall', name: 'event_hall', methods: ['GET'])]
    public function __invoke(string $id, Request $request): Response
    {
        $layout = Uuid::isValid($id) ? $this->layouts->get($id) : null;
        if (null === $layout) {
            return new JsonResponse(['error' => 'Event not found.'], Response::HTTP_NOT_FOUND);
        }

        $response = new Response($layout['json'], Response::HTTP_OK, ['Content-Type' => 'application/json']);
        $response->setPublic();
        $response->setMaxAge(self::MAX_AGE_SECONDS);
        $response->setEtag($layout['etag']);

        // 304 with an empty body when the client's If-None-Match is current.
        $response->isNotModified($request);

        return $response;
    }
}
