import { useMutation } from '@tanstack/react-query';
import { useSyncExternalStore } from 'react';
import { login, logout, register } from '../api/auth';
import { clearSession, getAuthUserId, getSession, setSessionFromTokens, subscribeSession } from '../lib/authSession';

/** Logged-in userId (= token `sub`), or null. Re-renders on login / logout only. */
export function useAuthUserId(): string | null {
  return useSyncExternalStore(subscribeSession, getAuthUserId, getAuthUserId);
}

export function useLogin() {
  return useMutation({ mutationFn: login, onSuccess: setSessionFromTokens });
}

export function useRegister() {
  return useMutation({ mutationFn: register, onSuccess: setSessionFromTokens });
}

/** Local logout is immediate; the server-side revoke is best effort. */
export function logoutSession(): void {
  const session = getSession();
  clearSession();
  if (session) void logout(session.refreshToken).catch(() => undefined);
}
