#!/bin/sh
# wrk-run.sh ROUTE CONNECTIONS SECONDS  -> one JSON line: rps, latency percentiles in ms, wrk errors, fpm cpu and memory
set -eu
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
RUN="${BENCH_RUN_DIR:-$ROOT/bench/e2e/run}"
PORT="${BENCH_PORT:-8780}"
ROUTE="$1"; C="$2"; D="$3"
T=2; [ "$C" -lt 2 ] && T=1
: > "$RUN/fpm-access.log"
wrk -t"$T" -c"$C" -d"${D}s" --latency "http://127.0.0.1:$PORT/$ROUTE" > "$RUN/wrk.raw" 2>&1 || true
sleep 0.3
STATS="$(php -n "$ROOT/bench/e2e/fpmstats.php" "$RUN/fpm-access.log")"
php -n "$ROOT/bench/e2e/wrkparse.php" "$RUN/wrk.raw" "$STATS"
