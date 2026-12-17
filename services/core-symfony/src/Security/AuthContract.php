<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Values of docs/api-contracts/auth.md — the source of truth that booking-node
 * and realtime-node verify access tokens against. Change both together.
 */
final class AuthContract
{
    public const ALGORITHM = 'RS256';
    public const ISSUER = 'pulsetick-core';
    public const AUDIENCE = 'pulsetick';

    /** Access token lifetime: exp - iat. */
    public const ACCESS_TOKEN_TTL_SECONDS = 900;
    /** Refresh token lifetime; every refresh rotates it (single use). */
    public const REFRESH_TOKEN_TTL_SECONDS = 1_209_600;
    /** Accepted clock difference when checking exp / iat. */
    public const CLOCK_SKEW_SECONDS = 30;

    /**
     * sub = userId. booking-node embeds it in Redis keys ("seat:{concert}:{seat}"
     * holds the userId, ":" separates key parts), so ':' and anything outside this
     * set is forbidden. A canonical UUID matches.
     */
    public const SUBJECT_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';

    /** Machine-readable "error" codes of 401/400/409/429 responses. */
    public const ERROR_TOKEN_MISSING = 'token_missing';
    public const ERROR_TOKEN_INVALID = 'token_invalid';
    public const ERROR_TOKEN_EXPIRED = 'token_expired';
    public const ERROR_INVALID_CREDENTIALS = 'invalid_credentials';
    public const ERROR_REFRESH_TOKEN_INVALID = 'refresh_token_invalid';
    public const ERROR_TOO_MANY_ATTEMPTS = 'too_many_attempts';
    public const ERROR_INVALID_REQUEST = 'invalid_request';
    public const ERROR_EMAIL_TAKEN = 'email_taken';

    public const REALM = 'pulsetick';

    private function __construct()
    {
    }
}
