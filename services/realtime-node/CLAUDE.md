# Realtime Service (Node.js + Socket.io)

## Stack & Commands
- Node.js 20+, TypeScript, Socket.io, @socket.io/redis-adapter, amqplib.
- Dev: npm run dev

## High-Load Rules
- Stateless Architecture: Never store connection state in local memory. Use @socket.io/redis-adapter for horizontal scaling.
- Event Rooms: Join clients strictly to event rooms (socket.join('event:' + eventId)).
- Event Batching: Buffer rapid seat updates (every 50-100ms) and emit in batches.
- Acknowledgments: Call channel.ack(msg) only after Socket.io adapter emission succeeds.
