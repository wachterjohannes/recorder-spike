#!/bin/sh
# Micro and component benchmarks. Raw results go to bench/results/micro/<timestamp>/.
# Usage: bench/run-micro.sh   (from anywhere)
set -eu

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

INI="$ROOT/bench/php.ini"
PHP="symfony php -n -c $INI"
STAMP="$(date +%Y%m%d-%H%M%S)"
OUT="$ROOT/bench/results/micro/$STAMP"
mkdir -p "$OUT"

{
    echo "date: $(date -u +%Y-%m-%dT%H:%M:%SZ) (local $(date))"
    echo "uname: $(uname -srm)"
    echo "cpu brand / ncpu / memsize:"
    sysctl -n machdep.cpu.brand_string hw.ncpu hw.memsize
    echo "git commit: $(git rev-parse HEAD) $(git status --porcelain | grep -q . && echo '(dirty)' || echo '(clean)')"
    echo "phpbench: $($PHP vendor/bin/phpbench --version)"
    echo
    echo "--- php -v ---"
    $PHP -v
    echo
    echo "--- php -m ---"
    $PHP -m
    echo
    echo "--- bench/php.ini ---"
    cat "$INI"
} > "$OUT/environment.txt" 2>&1

# phpbench needs an absolute path for the php binary of its subprocesses.
$PHP vendor/bin/phpbench run \
    --php-binary="$ROOT/bench/php-bench" \
    --report=micro \
    --output=csv \
    --dump-file="$OUT/phpbench.xml" \
    > "$OUT/phpbench.csv" 2> "$OUT/phpbench.stderr"

$PHP bench/summarize.php "$OUT/phpbench.xml" "$OUT"

$PHP bench/memory-per-span.php > "$OUT/memory-per-span.json"

cat "$OUT/summary.csv"
cat "$OUT/memory-per-span.json"
echo "Results: $OUT"
