#!/usr/bin/env bash
# Build-time checks for the production image, run as root by the Dockerfile's final stage (the
# app's own commands run as www-data through setpriv). Any failure fails the image build. Leaves no
# state behind: caches, logs, pids and sockets created here are removed at the end.
set -euo pipefail
cd /app

as_app() { setpriv --reuid=www-data --regid=www-data --init-groups "$@"; }
fail() { echo "build-checks: FAILED: $*" >&2; exit 1; }
step() { echo "build-checks: $*"; }

# Dummy environment: no database, Redis or Reverb is reachable during the build, and nothing
# below may need one.
smoke_env=(
  PATH="$PATH" HOME=/tmp
  APP_ENV=production APP_DEBUG=false APP_URL=http://localhost
  APP_KEY="base64:$(head -c 32 /dev/urandom | base64)"
  LOG_CHANNEL=stderr
  DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=1 DB_DATABASE=smoke DB_USERNAME=smoke DB_PASSWORD=smoke
  REDIS_HOST=127.0.0.1 REDIS_PORT=1
  CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync BROADCAST_CONNECTION=null
  PASSPORT_PRIVATE_KEY='-----BEGIN PRIVATE KEY-----\nsmoke\n-----END PRIVATE KEY-----'
  PASSPORT_PUBLIC_KEY='-----BEGIN PUBLIC KEY-----\nsmoke\n-----END PUBLIC KEY-----'
  PHP_FPM_PM_MAX_CHILDREN=2 PHP_FPM_PM_START_SERVERS=1 PHP_FPM_PM_MIN_SPARE_SERVERS=1
  PHP_FPM_PM_MAX_SPARE_SERVERS=1 PHP_FPM_PM_MAX_REQUESTS=50
)

step "PHP extensions"
modules="$(php -m)"
for ext in bcmath ctype curl dom ev fileinfo gd iconv intl mbstring openssl pcntl pdo_pgsql posix \
  session sodium tokenizer xmlreader zip zlib 'Zend OPcache'; do
  grep -qxF "$ext" <<<"$modules" || fail "missing PHP extension: $ext"
done
if ldd "$(php-config --extension-dir)"/*.so | grep 'not found'; then
  fail "a PHP extension misses a shared library"
fi
php -r 'foreach (["imagecreatefromjpeg", "imagecreatefromwebp", "imagettfbbox"] as $f) { if (! function_exists($f)) { fwrite(STDERR, "gd lacks $f\n"); exit(1); } }' \
  || fail "gd is built without jpeg/webp/freetype"

step "ReactPHP event loop (Reverb): ext-ev, not stream_select"
loop="$(as_app php -r 'require "vendor/autoload.php"; echo get_class(React\EventLoop\Loop::get());')"
[ "$loop" = 'React\EventLoop\ExtEvLoop' ] || fail "Reverb would run on $loop (limited to 1024 descriptors)"

step "php.ini"
ini="$(php -r 'echo ini_get("memory_limit"), " ", ini_get("upload_max_filesize"), " ", ini_get("post_max_size"), " ", (int) ini_get("expose_php"), " ", ini_get("opcache.validate_timestamps");')"
[ "$ini" = "256M 100M 110M 0 0" ] || fail "unexpected php.ini values: $ini"

step "nginx -t"
# `user` only so that nginx, started as root here, gives its temp paths to www-data.
nginx -t -e stderr -g 'user www-data;'
# The test leaves an empty, root-owned pid file behind; nginx (www-data) must be able to write it.
rm -f /run/bafo/nginx.pid

step "php-fpm -t (as www-data)"
# stderr goes to a file www-data owns: php-fpm reopens it (error_log = /proc/self/fd/2).
as_app env "${smoke_env[@]}" bash -c 'php-fpm -t 2>/tmp/fpm-test.log; rc=$?; cat /tmp/fpm-test.log >&2; exit $rc'

step "php artisan --version (no environment)"
as_app env -i PATH="$PATH" HOME=/tmp php artisan --version --no-ansi

step "entrypoint: missing environment fails fast"
if out="$(as_app env -i PATH="$PATH" HOME=/tmp ROLE=horizon /usr/local/bin/bafo-entrypoint 2>&1)"; then
  fail "the entrypoint started without APP_KEY"
fi
grep -q 'missing required environment variable(s): APP_KEY APP_URL DB_HOST' <<<"$out" \
  || fail "unexpected entrypoint output: $out"
if out="$(as_app env -i PATH="$PATH" HOME=/tmp ROLE=nope /usr/local/bin/bafo-entrypoint 2>&1)"; then
  fail "the entrypoint accepted an unknown ROLE"
fi
grep -q "unknown ROLE 'nope'" <<<"$out" || fail "unexpected entrypoint output: $out"

step "entrypoint: ROLE=artisan"
as_app env -i "${smoke_env[@]}" ROLE=artisan /usr/local/bin/bafo-entrypoint --version --no-ansi

step "entrypoint: ROLE=api end to end (caches, supervisord, nginx -> php-fpm -> Laravel)"
# Not through as_app: $! must be the PID that ends up as supervisord (every step execs). The log
# is opened for appending: supervisord reopens /dev/stdout and /dev/stderr for its programs.
setpriv --reuid=www-data --regid=www-data --init-groups env -i "${smoke_env[@]}" ROLE=api \
  bash -c 'exec /usr/local/bin/bafo-entrypoint >>/tmp/smoke.log 2>&1' &
smoke_pid=$!
up=0
for _ in $(seq 1 60); do
  if curl -fsS -o /dev/null http://127.0.0.1:8080/up 2>/dev/null; then up=1; break; fi
  sleep 0.5
done
problems=()
if [ "$up" = 1 ]; then
  headers="$(curl -fsS -D - -o /dev/null http://127.0.0.1:8080/up)"
  grep -qi '^x-powered-by' <<<"$headers" && problems+=("X-Powered-By is sent")
  grep -qi '^server: nginx/' <<<"$headers" && problems+=("nginx sends its version")
  headers="$(curl -fsS -D - -o /dev/null http://127.0.0.1:8080/css/filament/filament/app.css)" \
    || problems+=("Filament CSS is not served")
  grep -qi '^cache-control: public, max-age=31536000, immutable' <<<"$headers" \
    || problems+=("Filament CSS lacks long cache headers")
  for path in /.env /.git/config /index.php.bak /composer.json /storage/logs/laravel.log; do
    code="$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:8080$path")"
    [ "$code" = 404 ] || problems+=("GET $path answered $code, expected 404")
  done
  # Body limits (nginx.conf): 4m by default, 25m for imports and the profile document, 110m for
  # competition attachments. PUT has no route on these paths, so a body that nginx lets through
  # gets Laravel's JSON 405 without touching the (absent) database; nginx answers 413 in HTML.
  body_status() { # <size> <path>: "<status> <content type>"
    head -c "$1" /dev/zero >/tmp/body.bin
    curl -s -o /dev/null -w '%{http_code} %{content_type}' -X PUT -H 'Accept: application/json' \
      -H 'Content-Type: application/octet-stream' --data-binary @/tmp/body.bin "http://127.0.0.1:8080$2"
  }
  for check in 3M:/up 22M:/api/app/v1/vendors/imports 22M:/api/public/v1/competitions/01SMOKE/attachments \
    105M:/api/app/v1/competitions/01SMOKE/attachments; do
    result="$(body_status "${check%%:*}" "${check#*:}")"
    [[ "$result" == '405 application/json'* ]] \
      || problems+=("a ${check%%:*} body to ${check#*:} answered $result, expected Laravel's JSON 405")
  done
  for check in 5M:/api/app/v1/auth/login 5M:/api/app/v1/competitions/01SMOKE/attachments/01FILE \
    30M:/api/app/v1/organization/profile-document; do
    result="$(body_status "${check%%:*}" "${check#*:}")"
    [[ "$result" == 413* ]] || problems+=("a ${check%%:*} body to ${check#*:} answered $result, expected 413")
  done
  rm -f /tmp/body.bin
else
  problems+=("GET /up never answered 200")
  curl -sS -v -o /dev/null http://127.0.0.1:8080/up 2>&1 || true
  ls -la /run/bafo /tmp/nginx || true
fi
if kill -0 "$smoke_pid" 2>/dev/null; then
  kill -TERM "$smoke_pid"
  stopped=0
  for _ in $(seq 1 60); do
    if ! kill -0 "$smoke_pid" 2>/dev/null; then stopped=1; break; fi
    sleep 0.5
  done
  [ "$stopped" = 1 ] || problems+=("supervisord did not stop within 30 s of SIGTERM")
else
  problems+=("the ROLE=api process exited by itself")
fi
rc=0
wait "$smoke_pid" || rc=$?
echo "build-checks: ROLE=api exited with status $rc"
cat /tmp/smoke.log
grep -q '"type":"access"' /tmp/smoke.log || problems+=("no JSON access log line on stdout")
if [ "${#problems[@]}" -gt 0 ]; then
  printf 'build-checks: %s\n' "${problems[@]}" >&2
  fail "ROLE=api smoke test"
fi

step "entrypoint: ROLE=reverb end to end (1100 WebSockets, past FD_SETSIZE; SIGTERM)"
# On stream_select Reverb exits at about 1000 sockets (descriptor 1024); on ext-ev it must accept
# them all. Fargate's open-files limit is 65535; raise this build's soft limit for the test.
ulimit -Sn 4096 || fail "cannot raise the open-files limit to 4096 (hard limit $(ulimit -Hn)): build with --ulimit nofile=65536:65536"
cat >/tmp/reverb-client.php <<'PHP'
<?php
// Opens <count> WebSocket connections to Reverb, one after the other, and keeps every one open
// until all have received pusher:connection_established. Blocking sockets: no select() here.
[, $port, $key, $count] = $argv;
$sockets = [];
for ($i = 1; $i <= (int) $count; $i++) {
    $socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 5);
    if ($socket === false) {
        fwrite(STDERR, "reverb client: connection {$i} failed: {$error} ({$errno})\n");
        exit(1);
    }
    stream_set_timeout($socket, 5);
    fwrite($socket, "GET /app/{$key}?protocol=7&client=js&version=8.4.0&flash=false HTTP/1.1\r\n"
        ."Host: 127.0.0.1:{$port}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
        .'Sec-WebSocket-Key: '.base64_encode(random_bytes(16))."\r\nSec-WebSocket-Version: 13\r\n\r\n");
    $received = '';
    while (! str_contains($received, 'pusher:connection_established')) {
        $chunk = fread($socket, 8192);
        if ($chunk === false || $chunk === '') {
            fwrite(STDERR, "reverb client: connection {$i} was not established: ".substr($received, 0, 300)."\n");
            exit(1);
        }
        $received .= $chunk;
    }
    if (! str_starts_with($received, 'HTTP/1.1 101')) {
        fwrite(STDERR, "reverb client: connection {$i} was not upgraded: ".substr($received, 0, 300)."\n");
        exit(1);
    }
    $sockets[] = $socket;
}
echo 'reverb client: '.count($sockets)." WebSocket connections open at once\n";
PHP
chmod 0644 /tmp/reverb-client.php
# REVERB_SERVER_HOST/PORT unset: the entrypoint's defaults (0.0.0.0:8080) are what is tested.
setpriv --reuid=www-data --regid=www-data --init-groups env -i "${smoke_env[@]}" ROLE=reverb \
  REVERB_APP_ID=100001 REVERB_APP_KEY=smoke-key REVERB_APP_SECRET=smoke-secret \
  bash -c 'exec /usr/local/bin/bafo-entrypoint >>/tmp/reverb.log 2>&1' &
reverb_pid=$!
problems=()
listening=0
for _ in $(seq 1 60); do
  code="$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8080/ 2>/dev/null || true)"
  if [ -n "$code" ] && [ "$code" != 000 ]; then listening=1; break; fi
  kill -0 "$reverb_pid" 2>/dev/null || break
  sleep 0.5
done
if [ "$listening" = 1 ]; then
  as_app php /tmp/reverb-client.php 8080 smoke-key 1100 || problems+=("Reverb did not hold 1100 WebSockets")
  kill -0 "$reverb_pid" 2>/dev/null || problems+=("Reverb exited during the WebSocket test")
else
  problems+=("Reverb never listened on :8080")
fi
if kill -0 "$reverb_pid" 2>/dev/null; then
  kill -TERM "$reverb_pid"
  started="$(date +%s)"
  stopped=0
  for _ in $(seq 1 40); do
    if ! kill -0 "$reverb_pid" 2>/dev/null; then stopped=1; break; fi
    sleep 0.5
  done
  [ "$stopped" = 1 ] || problems+=("Reverb did not stop within 20 s of SIGTERM (ECS StopTimeout is 30 s)")
  echo "build-checks: Reverb stopped $(( $(date +%s) - started )) s after SIGTERM"
  [ "$stopped" = 1 ] || kill -KILL "$reverb_pid" 2>/dev/null || true
fi
rc=0
wait "$reverb_pid" || rc=$?
echo "build-checks: ROLE=reverb exited with status $rc"
cat /tmp/reverb.log
if grep -q 'FD_SETSIZE' /tmp/reverb.log; then problems+=("Reverb hit FD_SETSIZE"); fi
if [ "${#problems[@]}" -gt 0 ]; then
  printf 'build-checks: %s\n' "${problems[@]}" >&2
  fail "ROLE=reverb smoke test"
fi

step "supervisord watchdog stops the container when a program is FATAL"
cat >/tmp/sv-test.conf <<'EOF'
[supervisord]
nodaemon = true
logfile = /dev/null
logfile_maxbytes = 0
pidfile = /tmp/sv-test.pid
[program:broken]
command = /bin/false
startsecs = 1
startretries = 1
stdout_logfile = /dev/stdout
stdout_logfile_maxbytes = 0
redirect_stderr = true
[eventlistener:watchdog]
command = /usr/local/bin/bafo-supervisor-watchdog
events = PROCESS_STATE_FATAL
stdout_logfile = NONE
stderr_logfile = /dev/stderr
stderr_logfile_maxbytes = 0
EOF
chmod 0644 /tmp/sv-test.conf
rc=0
as_app bash -c 'exec timeout 40 supervisord -c /tmp/sv-test.conf >>/tmp/sv-test.log 2>&1' || rc=$?
cat /tmp/sv-test.log
[ "$rc" != 124 ] || fail "the watchdog did not stop supervisord"
grep -q 'broken entered FATAL' /tmp/sv-test.log || fail "the watchdog did not report the FATAL program"

step "entrypoint: ROLE=migrate fails while another run holds the migration lock"
# The file cache store stands in for Redis, so that the lock outlives the process that takes it.
# Earlier steps cached an array-store config: drop it before taking the lock.
lock_env=("${smoke_env[@]}" CACHE_STORE=file)
rm -f bootstrap/cache/config.php
as_app env -i "${lock_env[@]}" php artisan tinker --no-ansi \
  --execute="Cache::lock('framework/command-migrate', 300)->get();"
rc=0
out="$(as_app env -i "${lock_env[@]}" ROLE=migrate /usr/local/bin/bafo-entrypoint 2>&1)" || rc=$?
echo "$out" | tail -n 3
[ "$rc" != 0 ] || fail "ROLE=migrate exited 0 although another run held the lock"
grep -qF 'The [migrate] command is already running.' <<<"$out" \
  || fail "ROLE=migrate did not fail on the held lock (exit $rc)"
# The release command of README.md (Migrations); afterwards migrate gets past the lock (and then
# fails on the absent database).
as_app env -i "${lock_env[@]}" php artisan tinker --no-ansi \
  --execute="Cache::lock('framework/command-migrate')->forceRelease();"
rc=0
out="$(as_app env -i "${lock_env[@]}" ROLE=migrate /usr/local/bin/bafo-entrypoint 2>&1)" || rc=$?
[ "$rc" != 0 ] || fail "ROLE=migrate exited 0 without a database"
if grep -qF 'The [migrate] command is already running.' <<<"$out"; then
  fail "the lock release command of README.md did not release it"
fi
grep -q 'SQLSTATE' <<<"$out" || fail "ROLE=migrate did not reach the database: $(tail -n 5 <<<"$out")"
grep -q 'php artisan migrate failed' <<<"$out" || fail "unexpected ROLE=migrate output: $(tail -n 5 <<<"$out")"

step "cleanup"
rm -rf /tmp/smoke.log /tmp/fpm-test.log /tmp/sv-test.conf /tmp/sv-test.log /tmp/sv-test.pid \
  /tmp/reverb.log /tmp/reverb-client.php /tmp/body.bin /tmp/.config /tmp/.local \
  /tmp/nginx/* /run/bafo/* storage/framework/cache/data/* \
  bootstrap/cache/config.php bootstrap/cache/routes-v7.php bootstrap/cache/events.php \
  bootstrap/cache/blade-icons.php bootstrap/cache/filament
find storage/framework/views -type f -name '*.php' -delete
leftover="$(find storage bootstrap/cache /run/bafo /tmp/nginx ! -user www-data -print -quit)"
[ -z "$leftover" ] || fail "not owned by www-data: $leftover"
step "all checks passed"
