#!/bin/sh
# Per-phase time inside php-fpm, from the in-app probe. Phases (microseconds since the first line of index.php):
# request = boot + container, response = routing + controller, terminate = response sent, end = terminate listeners incl. the Recorder flush.
# Usage: [PRELOAD=1] phases.sh OUTFILE ROUTE "VARIANTS" REPS
set -u
HERE="$(cd "$(dirname "$0")" && pwd)"; ROOT="$HERE/../.."; E2E="$ROOT/bench/e2e"; RUN="$E2E/run"
OUT="$1"; ROUTE="$2"; VARIANTS="$3"; REPS="$4"
: > "$OUT"
rm -rf "$ROOT"/app/var/cache/prod[A-F]
for v in $VARIANTS; do RECORDER_VARIANT=$v APP_ENV=prod APP_DEBUG=0 php "$ROOT/app/bin/console" cache:warmup >/dev/null 2>&1; done
r=1
while [ $r -le "$REPS" ]; do
  for v in $VARIANTS; do
    P="$RUN/phase-$v.txt"; rm -f "$P"
    BENCH_PRELOAD="${PRELOAD:-}" BENCH_PROBE="$P" "$E2E/stack.sh" start "$v"
    wrk -t1 -c1 -d3s "http://127.0.0.1:8780$ROUTE" >/dev/null 2>&1
    rm -f "$P"
    wrk -t1 -c1 -d6s "http://127.0.0.1:8780$ROUTE" >/dev/null 2>&1
    "$E2E/stack.sh" stop
    php -n -r '
      $rows = array_map(fn($l) => array_map("intval", array_slice(explode(" ", $l), 1)), file($argv[1], FILE_IGNORE_NEW_LINES));
      $med = function(array $c){ sort($c); return $c[intdiv(count($c),2)]; };
      $col = fn($i) => array_column($rows, $i);
      $req=$med($col(2)); $resp=$med($col(3)); $term=$med($col(4)); $end=$med($col(5));
      echo json_encode(["variant"=>$argv[2],"rep"=>(int)$argv[3],"requests"=>count($rows),"to_request_us"=>$req,"request_to_response_us"=>$resp-$req,"response_to_terminate_us"=>$term-$resp,"terminate_us"=>$end-$term,"total_us"=>$end]),"\n";' "$P" "$v" "$r" >> "$OUT"
  done
  r=$((r+1))
done
