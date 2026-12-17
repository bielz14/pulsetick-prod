import axios from 'axios';
import { getValidAccessToken, refreshAccessToken } from '../lib/authSession';
import { authErrorCode } from './auth';

declare module 'axios' {
  interface InternalAxiosRequestConfig {
    /** Access token this request was sent with. */
    _authToken?: string;
    /** Already retried once after a token refresh. */
    _authRetried?: boolean;
  }
}

/**
 * Same-origin API client: nginx routes /api/booking/* and /api/* (vite proxies them in dev).
 * Every request carries `Authorization: Bearer <accessToken>` (auth.md §1).
 */
export const http = axios.create({
  baseURL: '/',
  timeout: 10_000,
  headers: { Accept: 'application/json' },
});

http.interceptors.request.use(async (config) => {
  // Refreshes proactively when the token is about to expire: saves a 401 round trip at peak.
  const token = await getValidAccessToken();
  if (token) {
    config.headers.set('Authorization', `Bearer ${token}`);
    config._authToken = token;
  }
  return config;
});

http.interceptors.response.use(undefined, async (error: unknown) => {
  if (!axios.isAxiosError(error) || !error.config || error.response?.status !== 401) throw error;
  const config = error.config;
  const code = authErrorCode(error);
  // token_expired: per auth.md refresh and retry once. token_invalid: e.g. key rotation —
  // a fresh token may pass; a second 401 is returned to the caller as is.
  if (config._authRetried || (code !== 'token_expired' && code !== 'token_invalid')) throw error;

  config._authRetried = true;
  // Single flight: all requests that expired together share one refresh.
  const token = await refreshAccessToken(config._authToken ?? null);
  config.headers.set('Authorization', `Bearer ${token}`);
  config._authToken = token;
  return http(config);
});

/** HTTP status of an axios error, if any. */
export function httpStatus(error: unknown): number | undefined {
  return axios.isAxiosError(error) ? error.response?.status : undefined;
}

/** `error` string of a JSON error body (booking-node: `{ error }`), if any. */
export function responseError(error: unknown): string | undefined {
  if (!axios.isAxiosError(error)) return undefined;
  const data: unknown = error.response?.data;
  if (typeof data !== 'object' || data === null || !('error' in data)) return undefined;
  return typeof data.error === 'string' ? data.error : undefined;
}
