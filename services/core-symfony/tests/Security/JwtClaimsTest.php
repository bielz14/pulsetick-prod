<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\JwtClaimsListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The claim rules of docs/api-contracts/auth.md, as enforced by core's own firewall. */
final class JwtClaimsTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function valid(): array
    {
        return [
            'iss' => 'pulsetick-core',
            'aud' => 'pulsetick',
            'sub' => '0193a1b2-0000-7000-8000-000000000001',
            'jti' => '6f1c1b1e-0000-4000-8000-000000000001',
            'iat' => time(),
            'exp' => time() + 900,
        ];
    }

    public function testValidClaimsPass(): void
    {
        self::assertTrue(JwtClaimsListener::hasValidClaims(self::valid()));
    }

    public function testAudienceMayBeAnArrayContainingPulsetick(): void
    {
        self::assertTrue(JwtClaimsListener::hasValidClaims(['aud' => ['other', 'pulsetick']] + self::valid()));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalid(): iterable
    {
        yield 'wrong iss' => [['iss' => 'pulsetick']];
        yield 'wrong aud' => [['aud' => 'pulsetick-core']];
        yield 'aud array without pulsetick' => [['aud' => ['other']]];
        yield 'sub with colon' => [['sub' => 'a:b']];
        yield 'sub too long' => [['sub' => str_repeat('a', 65)]];
        yield 'sub empty' => [['sub' => '']];
        yield 'sub not a string' => [['sub' => 42]];
        yield 'jti empty' => [['jti' => '']];
        yield 'iat in the future' => [['iat' => time() + 120]];
        yield 'iat as string' => [['iat' => (string) time()]];
    }

    #[DataProvider('invalid')]
    public function testInvalidClaimsFail(array $override): void
    {
        self::assertFalse(JwtClaimsListener::hasValidClaims($override + self::valid()));
    }

    /** @return iterable<string, array{string}> */
    public static function missing(): iterable
    {
        foreach (['iss', 'aud', 'sub', 'jti', 'iat', 'exp'] as $claim) {
            yield $claim => [$claim];
        }
    }

    #[DataProvider('missing')]
    public function testEveryContractClaimIsRequired(string $claim): void
    {
        $claims = self::valid();
        unset($claims[$claim]);

        self::assertFalse(JwtClaimsListener::hasValidClaims($claims));
    }
}
