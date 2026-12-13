#!/bin/sh
# Runs one pass of the matrix. Variants are interleaved and rotated per repetition, so drift hits all of them equally.
# Usage: run-matrix.sh OUTDIR PASSNAME "ROUTES" REPS "PHASES" ["VARIANTS"]
#   PHASES: space separated CONNECTIONS:SECONDS, e.g. "1:6 8:10"
set -eu
HERE="$(cd "$(dirname "$0")" && pwd)"
OUT="$1"; PASS="$2"; ROUTES="$3"; REPS="$4"; PHASES="$5"
VARIANTS="${6:-A B C D E F A2}"
mkdir -p "$OUT"
N=$(echo $VARIANTS | wc -w | tr -d ' ')
rep=1
while [ "$rep" -le "$REPS" ]; do
    i=0
    for _ in $VARIANTS; do
        # rotate the start by the repetition number
        idx=$(( (i + rep - 1) % N + 1 ))
        v=$(echo $VARIANTS | cut -d' ' -f"$idx")
        i=$((i + 1))
        "$HERE/stack.sh" start "$v"
        for route in $ROUTES; do
            wrk -t2 -c8 -d3s "http://127.0.0.1:${BENCH_PORT:-8780}/$route" >/dev/null 2>&1 || true
            for ph in $PHASES; do
                c="${ph%%:*}"; d="${ph##*:}"
                line="$("$HERE/wrk-run.sh" "$route" "$c" "$d")"
                printf '{"pass":"%s","route":"%s","variant":"%s","rep":%s,"connections":%s,"seconds":%s,"result":%s}\n' "$PASS" "$route" "$v" "$rep" "$c" "$d" "$line" >> "$OUT/results.jsonl"
            done
        done
        "$HERE/stack.sh" stop
    done
    rep=$((rep + 1))
done
