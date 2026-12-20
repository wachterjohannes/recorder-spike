#!/bin/sh
# Prod demo: nginx + php-fpm, Postgres behind Toxiproxy (1 ms per round trip, like a database on another host),
# Recorder level minimal, Redis store. Sends mixed traffic. The agent then works through bin/recorder --dsn=redis://...
# Usage: run-demo.sh   (leaves the traces in Redis under the prefix demo:, stack stopped)
set -eu
PHP="${PHP:-/opt/homebrew/opt/php@8.4/bin/php}"
REDIS_CONTAINER="${REDIS_CONTAINER:-wachterjohannes-recorder-spike-redis-1}"
HERE="$(cd "$(dirname "$0")" && pwd)"; ROOT="$HERE/../.."; E2E="$ROOT/bench/e2e"; API=http://127.0.0.1:8474
PG_DIRECT=postgresql://postgres@127.0.0.1:36260/recorder?serverVersion=17\&charset=utf8
PG_PROXY="postgresql://postgres@127.0.0.1:36271/recorder?serverVersion=17&charset=utf8"
toxiproxy-server -host 127.0.0.1 -port 8474 >/dev/null 2>&1 & TOXI=$!
trap 'kill $TOXI 2>/dev/null; "$E2E/stack.sh" stop; rm -rf "$ROOT/app/var/cache/prodE2" "$ROOT/app/var/cache/prod"' EXIT
i=0; until curl -s "$API/version" >/dev/null 2>&1; do i=$((i+1)); [ $i -gt 40 ] && exit 1; sleep 0.25; done
curl -sf -X POST "$API/proxies" -d '{"name":"pg","listen":"127.0.0.1:36271","upstream":"127.0.0.1:36260","enabled":true}' >/dev/null
curl -sf -X POST "$API/proxies/pg/toxics" -d '{"name":"l","type":"latency","stream":"downstream","attributes":{"latency":1}}' >/dev/null
cd "$ROOT/app"
docker exec "$REDIS_CONTAINER" sh -c "redis-cli --scan --pattern 'demo:*' | xargs -r redis-cli del" >/dev/null 2>&1 || true
export DATABASE_URL="postgresql://postgres@127.0.0.1:36260/recorder?serverVersion=17&charset=utf8"
export APP_ENV=prod
# DoctrineBundle bakes the url into the compiled container, so the default cache must be rebuilt for this database.
rm -rf "$ROOT/app/var/cache/prod"
$PHP bin/console doctrine:schema:drop --force --full-database -q
$PHP bin/console doctrine:schema:create -q
$PHP bin/console app:seed >/dev/null
export DATABASE_URL="$PG_PROXY"
export RECORDER_REDIS_DSN="redis://127.0.0.1:36261?ttl=3600&prefix=demo:&persistent=1"
rm -rf "$ROOT/app/var/cache/prodE2"
"$E2E/stack.sh" start E2
php -n -r '
$u = "http://127.0.0.1:8780";
foreach (array_merge(array_fill(0, 120, "/typical"), array_fill(0, 40, "/empty"), array_fill(0, 25, "/nplus1"), array_fill(0, 6, "/fail")) as $p) { $ids[] = $p; }
shuffle($ids);
foreach ($ids as $p) { @file_get_contents($u.$p); }
echo count($ids), " requests sent\n";'
