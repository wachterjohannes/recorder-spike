#!/bin/sh
# nginx + php-fpm (pm=static, 8 workers) for the demo app. PHP runs with bench/php.ini, without Xdebug.
# Usage: stack.sh start VARIANT | stop
# Variants: A bundle not installed, A2 same as A (A/A test), B disabled, C minimal and keeps nothing,
#           D minimal to files, E minimal to Redis, F full to files.
set -eu
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
RUN="${BENCH_RUN_DIR:-$ROOT/bench/e2e/run}"
FPM="${PHP_FPM:-/opt/homebrew/opt/php@8.4/sbin/php-fpm}"
PORT="${BENCH_PORT:-8780}"
WORKERS="${BENCH_WORKERS:-8}"
DBLINE=""
[ -n "${DATABASE_URL:-}" ] && DBLINE="env[DATABASE_URL] = \"$DATABASE_URL\""
REDIS_DSN="${RECORDER_REDIS_DSN:-redis://127.0.0.1:36261?ttl=600&prefix=bench:}"

stop() {
    for name in nginx fpm; do
        pid="$(cat "$RUN/$name.pid" 2>/dev/null || true)"
        [ -n "$pid" ] && kill "$pid" 2>/dev/null || true
    done
    for i in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15; do
        alive=0
        for name in nginx fpm; do
            pid="$(cat "$RUN/$name.pid" 2>/dev/null || true)"
            if [ -n "$pid" ] && kill -0 "$pid" 2>/dev/null; then alive=1; fi
        done
        [ "$alive" = 0 ] && break
        sleep 0.3
    done
    rm -f "$RUN/nginx.pid" "$RUN/fpm.pid" "$RUN/fpm.sock" "$RUN/stub.sock"
}

start() {
    variant="$1"
    mkdir -p "$RUN"
    stop
    rm -rf "$ROOT/app/var/recorder-bench"
    VARIANT="$variant"
    [ "$variant" = "A2" ] && VARIANT="A"
    cat > "$RUN/fpm.conf" <<CONF
[global]
pid = $RUN/fpm.pid
error_log = $RUN/fpm-error.log
daemonize = yes
[www]
listen = $RUN/fpm.sock
pm = static
pm.max_children = $WORKERS
clear_env = no
catch_workers_output = yes
request_terminate_timeout = 0
access.log = $RUN/fpm-access.log
access.format = "%{milli}d %C %M %s"
env[APP_ENV] = prod
env[APP_DEBUG] = 0
env[RECORDER_VARIANT] = $VARIANT
env[STUB_URL] = "http://stub.local/"
env[STUB_SOCKET] = "$RUN/stub.sock"
env[BENCH_PROBE] = "${BENCH_PROBE:--}"
env[RECORDER_REDIS_DSN] = "$REDIS_DSN"
$DBLINE
CONF
    cat > "$RUN/nginx.conf" <<CONF
worker_processes 2;
pid $RUN/nginx.pid;
error_log $RUN/nginx-error.log warn;
daemon on;
events { worker_connections 1024; }
http {
    access_log off;
    client_body_temp_path $RUN/tmp-body;
    proxy_temp_path $RUN/tmp-proxy;
    fastcgi_temp_path $RUN/tmp-fcgi;
    uwsgi_temp_path $RUN/tmp-uwsgi;
    scgi_temp_path $RUN/tmp-scgi;
    keepalive_timeout 65;
    # Stub upstream for /typical: static JSON, served by nginx so it never becomes the bottleneck.
    server {
        listen unix:$RUN/stub.sock;
        default_type application/json;
        location / { return 200 '{"ok":true,"items":[1,2,3]}'; }
    }
    server {
        listen 127.0.0.1:$PORT;
        root $ROOT/app/public;
        location / { try_files \$uri /index.php\$is_args\$args; }
        location ~ ^/index\.php(/|\$) {
            fastcgi_pass unix:$RUN/fpm.sock;
            include /opt/homebrew/etc/nginx/fastcgi_params;
            fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
            fastcgi_param DOCUMENT_ROOT \$realpath_root;
            fastcgi_read_timeout 60s;
        }
    }
}
CONF
    # compile the container for this variant before the clock starts
    ( cd "$ROOT/app" && RECORDER_VARIANT="$VARIANT" APP_ENV=prod APP_DEBUG=0 \
        php -n -c "$ROOT/bench/php.ini" bin/console cache:warmup >/dev/null 2>&1 )
    : > "$RUN/fpm-access.log"
    INI="$ROOT/bench/php.ini"
    if [ -n "${BENCH_PRELOAD:-}" ]; then
        # Symfony's preload file of this variant's container, as config/preload.php would load it
        INI="$RUN/php-preload.ini"
        { cat "$ROOT/bench/php.ini"; echo "opcache.preload=$ROOT/app/var/cache/prod$VARIANT/App_KernelProdContainer$VARIANT.preload.php"; } > "$INI"
    fi
    "$FPM" -n -c "$INI" -y "$RUN/fpm.conf"
    nginx -c "$RUN/nginx.conf" -p "$RUN"
    for i in $(seq 1 30); do
        curl -s -o /dev/null "http://127.0.0.1:$PORT/empty" && break
        sleep 0.2
    done
}

case "${1:-}" in
    start) start "${2:?variant}" ;;
    stop) stop ;;
    *) echo "usage: stack.sh start VARIANT | stop" >&2; exit 2 ;;
esac
