#!/bin/sh
# Failure of the Redis store under load, with Toxiproxy between php-fpm and Redis.
# Expected (findings plan): responses unchanged, workers blocked at most the configured timeout (0.25 s),
# at most one log line a minute per worker. Usage: redis-faults.sh OUTDIR [SECONDS]
set -u
HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../.." && pwd)"
E2E="$ROOT/bench/e2e"
RUN="${BENCH_RUN_DIR:-$E2E/run}"
OUT="$1"; SECS="${2:-8}"
API=http://127.0.0.1:8474
PROXY_PORT=36270
mkdir -p "$OUT"
toxiproxy-server -host 127.0.0.1 -port 8474 >"$OUT/toxiproxy.log" 2>&1 &
TOXI=$!
trap 'kill $TOXI 2>/dev/null || true; "$E2E/stack.sh" stop; rm -rf "$ROOT/app/var/cache/prodE2"' EXIT
i=0; until curl -s "$API/version" >/dev/null 2>&1; do i=$((i+1)); [ $i -gt 40 ] && { echo 'toxiproxy did not start'; exit 1; }; sleep 0.25; done
i=0; until curl -sf -X POST "$API/proxies" -d "{\"name\":\"redis\",\"listen\":\"127.0.0.1:$PROXY_PORT\",\"upstream\":\"127.0.0.1:36261\",\"enabled\":true}" >/dev/null 2>&1; do i=$((i+1)); [ $i -gt 20 ] && { echo "cannot create proxy"; exit 1; }; sleep 0.5; done

# the DSN is read while the container is compiled, so the cached container of variant E must go
rm -rf "$ROOT/app/var/cache/prodE2"
export RECORDER_REDIS_DSN="redis://127.0.0.1:$PROXY_PORT?ttl=600&timeout=0.25&prefix=fault:&persistent=1"
run_case() {
    name="$1"
    rm -f "$(php -n -r 'echo sys_get_temp_dir();')"/recorder-gate-*
    "$E2E/stack.sh" start E2
    wrk -t2 -c8 -d2s "http://127.0.0.1:8780/typical" >/dev/null 2>&1 || true
    sleep 0.5
    : > "$RUN/fpm-error.log"
    case "$name" in
        latency_500ms) curl -s -X POST "$API/proxies/redis/toxics" -d '{"name":"l","type":"latency","stream":"downstream","attributes":{"latency":500}}' >/dev/null ;;
        timeout_blackhole) curl -s -X POST "$API/proxies/redis/toxics" -d '{"name":"t","type":"timeout","stream":"downstream","attributes":{"timeout":0}}' >/dev/null ;;
        reset_peer) curl -s -X POST "$API/proxies/redis/toxics" -d '{"name":"r","type":"reset_peer","stream":"downstream","attributes":{"timeout":0}}' >/dev/null ;;
        redis_down) curl -s -X POST "$API/proxies/redis" -d '{"enabled":false}' >/dev/null ;;
    esac
    line="$("$E2E/wrk-run.sh" typical 8 "$SECS")"
    logs=$(grep -c "Recorder failed" "$RUN/fpm-error.log" || true)
    grep "Recorder failed" "$RUN/fpm-error.log" | head -2 | cut -c1-300 > "$OUT/sample-log-$name.txt" || true
    printf '{"case":"%s","recorder_log_lines":%s,"result":%s}\n' "$name" "$logs" "$line" >> "$OUT/results.jsonl"
    # reset the proxy
    curl -s -X POST "$API/proxies/redis" -d '{"enabled":true}' >/dev/null || true
    for t in l t r; do curl -s -X DELETE "$API/proxies/redis/toxics/$t" >/dev/null || true; done
    "$E2E/stack.sh" stop
}
for c in normal latency_500ms timeout_blackhole reset_peer redis_down normal; do run_case "$c"; done
