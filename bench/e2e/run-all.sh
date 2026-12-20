#!/bin/sh
# Full E2E run. Do not run other CPU heavy work meanwhile. Results: bench/results/e2e/<timestamp>/
set -eu
HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../.." && pwd)"
OUT="$ROOT/bench/results/e2e/$(date +%Y%m%d-%H%M%S)"
mkdir -p "$OUT"
{
  date
  uname -srm
  sysctl -n machdep.cpu.brand_string
  sysctl -n hw.ncpu hw.memsize
  "${PHP:-/opt/homebrew/opt/php@8.4/bin/php}" -v | head -1
  nginx -v 2>&1
  wrk --version 2>&1 | head -1
  k6 version
  echo "pm=static, 8 workers. See stack.sh for the php.ini values."
} > "$OUT/environment.txt" 2>&1
# A prod deploy has an authoritative classmap. Without it every class costs about 4 us per request and inflates all deltas.
( cd "$ROOT/app" && symfony composer dump-autoload --classmap-authoritative -q )
# build every variant's cache once, outside the measurement
for v in A B C D E F; do
  RECORDER_VARIANT=$v APP_ENV=prod APP_DEBUG=0 php "$ROOT/app/bin/console" cache:warmup >/dev/null 2>&1 || true
done
"$HERE/run-matrix.sh" "$OUT" closed-typical typical 10 "1:6 8:8 32:8"
"$HERE/run-matrix.sh" "$OUT" closed-other "empty nplus1 heavy fail" 3 "8:8"
"$HERE/run-fixed.sh" "$OUT" fixed-typical 10 600 20 0
"$HERE/run-fixed.sh" "$OUT" fixed-mixed 5 600 20 1
php -n "$HERE/summarize.php" "$OUT/results.jsonl" > "$OUT/summary.md"
echo "finished $(date)" >> "$OUT/environment.txt"
