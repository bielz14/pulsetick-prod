<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Gesdinet\JWTRefreshTokenBundle\Entity\RefreshToken as BaseRefreshToken;

/**
 * Opaque refresh token (gesdinet/jwt-refresh-token-bundle), single use:
 * every POST /api/auth/refresh deletes it and issues a new one (rotation).
 *
 * Columns come from the bundle's mapped superclass:
 *   refresh_token  random 128 hex chars, unique
 *   username       user identifier = users.id (UUID string)
 *   valid          expiry
 */
#[ORM\Entity]
#[ORM\Table(name: 'refresh_tokens')]
#[ORM\Index(name: 'idx_refresh_tokens_valid', columns: ['valid'])]
#[ORM\Index(name: 'idx_refresh_tokens_username', columns: ['username'])]
class RefreshToken extends BaseRefreshToken
{
}
