import axios from 'axios';
import type { AuthErrorCode, AuthTokensResponse, LoginRequest, RegisterRequest } from '../types';

/**
 * core-symfony auth endpoints (docs/api-contracts/auth.md §6). All four are public.
 *
 * Separate axios instance on purpose: the main `http` client attaches tokens and
 * refreshes on 401 — running the refresh call through it would recurse.
 */
const authHttp = axios.create({
  baseURL: '/',
  timeout: 10_000,
  headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
});

export async function login(body: LoginRequest): Promise<AuthTokensResponse> {
  const { data } = await authHttp.post<AuthTokensResponse>('/api/auth/login', body);
  return data;
}

export async function register(body: RegisterRequest): Promise<AuthTokensResponse> {
  const { data } = await authHttp.post<AuthTokensResponse>('/api/auth/register', body);
  return data;
}

/** Single use: the response carries a NEW refresh token that replaces the old one. */
export async function refreshTokens(refreshToken: string): Promise<AuthTokensResponse> {
  const { data } = await authHttp.post<AuthTokensResponse>('/api/auth/refresh', { refreshToken });
  return data;
}

/** 204 also for an unknown / already used token. */
export async function logout(refreshToken: string): Promise<void> {
  await authHttp.post('/api/auth/logout', { refreshToken });
}

// `satisfies Record<AuthErrorCode, true>` fails to compile if a code is added to the type but not here.
const AUTH_ERROR_CODES = {
  token_missing: true,
  token_invalid: true,
  token_expired: true,
  invalid_credentials: true,
  refresh_token_invalid: true,
  too_many_attempts: true,
  invalid_request: true,
  email_taken: true,
} as const satisfies Record<AuthErrorCode, true>;

function isAuthErrorCode(value: unknown): value is AuthErrorCode {
  return typeof value === 'string' && Object.hasOwn(AUTH_ERROR_CODES, value);
}

/** `error` field of an auth.md §7 error body, if the error is one. */
export function authErrorCode(error: unknown): AuthErrorCode | undefined {
  if (!axios.isAxiosError(error)) return undefined;
  const data: unknown = error.response?.data;
  if (typeof data !== 'object' || data === null || !('error' in data)) return undefined;
  return isAuthErrorCode(data.error) ? data.error : undefined;
}

/** Retry-After (seconds) of a 429 too_many_attempts response. */
export function retryAfterSec(error: unknown): number | undefined {
  if (!axios.isAxiosError(error)) return undefined;
  const raw: unknown = error.response?.headers['retry-after'];
  const sec = typeof raw === 'string' ? Number.parseInt(raw, 10) : NaN;
  return Number.isFinite(sec) && sec > 0 ? sec : undefined;
}
