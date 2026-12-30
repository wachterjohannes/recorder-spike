#!/bin/sh
# Exporter demo: the prod setup of run-demo.sh, plus an OTLP exporter that sends every trace to Tempo.
# The export does not run in the request: Recorder dispatches a message, a Messenger worker exports.
# Needs the devbox environment (postgres, redis, tempo, tempo-grafana). Leaves the traces in Tempo, stack stopped.
# Usage: run-grafana.sh   then open the dashboard it prints
set -eu
PHP="${PHP:-/opt/homebrew/opt/php@8.4/bin/php}"
REDIS_CONTAINER="${REDIS_CONTAINER:-wachterjohannes-recorder-spike-redis-1}"
TEMPO_PORT="${TEMPO_PORT:-36262}"; GRAFANA_PORT="${GRAFANA_PORT:-36263}"
HERE="$(cd "$(dirname "$0")" && pwd)"; ROOT="$HERE/../.."; E2E="$ROOT/bench/e2e"; API=http://127.0.0.1:8474
PG_PROXY="postgresql://postgres@127.0.0.1:36271/recorder?serverVersion=17&charset=utf8"
WORKER=""
toxiproxy-server -host 127.0.0.1 -port 8474 >/dev/null 2>&1 & TOXI=$!
trap '[ -n "$WORKER" ] && kill $WORKER 2>/dev/null; kill $TOXI 2>/dev/null; "$E2E/stack.sh" stop; rm -rf "$ROOT/app/var/cache/prodE2" "$ROOT/app/var/cache/prod"' EXIT
i=0; until curl -s "$API/version" >/dev/null 2>&1; do i=$((i+1)); [ $i -gt 40 ] && exit 1; sleep 0.25; done
curl -sf -X POST "$API/proxies" -d '{"name":"pg","listen":"127.0.0.1:36271","upstream":"127.0.0.1:36260","enabled":true}' >/dev/null
curl -sf -X POST "$API/proxies/pg/toxics" -d '{"name":"l","type":"latency","stream":"downstream","attributes":{"latency":1}}' >/dev/null
cd "$ROOT/app"
docker exec "$REDIS_CONTAINER" sh -c "redis-cli --scan --pattern 'demo:*' | xargs -r redis-cli del" >/dev/null 2>&1 || true
export DATABASE_URL="postgresql://postgres@127.0.0.1:36260/recorder?serverVersion=17&charset=utf8"
export APP_ENV=prod
rm -rf "$ROOT/app/var/cache/prod"
$PHP bin/console doctrine:schema:drop --force --full-database -q
$PHP bin/console doctrine:schema:create -q
$PHP bin/console app:seed >/dev/null
export DATABASE_URL="$PG_PROXY"
export RECORDER_REDIS_DSN="redis://127.0.0.1:36261?ttl=3600&prefix=demo:&persistent=1"
export RECORDER_OTLP_DSN="otlp://127.0.0.1:$TEMPO_PORT"
export RECORDER_EXPORT_TRANSPORT="doctrine://default?queue_name=recorder_export"
rm -rf "$ROOT/app/var/cache/prodE2"
"$E2E/stack.sh" start E2
php -n -r '
$u = "http://127.0.0.1:8780";
foreach (array_merge(array_fill(0, 120, "/typical"), array_fill(0, 40, "/empty"), array_fill(0, 25, "/nplus1"), array_fill(0, 6, "/fail")) as $p) { $ids[] = $p; }
shuffle($ids);
foreach ($ids as $p) { @file_get_contents($u.$p); }
echo count($ids), " requests sent\n";'
QUEUED="$(RECORDER_VARIANT=E2 $PHP bin/console dbal:run-sql "SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'recorder_export'" 2>/dev/null | grep -Eo '[0-9]+' | tail -1 || true)"
echo "${QUEUED:-?} export messages waiting, none exported inside a request"
RECORDER_VARIANT=E2 $PHP bin/console messenger:consume recorder_export --limit="${QUEUED:-191}" --time-limit=60 -q & WORKER=$!
wait $WORKER || true; WORKER=""
echo "worker done"
echo "Dashboard: http://127.0.0.1:$GRAFANA_PORT/d/recorder/recorder"
