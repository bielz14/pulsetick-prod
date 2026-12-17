<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Security\AuthContract;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Whole auth flow through the HTTP kernel and PostgreSQL (pulsetick_test).
 * Tokens are checked the way booking-node / realtime-node must check them
 * (docs/api-contracts/auth.md): RS256 signature with the PUBLIC key only,
 * exact claim set, iss / aud / sub / exp.
 */
final class AuthFlowTest extends WebTestCase
{
    private const EMAIL_DOMAIN = '@auth-test.pulsetick.invalid';
    private const PASSWORD = 'correct horse battery';

    private KernelBrowser $client;
    private Connection $db;

    protected function setUp(): void
    {
        // Login throttling is keyed by client IP: a random address per test keeps the
        // (persistent) throttling counters of different tests and runs apart.
        $this->client = static::createClient(server: [
            'REMOTE_ADDR' => sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254)),
        ]);
        $this->db = static::getContainer()->get(Connection::class);

        try {
            $this->db->executeQuery('SELECT 1 FROM users LIMIT 1');
        } catch (\Throwable $e) {
            self::markTestSkipped('PostgreSQL test database with migrations is not available: '.$e->getMessage());
        }
        if (!is_file($this->publicKeyPath())) {
            self::markTestSkipped('JWT key pair missing: php bin/console lexik:jwt:generate-keypair');
        }
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->db) && $this->db->createSchemaManager()->tablesExist(['users', 'refresh_tokens'])) {
                $this->db->executeStatement(
                    'DELETE FROM refresh_tokens WHERE username IN (SELECT id::text FROM users WHERE email LIKE ?)',
                    ['%'.self::EMAIL_DOMAIN],
                );
                $this->db->executeStatement('DELETE FROM users WHERE email LIKE ?', ['%'.self::EMAIL_DOMAIN]);
            }
        } finally {
            // Always shut the kernel down, or every following test fails to boot.
            parent::tearDown();
        }
    }

    public function testRegisterIssuesContractConformingTokens(): void
    {
        [$status, $body] = $this->post('/api/auth/register', ['email' => $this->email(), 'password' => self::PASSWORD]);

        self::assertSame(201, $status);
        self::assertSame(['tokenType', 'accessToken', 'expiresIn', 'refreshToken', 'refreshTokenExpiresAt', 'userId'], array_keys($body));
        self::assertSame('Bearer', $body['tokenType']);
        self::assertSame(900, $body['expiresIn']);
        self::assertTrue(Uuid::isValid($body['userId']));
        self::assertMatchesRegularExpression(AuthContract::SUBJECT_PATTERN, $body['userId']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{128}$/', $body['refreshToken']);
        $refreshExpires = new \DateTimeImmutable($body['refreshTokenExpiresAt']);
        self::assertEqualsWithDelta(time() + 1_209_600, $refreshExpires->getTimestamp(), 5);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}\+00:00$/', $body['refreshTokenExpiresAt']);

        [$header, $claims] = $this->verifiedToken($body['accessToken']);

        $headerKeys = array_keys($header);
        sort($headerKeys);
        self::assertSame(['alg', 'kid', 'typ'], $headerKeys);
        self::assertSame('RS256', $header['alg']);
        self::assertSame('JWT', $header['typ']);
        self::assertSame($this->expectedKid(), $header['kid']);

        $keys = array_keys($claims);
        sort($keys);
        self::assertSame(['aud', 'exp', 'iat', 'iss', 'jti', 'sub'], $keys, 'Exactly the contract claims, nothing else');
        self::assertSame('pulsetick-core', $claims['iss']);
        self::assertSame('pulsetick', $claims['aud']);
        self::assertSame($body['userId'], $claims['sub']);
        self::assertTrue(Uuid::isValid($claims['jti']));
        self::assertIsInt($claims['iat']);
        self::assertIsInt($claims['exp']);
        self::assertSame(900, $claims['exp'] - $claims['iat']);
        self::assertEqualsWithDelta(time(), $claims['iat'], 5);
    }

    public function testEveryTokenHasItsOwnJti(): void
    {
        $email = $this->register();
        $a = $this->verifiedToken($this->login($email)['accessToken'])[1];
        $b = $this->verifiedToken($this->login($email)['accessToken'])[1];

        self::assertNotSame($a['jti'], $b['jti']);
        self::assertSame($a['sub'], $b['sub']);
    }

    public function testEmailIsUniqueCaseInsensitively(): void
    {
        $local = 'Dup-'.bin2hex(random_bytes(4));
        $this->post('/api/auth/register', ['email' => $local.self::EMAIL_DOMAIN, 'password' => self::PASSWORD]);

        [$status, $body] = $this->post('/api/auth/register', ['email' => '  '.strtoupper($local).self::EMAIL_DOMAIN, 'password' => self::PASSWORD]);

        self::assertSame(409, $status);
        self::assertSame('email_taken', $body['error']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidRegistrations(): iterable
    {
        yield 'no body' => [[]];
        yield 'bad e-mail' => [['email' => 'not-an-email', 'password' => self::PASSWORD]];
        yield 'short password' => [['email' => 'x'.self::EMAIL_DOMAIN, 'password' => 'short']];
        yield 'password not a string' => [['email' => 'x'.self::EMAIL_DOMAIN, 'password' => 12345678]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidRegistrations')]
    public function testInvalidRegistrationIs400(array $payload): void
    {
        [$status, $body] = $this->post('/api/auth/register', $payload);

        self::assertSame(400, $status);
        self::assertSame('invalid_request', $body['error']);
        self::assertIsString($body['message']);
    }

    public function testLoginWithWrongPasswordIs401(): void
    {
        $email = $this->register();

        [$status, $body] = $this->post('/api/auth/login', ['email' => $email, 'password' => 'wrong password!']);

        self::assertSame(401, $status);
        self::assertSame(['error' => 'invalid_credentials', 'message' => 'Invalid e-mail or password.'], $body);
        self::assertSame('Bearer realm="pulsetick"', $this->client->getResponse()->headers->get('WWW-Authenticate'));
    }

    public function testLoginIsThrottledAfterFiveFailures(): void
    {
        $email = $this->register();

        for ($i = 0; $i < 5; ++$i) {
            self::assertSame(401, $this->post('/api/auth/login', ['email' => $email, 'password' => 'wrong password!'])[0]);
        }
        [$status, $body] = $this->post('/api/auth/login', ['email' => $email, 'password' => self::PASSWORD]);

        self::assertSame(429, $status);
        self::assertSame('too_many_attempts', $body['error']);
        self::assertSame('60', $this->client->getResponse()->headers->get('Retry-After'));
    }

    public function testAccessTokenOpensProtectedEndpointAsItsSubject(): void
    {
        $tokens = $this->login($this->register());

        // Unknown order: 404 proves the request passed authentication.
        self::assertSame(404, $this->pay($tokens['accessToken'])[0]);
    }

    public function testMissingTokenIs401TokenMissing(): void
    {
        [$status, $body] = $this->pay(null);

        self::assertSame(401, $status);
        self::assertSame('token_missing', $body['error']);
        self::assertSame('Bearer realm="pulsetick"', $this->client->getResponse()->headers->get('WWW-Authenticate'));
    }

    public function testGarbageTokenIs401TokenInvalid(): void
    {
        [$status, $body] = $this->pay('not.a.jwt');

        self::assertSame(401, $status);
        self::assertSame('token_invalid', $body['error']);
        self::assertStringStartsWith('Bearer realm="pulsetick", error="invalid_token"', (string) $this->client->getResponse()->headers->get('WWW-Authenticate'));
    }

    public function testTamperedTokenIs401TokenInvalid(): void
    {
        $token = $this->login($this->register())['accessToken'];
        [$h, $p, $s] = explode('.', $token);
        $claims = json_decode(self::b64urlDecode($p), true);
        $claims['sub'] = 'somebody-else';
        $forged = $h.'.'.self::b64url(json_encode($claims)).'.'.$s;

        self::assertSame('token_invalid', $this->pay($forged)[1]['error']);
    }

    public function testExpiredTokenIs401TokenExpired(): void
    {
        $token = $this->signed(['iss' => 'pulsetick-core', 'aud' => 'pulsetick', 'sub' => 'u1', 'jti' => Uuid::v4()->toRfc4122(), 'iat' => time() - 1000, 'exp' => time() - 100]);

        [$status, $body] = $this->pay($token);

        self::assertSame(401, $status);
        self::assertSame('token_expired', $body['error']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function foreignClaims(): iterable
    {
        yield 'wrong issuer' => [['iss' => 'someone-else']];
        yield 'wrong audience' => [['aud' => 'other-app']];
        yield 'sub with colon' => [['sub' => 'evil:key']];
        yield 'no jti' => [['jti' => null]];
    }

    /** Correctly signed by our key, but not a PulseTick access token: rejected by the claim checks. */
    #[\PHPUnit\Framework\Attributes\DataProvider('foreignClaims')]
    public function testSignedTokenWithForeignClaimsIs401TokenInvalid(array $override): void
    {
        $claims = array_filter(
            $override + ['iss' => 'pulsetick-core', 'aud' => 'pulsetick', 'sub' => 'u1', 'jti' => Uuid::v4()->toRfc4122(), 'iat' => time(), 'exp' => time() + 900],
            static fn ($v): bool => null !== $v,
        );

        self::assertSame('token_invalid', $this->pay($this->signed($claims))[1]['error'] ?? null);
    }

    public function testRefreshRotatesTheRefreshToken(): void
    {
        $first = $this->login($this->register());

        [$status, $second] = $this->post('/api/auth/refresh', ['refreshToken' => $first['refreshToken']]);

        self::assertSame(200, $status);
        self::assertNotSame($first['refreshToken'], $second['refreshToken']);
        self::assertSame($first['userId'], $second['userId']);
        self::assertSame($first['userId'], $this->verifiedToken($second['accessToken'])[1]['sub']);

        // The used refresh token is gone (single use).
        [$status, $body] = $this->post('/api/auth/refresh', ['refreshToken' => $first['refreshToken']]);
        self::assertSame(401, $status);
        self::assertSame('refresh_token_invalid', $body['error']);
        // The rotated one still works.
        self::assertSame(200, $this->post('/api/auth/refresh', ['refreshToken' => $second['refreshToken']])[0]);
    }

    public function testRefreshWithUnknownTokenIs401(): void
    {
        [$status, $body] = $this->post('/api/auth/refresh', ['refreshToken' => str_repeat('a', 128)]);

        self::assertSame(401, $status);
        self::assertSame('refresh_token_invalid', $body['error']);
    }

    public function testLogoutInvalidatesTheRefreshToken(): void
    {
        $tokens = $this->login($this->register());

        self::assertSame(204, $this->post('/api/auth/logout', ['refreshToken' => $tokens['refreshToken']])[0]);
        self::assertSame(401, $this->post('/api/auth/refresh', ['refreshToken' => $tokens['refreshToken']])[0]);
        // Idempotent and silent for an already invalid token.
        self::assertSame(204, $this->post('/api/auth/logout', ['refreshToken' => $tokens['refreshToken']])[0]);
    }

    public function testLogoutWithoutTokenIs400(): void
    {
        [$status, $body] = $this->post('/api/auth/logout', []);

        self::assertSame(400, $status);
        self::assertSame('invalid_request', $body['error']);
    }

    // ------------------------------------------------------------------ helpers

    private function email(): string
    {
        return 'u-'.bin2hex(random_bytes(6)).self::EMAIL_DOMAIN;
    }

    private function register(): string
    {
        $email = $this->email();
        self::assertSame(201, $this->post('/api/auth/register', ['email' => $email, 'password' => self::PASSWORD])[0]);

        return $email;
    }

    /** @return array<string, mixed> */
    private function login(string $email): array
    {
        [$status, $body] = $this->post('/api/auth/login', ['email' => $email, 'password' => self::PASSWORD]);
        self::assertSame(200, $status, json_encode($body) ?: '');

        return $body;
    }

    /** @return array{int, array<string, mixed>} */
    private function post(string $uri, array $payload, array $server = []): array
    {
        $this->client->request('POST', $uri, server: $server + ['CONTENT_TYPE' => 'application/json'], content: json_encode($payload, \JSON_THROW_ON_ERROR));
        $response = $this->client->getResponse();

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true) ?? []];
    }

    /** @return array{int, array<string, mixed>} */
    private function pay(?string $accessToken): array
    {
        $server = ['HTTP_IDEMPOTENCY_KEY' => 'k-'.bin2hex(random_bytes(4))];
        if (null !== $accessToken) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$accessToken;
        }

        return $this->post('/api/orders/'.Uuid::v7()->toRfc4122().'/payments', [], $server);
    }

    /**
     * Verifies like a foreign service would: public key + openssl only.
     *
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private function verifiedToken(string $jwt): array
    {
        $parts = explode('.', $jwt);
        self::assertCount(3, $parts);
        [$h, $p, $s] = $parts;

        $publicKey = openssl_pkey_get_public((string) file_get_contents($this->publicKeyPath()));
        self::assertSame(1, openssl_verify($h.'.'.$p, self::b64urlDecode($s), $publicKey, \OPENSSL_ALGO_SHA256), 'RS256 signature verifies with the public key');

        return [json_decode(self::b64urlDecode($h), true), json_decode(self::b64urlDecode($p), true)];
    }

    /** Signs arbitrary claims with core's private key (to build expired / foreign tokens). */
    private function signed(array $claims): string
    {
        $privateKey = openssl_pkey_get_private(
            (string) file_get_contents(static::getContainer()->getParameter('kernel.project_dir').'/config/jwt/private.pem'),
            (string) ($_SERVER['JWT_PASSPHRASE'] ?? $_ENV['JWT_PASSPHRASE'] ?? getenv('JWT_PASSPHRASE')),
        );
        self::assertNotFalse($privateKey);
        $input = self::b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.self::b64url(json_encode($claims));
        openssl_sign($input, $signature, $privateKey, \OPENSSL_ALGO_SHA256);

        return $input.'.'.self::b64url($signature);
    }

    private function expectedKid(): string
    {
        $rsa = openssl_pkey_get_details(openssl_pkey_get_public((string) file_get_contents($this->publicKeyPath())))['rsa'];

        return self::b64url(hash('sha256', sprintf('{"e":"%s","kty":"RSA","n":"%s"}', self::b64url($rsa['e']), self::b64url($rsa['n'])), true));
    }

    private function publicKeyPath(): string
    {
        return static::getContainer()->getParameter('kernel.project_dir').'/config/jwt/public/public.pem';
    }

    private static function b64url(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    private static function b64urlDecode(string $value): string
    {
        return (string) base64_decode(strtr($value, '-_', '+/'), true);
    }
}
