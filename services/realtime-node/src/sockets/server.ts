import type { Server as HttpServer } from 'node:http';
import { createAdapter } from '@socket.io/redis-adapter';
import type { Redis } from 'ioredis';
import { Server, type Socket } from 'socket.io';
import {
  type AckResponse,
  type ClientToServerEvents,
  type ServerToClientEvents,
  type SubscribeAckResponse,
  concertRoom,
  isValidConcertId,
} from '../contracts/realtime.js';
import { AuthError, type AccessTokenVerifier } from '../auth/jwt.js';
import type { Logger } from '../logger.js';
import { metrics } from '../metrics.js';
import type { HallSnapshotReader } from '../snapshot/hallSnapshot.js';

export type RealtimeServer = Server<ClientToServerEvents, ServerToClientEvents>;
type RealtimeSocket = Socket<ClientToServerEvents, ServerToClientEvents>;

export interface SocketServerOptions {
  path: string;
  corsOrigins: string[];
  maxRoomsPerSocket: number;
  pubClient: Redis;
  subClient: Redis;
  snapshots: HallSnapshotReader;
  tokens: AccessTokenVerifier;
  logger: Logger;
}

/**
 * Socket.io server, horizontally scalable via @socket.io/redis-adapter:
 * io.to(room).emit() on any instance reaches sockets connected to every instance.
 * No connection state is kept in our own memory — room membership lives in the adapter.
 */
export function createSocketServer(http: HttpServer, opts: SocketServerOptions): RealtimeServer {
  const io: RealtimeServer = new Server(http, {
    path: opts.path,
    serveClient: false,
    // WebSocket only: long-polling needs sticky sessions, which breaks stateless
    // round-robin behind nginx. Clients must connect with { transports: ['websocket'] }.
    transports: ['websocket'],
    // Clients only send tiny subscribe/unsubscribe messages.
    maxHttpBufferSize: 4 * 1024,
    cors: opts.corsOrigins.length > 0 ? { origin: opts.corsOrigins } : undefined,
    adapter: createAdapter(opts.pubClient, opts.subClient, { key: 'pulsetick:realtime' }),
  });

  // auth.md §1/§4/§7: io(url, { auth: { token } }); rejected handshakes see
  // connect_error.message = token_missing | token_invalid | token_expired.
  io.use((socket, next) => {
    const token: unknown = socket.handshake.auth?.token;
    if (typeof token !== 'string' || token === '') return next(new Error('token_missing'));
    opts.tokens.verify(token).then(
      (userId) => {
        socket.data.userId = userId;
        next();
      },
      (err: unknown) => next(new Error(err instanceof AuthError ? err.code : 'token_invalid')),
    );
  });

  io.on('connection', (socket: RealtimeSocket) => {
    // Optional subscription right in the handshake: io(url, { auth: { concertId } }).
    // It carries no snapshot — clients that need the current hall use concert:subscribe.
    const initial = socket.handshake.auth?.concertId ?? socket.handshake.query?.concertId;
    if (initial !== undefined) {
      const res = join(socket, initial, opts.maxRoomsPerSocket);
      if (!res.ok) opts.logger.debug({ sid: socket.id, error: res.error }, 'Handshake subscribe rejected');
    }

    socket.on('concert:subscribe', (concertId, ack) => {
      void subscribe(socket, concertId, opts).then((res) => {
        metrics.subscribes.inc({ result: res.ok ? 'ok' : res.error });
        if (typeof ack === 'function') ack(res);
      });
    });

    socket.on('concert:unsubscribe', (concertId, ack) => {
      let res: AckResponse = { ok: true };
      if (isValidConcertId(concertId)) void socket.leave(concertRoom(concertId));
      else res = { ok: false, error: 'invalid_concert_id' };
      if (typeof ack === 'function') ack(res);
    });
  });

  return io;
}

/**
 * Join first, read second: any change missing from the snapshot was written to Redis
 * after the read, hence published after the join — and reaches this socket as seats:update.
 */
async function subscribe(
  socket: RealtimeSocket,
  concertId: unknown,
  opts: SocketServerOptions,
): Promise<SubscribeAckResponse> {
  const joined = join(socket, concertId, opts.maxRoomsPerSocket);
  if (!joined.ok) return joined;
  const id = concertId as string;

  try {
    const seats = await opts.snapshots.read(id);
    return { ok: true, seats, ts: Date.now() };
  } catch (err) {
    opts.logger.warn({ err, concertId: id }, 'Hall snapshot unavailable');
    // Without a snapshot the client cannot render a correct hall: undo a fresh join so
    // the client's retry starts clean (a re-subscribe keeps its existing live stream).
    if (joined.fresh) void socket.leave(concertRoom(id));
    return { ok: false, error: 'snapshot_unavailable' };
  }
}

function join(
  socket: RealtimeSocket,
  concertId: unknown,
  maxRooms: number,
): { ok: true; fresh: boolean } | { ok: false; error: string } {
  if (!isValidConcertId(concertId)) return { ok: false, error: 'invalid_concert_id' };
  const room = concertRoom(concertId);
  if (socket.rooms.has(room)) return { ok: true, fresh: false };
  // socket.rooms always contains the socket's own id room.
  if (socket.rooms.size - 1 >= maxRooms) return { ok: false, error: 'too_many_subscriptions' };
  void socket.join(room);
  return { ok: true, fresh: true };
}
