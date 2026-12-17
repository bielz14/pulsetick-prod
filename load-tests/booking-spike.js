import http from 'k6/http';
import { check, sleep } from 'k6';

export const options = {
  stages: [
    { duration: '10s', target: 1000 },
    { duration: '30s', target: 5000 },
    { duration: '10s', target: 0 },
  ],
  thresholds: {
    http_req_duration: ['p(95)<150'],
    http_req_failed: ['rate<0.01'],
  },
};

export default function () {
  const seatId = 'seat-' + (Math.floor(Math.random() * 500) + 1);
  const payload = JSON.stringify({
    concertId: 'concert-2026-main',
    seatId: seatId,
    userId: 'user-' + __VU + '-' + __ITER,
  });
  const res = http.post('http://localhost/api/booking/reserve', payload, {
    headers: { 'Content-Type': 'application/json' },
  });
  check(res, {
    'valid status': (r) => r.status === 201 || r.status === 409 || r.status === 429,
  });
  sleep(0.1);
}
