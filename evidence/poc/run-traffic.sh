#!/bin/sh
# Starts the demo app in prod mode (no debug), sends mixed traffic, stops the server.
# Usage: evidence/poc/run-traffic.sh   (from the repo root, PHP via symfony php)
set -eu
cd "$(dirname "$0")/../../app"
rm -rf var/cache var/recorder
APP_ENV=prod symfony php bin/console app:seed
APP_ENV=prod APP_DEBUG=0 symfony php -S 127.0.0.1:8765 -t public >/dev/null 2>&1 &
PID=$!
trap 'kill $PID' EXIT
sleep 2
for i in $(seq 1 30); do curl -s -o /dev/null http://127.0.0.1:8765/empty; done
for i in $(seq 1 12); do curl -s -o /dev/null http://127.0.0.1:8765/nplus1; done
for i in 1 2 3; do curl -s -o /dev/null http://127.0.0.1:8765/fail; done
echo "traffic sent"
