<?php

declare(strict_types=1);

namespace App\Security;

use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationFailureEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationSuccessEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTExpiredEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTInvalidEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTNotFoundEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;

/**
 * Response bodies of the auth endpoints and of every 401, as documented in
 * docs/api-contracts/auth.md. Errors: {"error": "<code>", "message": "<text>"};
 * 401 carries WWW-Authenticate per RFC 6750.
 */
final class AuthResponseListener
{
    public const REFRESH_TOKEN_FIELD = 'refreshToken';
    public const REFRESH_TOKEN_EXPIRES_FIELD = 'refreshTokenExpiresAt';

    /**
     * Login, refresh and register all end here. Runs after gesdinet's listener
     * (priority 0) has attached the rotated refresh token.
     */
    #[AsEventListener(event: Events::AUTHENTICATION_SUCCESS, priority: -100)]
    public function onSuccess(AuthenticationSuccessEvent $event): void
    {
        $data = $event->getData();
        $refreshExpires = $data[self::REFRESH_TOKEN_EXPIRES_FIELD] ?? null;

        $event->setData([
            'tokenType' => 'Bearer',
            'accessToken' => $data['token'],
            'expiresIn' => AuthContract::ACCESS_TOKEN_TTL_SECONDS,
            'refreshToken' => $data[self::REFRESH_TOKEN_FIELD],
            'refreshTokenExpiresAt' => \is_int($refreshExpires)
                ? (new \DateTimeImmutable('@'.$refreshExpires))->format(\DateTimeInterface::RFC3339_EXTENDED)
                : null,
            'userId' => $event->getUser()->getUserIdentifier(),
        ]);
    }

    /** Failed login (json_login) or refresh (gesdinet) — both use lexik's failure handler. */
    #[AsEventListener(event: Events::AUTHENTICATION_FAILURE)]
    public function onFailure(AuthenticationFailureEvent $event): void
    {
        $exception = $event->getException();
        $path = $event->getRequest()?->getPathInfo() ?? '';

        if ($exception instanceof TooManyLoginAttemptsAuthenticationException) {
            $response = self::error(Response::HTTP_TOO_MANY_REQUESTS, AuthContract::ERROR_TOO_MANY_ATTEMPTS, 'Too many failed login attempts, try again later.');
            $response->headers->set('Retry-After', '60');
            $event->setResponse($response);

            return;
        }

        $event->setResponse(str_ends_with($path, '/auth/refresh')
            ? self::unauthorized(AuthContract::ERROR_REFRESH_TOKEN_INVALID, 'Refresh token is missing, unknown, already used or expired.', null)
            : self::unauthorized(AuthContract::ERROR_INVALID_CREDENTIALS, 'Invalid e-mail or password.', null));
    }

    #[AsEventListener(event: Events::JWT_NOT_FOUND)]
    public function onTokenNotFound(JWTNotFoundEvent $event): void
    {
        // RFC 6750 §3.1: no error attribute when the request carried no token.
        $event->setResponse(self::unauthorized(AuthContract::ERROR_TOKEN_MISSING, 'Authorization: Bearer <access token> header is required.', null));
    }

    #[AsEventListener(event: Events::JWT_INVALID)]
    public function onTokenInvalid(JWTInvalidEvent $event): void
    {
        $event->setResponse(self::unauthorized(AuthContract::ERROR_TOKEN_INVALID, 'Access token is invalid.', 'invalid_token'));
    }

    #[AsEventListener(event: Events::JWT_EXPIRED)]
    public function onTokenExpired(JWTExpiredEvent $event): void
    {
        $event->setResponse(self::unauthorized(AuthContract::ERROR_TOKEN_EXPIRED, 'Access token has expired; refresh it.', 'invalid_token'));
    }

    public static function error(int $status, string $code, string $message): JsonResponse
    {
        return new JsonResponse(['error' => $code, 'message' => $message], $status);
    }

    private static function unauthorized(string $code, string $message, ?string $bearerError): JsonResponse
    {
        $response = self::error(Response::HTTP_UNAUTHORIZED, $code, $message);
        $challenge = sprintf('Bearer realm="%s"', AuthContract::REALM);
        if (null !== $bearerError) {
            $challenge .= sprintf(', error="%s", error_description="%s"', $bearerError, $message);
        }
        $response->headers->set('WWW-Authenticate', $challenge);

        return $response;
    }
}
