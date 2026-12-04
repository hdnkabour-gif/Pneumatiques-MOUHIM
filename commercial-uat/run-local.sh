#!/usr/bin/env bash
set -euo pipefail
ROOT=$(cd .. && pwd)
export LD_LIBRARY_PATH="$ROOT/runtime/root/usr/lib/x86_64-linux-gnu"
PG="$ROOT/runtime/root/usr/lib/postgresql/18/bin"
RUN="$ROOT/runtime/uat-pneu-20261204"
mkdir -p "$RUN"
"$PG/initdb" -D "$RUN/pgdata" --no-locale -E UTF8 -A trust > "$RUN/init.log"
"$PG/pg_ctl" -D "$RUN/pgdata" -l "$RUN/pg.log" -o "-c listen_addresses=127.0.0.1 -c unix_socket_directories='' -p 55433" start
trap '"$PG/pg_ctl" -D "$RUN/pgdata" -m fast stop' EXIT
"$PG/createdb" -h127.0.0.1 -p55433 -Uagent uat_pneu_commercial
export APP_ENV=testing DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=55433 DB_DATABASE=uat_pneu_commercial DB_USERNAME=agent DB_PASSWORD='' DB_URL='' MAIL_MAILER=array QUEUE_CONNECTION=sync CACHE_STORE=array SESSION_DRIVER=array UAT_STORAGE_DIR="$RUN/files"
export APP_KEY="base64:$(openssl rand -base64 32)"
"$ROOT/runtime/root/usr/bin/php8.4" -c "$ROOT/runtime/php/php.ini" commercial-uat/financial.php
