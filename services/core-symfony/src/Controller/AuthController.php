<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Security\AuthContract;
use App\Security\AuthResponseListener;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Authentication\AuthenticationSuccessHandler;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Auth endpoints (docs/api-contracts/auth.md). All are public; tokens are
 * returned in the body, the access token is then sent as
 * "Authorization: Bearer <accessToken>".
 *
 *   POST /api/auth/register  {"email","password"}  201 tokens | 400 | 409
 *   POST /api/auth/login     {"email","password"}  200 tokens | 401 | 429   (firewall auth_login)
 *   POST /api/auth/refresh   {"refreshToken"}      200 tokens | 401         (firewall auth_refresh)
 *   POST /api/auth/logout    {"refreshToken"}      204        | 400
 */
#[AsController]
#[Route('/auth', name: 'auth_')]
final class AuthController
{
    public const MIN_PASSWORD_LENGTH = 8;
    /** Bounds hashing cost of a single request. */
    public const MAX_PASSWORD_LENGTH = 4096;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
        #[Autowire(service: 'lexik_jwt_authentication.handler.authentication_success')]
        private readonly AuthenticationSuccessHandler $tokens,
        private readonly RefreshTokenManagerInterface $refreshTokens,
    ) {
    }

    #[Route('/register', name: 'register', methods: ['POST'])]
    public function register(Request $request): Response
    {
        $body = self::jsonBody($request);
        $email = \is_string($body['email'] ?? null) ? User::normalizeEmail($body['email']) : '';
        $password = $body['password'] ?? null;

        if ('' === $email || mb_strlen($email) > User::MAX_EMAIL_LENGTH || false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            return self::invalid('Field "email" must be a valid e-mail address of at most '.User::MAX_EMAIL_LENGTH.' characters.');
        }
        if (!\is_string($password) || mb_strlen($password) < self::MIN_PASSWORD_LENGTH || mb_strlen($password) > self::MAX_PASSWORD_LENGTH) {
            return self::invalid(sprintf('Field "password" must be a string of %d to %d characters.', self::MIN_PASSWORD_LENGTH, self::MAX_PASSWORD_LENGTH));
        }

        $user = new User($email);
        $user->setPassword($this->hasher->hashPassword($user, $password));

        try {
            $this->em->persist($user);
            $this->em->flush();
        } catch (UniqueConstraintViolationException) {
            return AuthResponseListener::error(Response::HTTP_CONFLICT, AuthContract::ERROR_EMAIL_TAKEN, 'An account with this e-mail already exists.');
        }

        // Same body as login: access token + refresh token (attached by gesdinet).
        $response = $this->tokens->handleAuthenticationSuccess($user);
        $response->setStatusCode(Response::HTTP_CREATED);

        return $response;
    }

    /** Reached only when the auth_login firewall did not handle the request (not JSON). */
    #[Route('/login', name: 'login', methods: ['POST'])]
    public function login(): JsonResponse
    {
        return self::invalid('Send a JSON body {"email": "...", "password": "..."} with Content-Type: application/json.');
    }

    /** Reached only when the auth_refresh firewall did not handle the request. */
    #[Route('/refresh', name: 'refresh', methods: ['POST'])]
    public function refresh(): JsonResponse
    {
        return self::invalid('Send a JSON body {"refreshToken": "..."} with Content-Type: application/json.');
    }

    /**
     * Invalidates the refresh token. Idempotent and silent: 204 whether or not
     * the token existed, so it cannot be used to probe tokens. The access token
     * stays valid until its exp (at most 15 minutes) — it is not revocable.
     */
    #[Route('/logout', name: 'logout', methods: ['POST'])]
    public function logout(Request $request): Response
    {
        $token = self::jsonBody($request)[AuthResponseListener::REFRESH_TOKEN_FIELD] ?? null;
        if (!\is_string($token) || '' === $token || \strlen($token) > 255) {
            return self::invalid('Field "refreshToken" is required.');
        }

        $refreshToken = $this->refreshTokens->get($token);
        if (null !== $refreshToken) {
            $this->refreshTokens->delete($refreshToken);
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /** @return array<mixed> */
    private static function jsonBody(Request $request): array
    {
        try {
            $body = json_decode($request->getContent(), true, 4, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return \is_array($body) ? $body : [];
    }

    private static function invalid(string $message): JsonResponse
    {
        return AuthResponseListener::error(Response::HTTP_BAD_REQUEST, AuthContract::ERROR_INVALID_REQUEST, $message);
    }
}
