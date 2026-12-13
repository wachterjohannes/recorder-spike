#!/bin/sh
# Repeats the "Toxiproxy adds 500 ms" case N times against one running stack. Prints rps per run and the gate state.
set -u
HERE="$(cd "$(dirname "$0")" && pwd)"; ROOT="$HERE/../.."; E2E="$ROOT/bench/e2e"; API=http://127.0.0.1:8474
N="${1:-6}"
toxiproxy-server -host 127.0.0.1 -port 8474 >/dev/null 2>&1 & TOXI=$!
trap 'kill $TOXI 2>/dev/null; "$E2E/stack.sh" stop; rm -rf "$ROOT/app/var/cache/prodE2"' EXIT
sleep 1.5
curl -s -X POST "$API/proxies" -d '{"name":"redis","listen":"127.0.0.1:36270","upstream":"127.0.0.1:36261","enabled":true}' >/dev/null
rm -rf "$ROOT/app/var/cache/prodE2"
export RECORDER_REDIS_DSN="redis://127.0.0.1:36270?ttl=600&timeout=0.25&prefix=fault:&persistent=1"
"$E2E/stack.sh" start E2
i=1
while [ $i -le "$N" ]; do
  rm -f "$(php -n -r 'echo sys_get_temp_dir();')"/recorder-gate-*
  curl -s -X DELETE "$API/proxies/redis/toxics/l" >/dev/null
  wrk -t2 -c8 -d2s "http://127.0.0.1:8780/typical" >/dev/null 2>&1
  curl -s -X POST "$API/proxies/redis/toxics" -d '{"name":"l","type":"latency","stream":"downstream","attributes":{"latency":500}}' >/dev/null
  echo "run $i: $("$E2E/wrk-run.sh" typical 8 6)" | cut -c1-200
  i=$((i+1))
done
