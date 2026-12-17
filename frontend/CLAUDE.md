# Frontend (React + TypeScript)

## Stack & Commands
- React 18+, TypeScript, Vite, TanStack Query, Axios, Socket.io-client.
- Dev: npm run dev | Build: npm run build

## Development Rules
- Contract Typing: All interfaces in src/types/ must match backend DTOs and docs/api-contracts/events.json. Never use any.
- HallMap Performance: A hall can render 5000+ SVG seats. Wrap individual seats in React.memo and update only changed nodes via useSocket.ts.
- WaitingRoom Resilience: Handle WebSocket disconnects with exponential backoff and persist queue position tokens across page reloads.
