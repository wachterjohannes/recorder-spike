#!/bin/sh
# Fixed arrival rate with k6. Usage: run-fixed.sh OUTDIR PASSNAME REPS RATE SECONDS MIX(0|1) ["VARIANTS"]
set -eu
HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../.." && pwd)"
RUN="${BENCH_RUN_DIR:-$HERE/run}"
PORT="${BENCH_PORT:-8780}"
OUT="$1"; PASS="$2"; REPS="$3"; RATE="$4"; SECS="$5"; MIX="$6"
VARIANTS="${7:-A B C D E F A2}"
mkdir -p "$OUT"
N=$(echo $VARIANTS | wc -w | tr -d ' ')
rep=1
while [ "$rep" -le "$REPS" ]; do
    i=0
    for _ in $VARIANTS; do
        idx=$(( (i + rep - 1) % N + 1 ))
        v=$(echo $VARIANTS | cut -d' ' -f"$idx")
        i=$((i + 1))
        "$HERE/stack.sh" start "$v"
        wrk -t2 -c8 -d3s "http://127.0.0.1:$PORT/typical" >/dev/null 2>&1 || true
        : > "$RUN/fpm-access.log"
        k6 run --quiet -e BASE="http://127.0.0.1:$PORT" -e RATE="$RATE" -e DURATION="${SECS}s" -e MIX="$MIX" \
            --summary-export="$RUN/k6.json" "$HERE/k6-fixed.js" >/dev/null 2>"$RUN/k6.err" || true
        sleep 0.3
        STATS="$(php -n "$HERE/fpmstats.php" "$RUN/fpm-access.log")"
        line="$(php -n "$HERE/k6parse.php" "$RUN/k6.json" "$STATS")"
        printf '{"pass":"%s","variant":"%s","rep":%s,"rate":%s,"seconds":%s,"mix":%s,"result":%s}\n' "$PASS" "$v" "$rep" "$RATE" "$SECS" "$MIX" "$line" >> "$OUT/results.jsonl"
        "$HERE/stack.sh" stop
    done
    rep=$((rep + 1))
done
