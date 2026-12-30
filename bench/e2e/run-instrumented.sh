#!/bin/sh
# Re-measures the overhead after Console, Messenger, Cache, Mailer, Twig and Security were added.
# Needs Redis from the devbox environment for E2. Do not run other CPU heavy work meanwhile.
# Results: bench/results/e2e/instrumented-<timestamp>/
# Variants next to the usual ones: DN is D with the six newer instrumentations switched off,
# DX is D plus an exporter whose message goes to an in-memory transport.
set -eu
HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../.." && pwd)"
OUT="$ROOT/bench/results/e2e/instrumented-$(date +%Y%m%d-%H%M%S)"
mkdir -p "$OUT"
export RECORDER_REDIS_DSN="${RECORDER_REDIS_DSN:-redis://127.0.0.1:36261?ttl=600&prefix=bench:&persistent=1}"
# No variant writes its messages to a database: the dispatch is measured, not the queue.
export MESSENGER_TRANSPORT_DSN="in-memory://"
{ date; uptime; git -C "$ROOT" rev-parse HEAD; } > "$OUT/setup.txt"
( cd "$ROOT/app" && symfony composer dump-autoload --classmap-authoritative -q )
# cache:warmup keeps an existing prod cache. A variant must not run a container from before the last code change.
rm -rf "$ROOT"/app/var/cache/prod*
"$HERE/run-matrix.sh" "$OUT" typical typical 10 "8:8" "A B C DN D DX E2 F A2"
"$HERE/run-matrix.sh" "$OUT" checkout checkout/3 10 "8:8" "A C DN D A2"
"$HERE/run-fixed.sh" "$OUT" fixed-typical 5 600 20 0 "A C D A2"
php -n "$HERE/summarize.php" "$OUT/results.jsonl" > "$OUT/summary.md"
{ echo "finished $(date)"; uptime; } >> "$OUT/setup.txt"
echo "Results: $OUT"
