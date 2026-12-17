# PulseTick Authentication Contract

**Source of truth** for every service that issues or checks access tokens.
`core-symfony` is the only issuer. `booking-node` and `realtime-node` verify tokens
**locally with the public key** — they never call core to validate a token
(root `CLAUDE.md`: no synchronous calls between services on the booking hot path).

Values below are mirrored in code by `services/core-symfony/src/Security/AuthContract.php`;
change both together.

---

## 1. Transport

| Channel | How the access token is sent |
|---|---|
| HTTP (all services) | `Authorization: Bearer <accessToken>` — the only accepted place. No cookies, no query string. |
| WebSocket (realtime-node, Socket.io) | Browsers cannot set headers on a WebSocket: the client passes the same access token in the handshake, `io(url, { auth: { token: accessToken } })`, and the server verifies it exactly as in §4. |

---

## 2. Access token (JWT, JWS compact)

### Header

| Field | Value |
|---|---|
| `alg` | `RS256` (RSASSA-PKCS1-v1_5 + SHA-256, RSA 2048-bit key). **The only accepted value.** |
| `typ` | `JWT` |
| `kid` | RFC 7638 JWK thumbprint (SHA-256, base64url) of the signing public key. Lets verifiers pick the right key during a key rotation. |

### Claims — exactly these six, nothing else

| Claim | Type | Value / format |
|---|---|---|
| `iss` | string | `"pulsetick-core"` |
| `aud` | string | `"pulsetick"`. Verifiers must also accept an array that contains `"pulsetick"` (RFC 7519). |
| `sub` | string | **userId.** Matches `^[A-Za-z0-9_-]{1,64}$` (no `:` — booking-node puts userId into Redis keys). Currently always a canonical lowercase UUID (v7), e.g. `0193a1b2-7c3d-7e4f-8a9b-0c1d2e3f4a5b`. This is the `userId` of every RabbitMQ event (`docs/api-contracts/events.json`) and Redis key. |
| `iat` | integer | Issued at, Unix seconds (NumericDate, never fractional). |
| `exp` | integer | Expiry, Unix seconds. Always `iat + 900` (15 minutes). |
| `jti` | string | Unique token id, UUID v4. Different for every issued token. |

No roles, no e-mail, no other PII are carried. Example payload:

```json
{
  "iss": "pulsetick-core",
  "aud": "pulsetick",
  "sub": "0193a1b2-7c3d-7e4f-8a9b-0c1d2e3f4a5b",
  "jti": "6f1c1b1e-3d2a-4c5b-9e8f-7a6b5c4d3e2f",
  "iat": 1795506000,
  "exp": 1795506900
}
```

Example header: `{"typ":"JWT","alg":"RS256","kid":"ji54f0fPsFXFwc3pVG2-U2cBeogit1aQPdB11oXT4rs"}`
(the `kid` of the current dev key; it changes with the key).

---

## 3. Public key

| | |
|---|---|
| Format | PEM, `-----BEGIN PUBLIC KEY-----` (SPKI), RSA 2048. |
| Location in the repo (dev) | `services/core-symfony/config/jwt/public/public.pem` — git-ignored, created by core-symfony on its first start (`lexik:jwt:generate-keypair --skip-if-exists`). The private key `config/jwt/private.pem` (encrypted with `JWT_PASSPHRASE`) never leaves core-symfony; only the `public/` directory is shared. |
| docker-compose | `services/core-symfony/config/jwt/public/` is mounted **read-only** into booking-node and realtime-node at `/run/secrets/pulsetick-jwt/`. |
| Env for verifiers | `JWT_PUBLIC_KEY_FILE` — path to the PEM file (compose sets `/run/secrets/pulsetick-jwt/public.pem`). Outside compose (k8s secret, CI) a service may instead accept the PEM text in `JWT_PUBLIC_KEY_PEM`; if both are set, `JWT_PUBLIC_KEY_PEM` wins. |

Verifiers load the key **once at startup** (not per request). On a cold `docker compose up`
the file can appear a few seconds after the node services start: retry loading for a short
while, then fail fast (exit non-zero, restart policy retries) — never run without a key and
never accept unverified tokens.

**Rotation (future):** a new key gets a new `kid`. Verifiers that keep a `kid → key` map can
accept old and new keys side by side for 15 minutes (one access-token lifetime).

---

## 4. Verification — mandatory for every service

Reject the request with **401** (§7) unless **all** hold:

1. The header is `Authorization: Bearer <token>` (or Socket.io `auth.token`); otherwise `token_missing`.
2. `alg` is exactly `RS256`. Configure the library with an allow-list `["RS256"]` — never
   derive the algorithm from the token (`none` / `HS256` with the public key as secret are attacks).
3. The RS256 signature verifies with the public key (§3).
4. `iss === "pulsetick-core"`.
5. `aud === "pulsetick"` (or an array containing it).
6. `exp` is in the future and `iat` is not in the future, with at most **30 s** clock tolerance.
   Expired → `token_expired`; everything else in this list → `token_invalid`.
7. `sub` is a string matching `^[A-Za-z0-9_-]{1,64}$`.
8. `jti` is a non-empty string.

Then use `sub` as the userId. **Never** take a userId from the request body, query string or
socket payload when a token is present — that would let a client act as someone else.

Access tokens are **not revocable**: logout only invalidates the refresh token, so an access
token stays valid until its `exp` (≤ 15 min). Services must not call core to check revocation.

Reference implementation (Node, [`jose`](https://github.com/panva/jose)):

```ts
import { importSPKI, jwtVerify, errors } from 'jose';

const key = await importSPKI(publicKeyPem, 'RS256'); // once, at startup
const SUB = /^[A-Za-z0-9_-]{1,64}$/;

export async function verifyAccessToken(token: string): Promise<string /* userId */> {
  const { payload } = await jwtVerify(token, key, {
    algorithms: ['RS256'],
    issuer: 'pulsetick-core',
    audience: 'pulsetick',
    clockTolerance: 30,
    requiredClaims: ['iss', 'aud', 'sub', 'iat', 'exp', 'jti'],
  });
  if (typeof payload.sub !== 'string' || !SUB.test(payload.sub)) throw new errors.JWTClaimValidationFailed('sub', payload, 'sub', 'check_failed');
  if (typeof payload.jti !== 'string' || payload.jti === '') throw new errors.JWTClaimValidationFailed('jti', payload, 'jti', 'check_failed');
  return payload.sub;
}
// errors.JWTExpired -> "token_expired"; any other error -> "token_invalid".
```

---

## 5. Refresh token

| | |
|---|---|
| Format | Opaque random string, 128 lowercase hex characters. Not a JWT — only core can check it. |
| Lifetime | 14 days (`refreshTokenExpiresAt` in the response). |
| Rotation | **Single use.** Every successful refresh deletes the presented token and returns a new one; reusing a spent token → 401 `refresh_token_invalid`. Clients must store the new token every time. |
| Storage (core) | PostgreSQL `refresh_tokens`; expired rows are purged by the maintenance schedule. |

---

## 6. Endpoints (core-symfony, nginx `/api/*`)

All bodies are JSON (`Content-Type: application/json`). All four endpoints are public (no access token).

### Token response — `register` (201), `login` (200), `refresh` (200)

```json
{
  "tokenType": "Bearer",
  "accessToken": "<JWT>",
  "expiresIn": 900,
  "refreshToken": "<128 hex chars>",
  "refreshTokenExpiresAt": "2026-12-03T07:34:29.000+00:00",
  "userId": "0193a1b2-7c3d-7e4f-8a9b-0c1d2e3f4a5b"
}
```
`expiresIn` is in seconds; `refreshTokenExpiresAt` is "iso8601 with offset" (`events.json` formats); `userId` equals the access token's `sub`.

| Endpoint | Request body | Success | Errors |
|---|---|---|---|
| `POST /api/auth/register` | `{"email": string, "password": string}` — e-mail ≤ 180 chars (stored trimmed, lower-cased, unique); password 8–4096 chars | `201` token response | `400 invalid_request`, `409 email_taken` |
| `POST /api/auth/login` | `{"email": string, "password": string}` | `200` token response | `400 invalid_request` (not JSON), `401 invalid_credentials`, `429 too_many_attempts` (5 failures per e-mail+IP per minute; `Retry-After: 60`) |
| `POST /api/auth/refresh` | `{"refreshToken": string}` | `200` token response (new refresh token) | `401 refresh_token_invalid` |
| `POST /api/auth/logout` | `{"refreshToken": string}` | `204`, no body — also for an unknown or already used token | `400 invalid_request` |

---

## 7. Error format

Every auth error, in core and in the services verifying tokens:

```json
{ "error": "<code>", "message": "<human-readable text, may change>" }
```

Clients branch on `error` only. 401 responses carry an RFC 6750 challenge:

| Status | `error` | `WWW-Authenticate` | When |
|---|---|---|---|
| 401 | `token_missing` | `Bearer realm="pulsetick"` | No `Authorization: Bearer` header |
| 401 | `token_invalid` | `Bearer realm="pulsetick", error="invalid_token", error_description="…"` | Malformed, wrong `alg`, bad signature, wrong `iss`/`aud`, bad `sub`/`jti`, `iat` in the future |
| 401 | `token_expired` | `Bearer realm="pulsetick", error="invalid_token", error_description="…"` | `exp` passed → client should refresh and retry once |
| 401 | `invalid_credentials` | `Bearer realm="pulsetick"` | Login: unknown e-mail or wrong password (indistinguishable on purpose) |
| 401 | `refresh_token_invalid` | `Bearer realm="pulsetick"` | Refresh token missing, unknown, already used or expired → client must log in again |
| 429 | `too_many_attempts` | — (`Retry-After: 60`) | Login throttled |
| 400 | `invalid_request` | — | Malformed body / missing field |
| 409 | `email_taken` | — | Register with an existing e-mail |

Socket.io (realtime-node): reject the handshake with `next(new Error('<code>'))` using the same codes
(`token_missing` / `token_invalid` / `token_expired`); the client sees it as `connect_error.message`.
