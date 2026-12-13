// Constant arrival rate: latency without the closed-loop error of ab and wrk.
// k6 run -e BASE=http://127.0.0.1:8780 -e RATE=400 -e DURATION=15s -e MIX=0 --summary-export=out.json k6-fixed.js
import http from 'k6/http';
import { check } from 'k6';

const base = __ENV.BASE || 'http://127.0.0.1:8780';
const mix = __ENV.MIX === '1';

export const options = {
  scenarios: {
    fixed: {
      executor: 'constant-arrival-rate',
      rate: parseInt(__ENV.RATE || '300'),
      timeUnit: '1s',
      duration: __ENV.DURATION || '15s',
      preAllocatedVUs: 64,
      maxVUs: 256,
    },
  },
  summaryTrendStats: ['min', 'med', 'p(90)', 'p(95)', 'p(99)', 'max', 'avg'],
  thresholds: {},
};

export default function () {
  let path = '/typical';
  if (mix) {
    const r = Math.random();
    path = r < 0.90 ? '/typical' : (r < 0.98 ? '/nplus1' : '/fail');
  }
  const res = http.get(base + path, { responseCallback: http.expectedStatuses(200, 500) });
  check(res, { ok: (r) => r.status === 200 || (path === '/fail' && r.status === 500) });
}
