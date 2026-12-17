/**
 * core-symfony auth DTOs (nginx: /api/auth/* -> core-symfony).
 * Mirror of docs/api-contracts/auth.md — keep in sync on any change.
 *
 * Send the access token as `Authorization: Bearer <accessToken>` to every API
 * (core and booking-node) and as Socket.io `auth: { token }` to realtime-node.
 */
import type { IsoDateTime } from './events';

/** POST /api/auth/register */
export interface RegisterRequest {
  /** ≤ 180 chars; stored trimmed and lower-cased, unique. */
  email: string;
  /** 8–4096 chars. */
  password: string;
}

/** POST /api/auth/login */
export interface LoginRequest {
  email: string;
  password: string;
}

/** POST /api/auth/refresh — single use: the response carries a NEW refresh token. */
export interface RefreshRequest {
  refreshToken: string;
}

/** POST /api/auth/logout -> 204 No Content (also for an unknown / used token). */
export interface LogoutRequest {
  refreshToken: string;
}

/** 201 (register) / 200 (login, refresh). */
export interface AuthTokensResponse {
  tokenType: 'Bearer';
  /** RS256 JWT, valid `expiresIn` seconds. */
  accessToken: string;
  /** Seconds; always 900 (15 min). */
  expiresIn: number;
  /** Opaque, 128 hex chars, single use — replace the stored one after every refresh. */
  refreshToken: string;
  refreshTokenExpiresAt: IsoDateTime;
  /** = access token `sub`; the userId used by booking-node and in all events. */
  userId: string;
}

/** Machine-readable `error` of auth failures (401 / 400 / 409 / 429). */
export type AuthErrorCode =
  | 'token_missing'
  | 'token_invalid'
  /** Refresh the access token and retry the request once. */
  | 'token_expired'
  | 'invalid_credentials'
  /** Refresh token unusable: log in again. */
  | 'refresh_token_invalid'
  /** Login throttled; see the Retry-After header. */
  | 'too_many_attempts'
  | 'invalid_request'
  | 'email_taken';

export interface AuthErrorResponse {
  error: AuthErrorCode;
  /** Human-readable; may change — branch on `error`. */
  message: string;
}

/** Decoded access-token payload (the frontend may read it; only servers verify it). */
export interface AccessTokenClaims {
  iss: 'pulsetick-core';
  aud: 'pulsetick' | string[];
  /** userId, matches ID_PATTERN (./booking). */
  sub: string;
  /** Unix seconds. */
  iat: number;
  /** Unix seconds; iat + 900. */
  exp: number;
  jti: string;
}
