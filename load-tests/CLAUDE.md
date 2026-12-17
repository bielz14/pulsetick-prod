# Load Tests (k6)

## Usage
- Flash-sale spike simulation (5000+ concurrent virtual users).
- Run: k6 run load-tests/booking-spike.js

## Testing Rules
- Simulate high contention (race conditions) on popular seats.
- Assert valid business status codes: 201 (reserved), 409 (already taken), 429 (queued).
- Enforce thresholds: p(95) < 150ms and 0% 5xx errors.
