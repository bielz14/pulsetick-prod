// Access-token verification per docs/api-contracts/auth.md (§2–§4, §7). Copy of booking-node/src/auth/jwt.ts — keep in sync.
import { readFile } from 'node:fs/promises';
import { errors, importSPKI, jwtVerify, type CryptoKey } from 'jose';

/** Values fixed by docs/api-contracts/auth.md — change together with the contract. */
export const AUTH_CONTRACT = {
  algorithm: 'RS256',
  issuer: 'pulsetick-core',
  audience: 'pulsetick',
  clockToleranceSec: 30,
  requiredClaims: ['iss', 'aud', 'sub', 'iat', 'exp', 'jti'],
  /** Same rule as ID_PATTERN: sub becomes part of Redis keys. */
  subPattern: /^[A-Za-z0-9_-]{1,64}$/,
} as const;

export type AuthErrorCode = 'token_missing' | 'token_invalid' | 'token_expired';

export class AuthError extends Error {
  constructor(
    readonly code: AuthErrorCode,
    message: string,
  ) {
    super(message);
    this.name = 'AuthError';
  }
}

export interface PublicKeySource {
  /** PEM text (JWT_PUBLIC_KEY_PEM). Wins over the file when both are set. */
  pem?: string | undefined;
  /** Path to a PEM file (JWT_PUBLIC_KEY_FILE). */
  file?: string | undefined;
}

/**
 * Load the RS256 public key once at startup. On a cold `docker compose up` core-symfony
 * may create the file a few seconds after we start: retry for `waitMs`, then throw so the
 * process exits non-zero (restart policy retries). Never run without a key.
 */
export async function loadPublicKey(
  source: PublicKeySource,
  opts: { waitMs: number; onRetry?: (err: unknown) => void },
): Promise<CryptoKey> {
  if (source.pem) {
    // Env files often carry the PEM with literal "\n".
    return importSPKI(source.pem.replace(/\\n/g, '\n'), AUTH_CONTRACT.algorithm);
  }
  if (!source.file) {
    throw new Error('No JWT public key configured: set JWT_PUBLIC_KEY_FILE or JWT_PUBLIC_KEY_PEM');
  }
  const deadline = Date.now() + opts.waitMs;
  for (;;) {
    try {
      const pem = await readFile(source.file, 'utf8');
      return await importSPKI(pem, AUTH_CONTRACT.algorithm);
    } catch (err) {
      if (Date.now() >= deadline) {
        throw new Error(`Cannot load JWT public key from ${source.file}: ${(err as Error).message}`);
      }
      opts.onRetry?.(err);
      await new Promise((r) => setTimeout(r, 1000));
    }
  }
}

interface CachedToken {
  userId: string;
  /** exp in ms; the entry is ignored once it has passed. */
  expMs: number;
}

/**
 * Verifies access tokens and returns the userId (sub).
 *
 * Hot path: /queue-status is polled with the same token for its whole 15-minute life, so
 * successfully verified tokens are cached by their exact string until exp (FIFO-bounded).
 * Only fully verified tokens are cached, and a lookup needs the identical signed string,
 * so the cache cannot be used to forge anything. Access tokens are not revocable
 * (auth.md §4), so caching until exp changes no semantics.
 */
export class AccessTokenVerifier {
  private readonly cache = new Map<string, CachedToken>();

  constructor(
    private readonly key: CryptoKey,
    private readonly cacheSize = 50_000,
  ) {}

  /** Parse the Authorization header; throws AuthError. */
  async verifyAuthorizationHeader(header: string | undefined): Promise<string> {
    if (!header) throw new AuthError('token_missing', 'Authorization: Bearer token is required');
    const match = /^Bearer[ ]+([^\s]+)\s*$/i.exec(header);
    if (!match) throw new AuthError('token_missing', 'Authorization header must be "Bearer <token>"');
    return this.verify(match[1]!);
  }

  async verify(token: string): Promise<string> {
    const cached = this.cache.get(token);
    if (cached) {
      // Same tolerance as jwtVerify, so a cached token expires exactly when a fresh check would fail.
      if (Date.now() < cached.expMs + AUTH_CONTRACT.clockToleranceSec * 1000) return cached.userId;
      this.cache.delete(token);
      throw new AuthError('token_expired', 'Access token expired');
    }

    let payload;
    try {
      ({ payload } = await jwtVerify(token, this.key, {
        algorithms: [AUTH_CONTRACT.algorithm], // allow-list: never trust the token's alg
        issuer: AUTH_CONTRACT.issuer,
        audience: AUTH_CONTRACT.audience,
        clockTolerance: AUTH_CONTRACT.clockToleranceSec,
        requiredClaims: [...AUTH_CONTRACT.requiredClaims],
      }));
    } catch (err) {
      if (err instanceof errors.JWTExpired) throw new AuthError('token_expired', 'Access token expired');
      throw new AuthError('token_invalid', describe(err));
    }

    // jose checks exp/nbf but not "iat in the future" (auth.md §4.6).
    const nowSec = Date.now() / 1000;
    if (typeof payload.iat !== 'number' || payload.iat > nowSec + AUTH_CONTRACT.clockToleranceSec) {
      throw new AuthError('token_invalid', 'iat is in the future');
    }
    if (typeof payload.sub !== 'string' || !AUTH_CONTRACT.subPattern.test(payload.sub)) {
      throw new AuthError('token_invalid', 'sub is not a valid userId');
    }
    if (typeof payload.jti !== 'string' || payload.jti === '') {
      throw new AuthError('token_invalid', 'jti is missing');
    }

    this.remember(token, { userId: payload.sub, expMs: payload.exp! * 1000 });
    return payload.sub;
  }

  private remember(token: string, entry: CachedToken): void {
    if (this.cache.size >= this.cacheSize) {
      // Map keeps insertion order: drop the oldest entry.
      const oldest = this.cache.keys().next().value;
      if (oldest !== undefined) this.cache.delete(oldest);
    }
    this.cache.set(token, entry);
  }
}

/** Short reason for logs and error_description; never echoes the token. */
function describe(err: unknown): string {
  if (err instanceof errors.JWTClaimValidationFailed) return `claim "${err.claim}" check failed`;
  if (err instanceof errors.JOSEAlgNotAllowed) return 'algorithm not allowed';
  if (err instanceof errors.JWSSignatureVerificationFailed) return 'signature verification failed';
  if (err instanceof errors.JWSInvalid || err instanceof errors.JWTInvalid) return 'malformed token';
  return 'token verification failed';
}
