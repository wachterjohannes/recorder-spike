#!/bin/sh
# Peak memory per request from the in-app probe (memory_get_peak_usage at the very end of kernel.terminate).
# php-fpm's %M only counts in 2 MB steps. Usage: run-memory.sh OUTFILE
set -eu
HERE="$(cd "$(dirname "$0")" && pwd)"
RUN="$HERE/run"
OUT="$1"
: > "$OUT"
for v in A B C D E F; do
  for route in typical nplus1; do
    P="$RUN/probe-$v-$route.txt"; rm -f "$P"
    BENCH_PROBE="$P" "$HERE/stack.sh" start "$v"
    for i in 1 2 3; do curl -s -o /dev/null "http://127.0.0.1:8780/$route"; done
    rm -f "$P"
    n=0; while [ $n -lt 300 ]; do curl -s -o /dev/null "http://127.0.0.1:8780/$route"; n=$((n+1)); done
    "$HERE/stack.sh" stop
    php -n -r '$r=array_map(fn($l)=>(int)explode(" ",$l)[1], file($argv[1],FILE_IGNORE_NEW_LINES)); sort($r); $n=count($r);
      echo json_encode(["variant"=>$argv[2],"route"=>$argv[3],"requests"=>$n,"peak_bytes_median"=>$r[intdiv($n,2)],"peak_bytes_min"=>$r[0],"peak_bytes_max"=>$r[$n-1]]),"\n";' "$P" "$v" "$route" >> "$OUT"
  done
done
