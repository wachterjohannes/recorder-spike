#!/bin/sh
# Clients that hang up right after sending the request. Expected: every request that php-fpm served writes its trace exactly once.
# Usage: client-abort.sh OUTFILE
set -u
HERE="$(cd "$(dirname "$0")" && pwd)"; ROOT="$HERE/../.."; E2E="$ROOT/bench/e2e"
"$E2E/stack.sh" start D
: > "$E2E/run/fpm-access.log"
rm -f "$ROOT"/app/var/recorder-bench/*.ndjson
n=0
while [ $n -lt 300 ]; do
  curl -s -o /dev/null --max-time 0.004 http://127.0.0.1:8780/typical >/dev/null 2>&1 &
  n=$((n+1))
  [ $((n % 20)) -eq 0 ] && wait
done
wait
sleep 1.5
served=$(wc -l < "$E2E/run/fpm-access.log" | tr -d ' ')
traces=$(cat "$ROOT"/app/var/recorder-bench/*.ndjson | grep -c . )
ids=$(php -n -r 'foreach(file($argv[1]) as $l){$j=json_decode($l,true); if(isset($j["traceId"])) echo $j["traceId"],"\n";}' "$ROOT"/app/var/recorder-bench/traces-*.ndjson | sort | uniq -d | wc -l | tr -d ' ')
printf '{"clients":300,"fpm_requests_served":%s,"traces_written":%s,"duplicate_trace_ids":%s}\n' "$served" "$traces" "$ids" | tee "$1"
"$E2E/stack.sh" stop
