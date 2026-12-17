<?php

declare(strict_types=1);

namespace App\Security;

use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTCreatedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTDecodedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Lexik\Bundle\JWTAuthenticationBundle\Services\KeyLoader\KeyLoaderInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Uid\Uuid;

/**
 * Shapes and checks access-token claims exactly as docs/api-contracts/auth.md says.
 *
 * Created token (lexik adds iat / exp = iat + 900 as integer seconds):
 *   header  {"alg":"RS256","typ":"JWT","kid":"<RFC 7638 thumbprint of the public key>"}
 *   payload {"iss","aud","sub","jti","iat","exp"} — nothing else (no roles, no e-mail).
 *
 * Decoded token (core's own API firewall): lexik has verified signature and exp;
 * this adds iss, aud, sub format and jti presence — the same checks every other
 * service must perform.
 */
final class JwtClaimsListener
{
    private ?string $keyId = null;

    public function __construct(
        #[Autowire(service: 'lexik_jwt_authentication.key_loader')]
        private readonly KeyLoaderInterface $keyLoader,
    ) {
    }

    #[AsEventListener(event: Events::JWT_CREATED)]
    public function onCreated(JWTCreatedEvent $event): void
    {
        $sub = (string) ($event->getData()['sub'] ?? '');
        if (1 !== preg_match(AuthContract::SUBJECT_PATTERN, $sub)) {
            // Never issue a token other services would have to reject.
            throw new \LogicException(sprintf('User identifier "%s" is not a valid JWT sub (%s).', $sub, AuthContract::SUBJECT_PATTERN));
        }

        $event->setData([
            'iss' => AuthContract::ISSUER,
            'aud' => AuthContract::AUDIENCE,
            'sub' => $sub,
            'jti' => Uuid::v4()->toRfc4122(),
        ]);

        $header = $event->getHeader();
        $header['kid'] = $this->keyId();
        $event->setHeader($header);
    }

    #[AsEventListener(event: Events::JWT_DECODED)]
    public function onDecoded(JWTDecodedEvent $event): void
    {
        if (!self::hasValidClaims($event->getPayload())) {
            $event->markAsInvalid();
        }
    }

    /** @param array<string, mixed> $payload */
    public static function hasValidClaims(array $payload): bool
    {
        $aud = $payload['aud'] ?? null;
        $audienceOk = AuthContract::AUDIENCE === $aud
            || (\is_array($aud) && \in_array(AuthContract::AUDIENCE, $aud, true));

        return AuthContract::ISSUER === ($payload['iss'] ?? null)
            && $audienceOk
            && \is_string($payload['sub'] ?? null) && 1 === preg_match(AuthContract::SUBJECT_PATTERN, $payload['sub'])
            && \is_string($payload['jti'] ?? null) && '' !== $payload['jti']
            && \is_int($payload['iat'] ?? null) && $payload['iat'] <= time() + AuthContract::CLOCK_SKEW_SECONDS
            && \is_int($payload['exp'] ?? null);
    }

    /** RFC 7638 JWK thumbprint (SHA-256, base64url) of the RSA public key. */
    private function keyId(): string
    {
        if (null !== $this->keyId) {
            return $this->keyId;
        }

        $key = openssl_pkey_get_public($this->keyLoader->loadKey(KeyLoaderInterface::TYPE_PUBLIC));
        $rsa = false !== $key ? (openssl_pkey_get_details($key)['rsa'] ?? null) : null;
        if (!\is_array($rsa)) {
            throw new \LogicException('JWT public key is not an RSA key; RS256 requires one.');
        }

        // Required members only, lexicographic order, no whitespace (RFC 7638 §3).
        $jwk = sprintf('{"e":"%s","kty":"RSA","n":"%s"}', self::base64url($rsa['e']), self::base64url($rsa['n']));

        return $this->keyId = self::base64url(hash('sha256', $jwk, true));
    }

    private static function base64url(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }
}
