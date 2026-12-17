import type { FastifyReply, FastifyRequest, onRequestAsyncHookHandler } from 'fastify';
import { AuthError, type AccessTokenVerifier } from './jwt.js';

declare module 'fastify' {
  interface FastifyRequest {
    /** Authenticated userId = access token `sub`. Set by requireAuth; the only source of userId. */
    userId: string;
  }
}

const MESSAGES = {
  token_missing: 'Authentication required',
  token_invalid: 'Access token is invalid',
  token_expired: 'Access token expired',
} as const;

/** 401 in the format of docs/api-contracts/auth.md §7, with an RFC 6750 challenge. */
function sendUnauthorized(reply: FastifyReply, err: AuthError): FastifyReply {
  const challenge =
    err.code === 'token_missing'
      ? 'Bearer realm="pulsetick"'
      : `Bearer realm="pulsetick", error="invalid_token", error_description="${err.message.replace(/["\\]/g, '')}"`;
  return reply
    .code(401)
    .header('www-authenticate', challenge)
    .header('cache-control', 'no-store')
    .send({ error: err.code, message: MESSAGES[err.code] });
}

/** onRequest hook for protected routes (runs before body parsing/validation): verifies the Bearer token and sets request.userId. */
export function requireAuth(verifier: AccessTokenVerifier): onRequestAsyncHookHandler {
  return async function (this: unknown, request: FastifyRequest, reply: FastifyReply) {
    try {
      request.userId = await verifier.verifyAuthorizationHeader(request.headers.authorization);
    } catch (err) {
      if (!(err instanceof AuthError)) throw err;
      request.log.debug({ code: err.code, reason: err.message }, 'Rejected access token');
      return sendUnauthorized(reply, err);
    }
  };
}
