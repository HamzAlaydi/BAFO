#!/usr/bin/env bash
# BAFO API production entrypoint (ECS Fargate). One image, every role, chosen by ROLE
# (infra/aws/ENV_CONTRACT.md):
#   api        nginx + php-fpm under supervisord, port 8080
#   reverb     php artisan reverb:start (REVERB_SERVER_HOST:REVERB_SERVER_PORT, default 0.0.0.0:8080)
#   horizon    php artisan horizon
#   scheduler  php artisan schedule:work (exactly one task)
#   migrate    one-off: php artisan migrate --force --isolated=1, then platform:bootstrap --isolated=1,
#              then the read-only billing:check-einvoicing report (never fails the task)
#   artisan    one-off: php artisan "$@" (the ECS command override)
# Configuration comes only from the environment, so the Laravel caches (config, routes, events,
# views, Filament components, Blade icons) are built here at start and never baked into the image.
# The role's process is exec'd: tini (PID 1) forwards SIGTERM to it, and Horizon, Reverb,
# schedule:work and supervisord all shut down gracefully on SIGTERM.
set -euo pipefail

cd /app
role="${ROLE:-api}"

log() { printf 'bafo-entrypoint [%s]: %s\n' "$role" "$*" >&2; }
die() { log "ERROR: $*"; exit 1; }

missing=()
require() {
  local name
  for name in "$@"; do
    [ -n "${!name:-}" ] || missing+=("$name")
  done
}

check_env() {
  if [ "${BAFO_SKIP_ENV_CHECK:-0}" = 1 ]; then
    log "BAFO_SKIP_ENV_CHECK=1: environment checks skipped"
    return
  fi

  require APP_KEY APP_URL
  if [ -z "${DB_URL:-}" ]; then require DB_HOST DB_DATABASE DB_USERNAME DB_PASSWORD; fi
  if [ -z "${REDIS_URL:-}" ]; then require REDIS_HOST; fi
  if [ "$role" = reverb ] || [ "${BROADCAST_CONNECTION:-}" = reverb ]; then
    require REVERB_APP_ID REVERB_APP_KEY REVERB_APP_SECRET
  fi
  if [ "$role" != reverb ] && [ "${BROADCAST_CONNECTION:-}" = reverb ]; then require REVERB_HOST; fi
  if [ "$role" = api ]; then require PASSPORT_PRIVATE_KEY PASSPORT_PUBLIC_KEY; fi
  if [ "${BAFO_STORAGE:-local}" = s3 ]; then require AWS_BUCKET AWS_DEFAULT_REGION; fi

  if [ "${#missing[@]}" -gt 0 ]; then
    die "missing required environment variable(s): ${missing[*]} (see infra/aws/ENV_CONTRACT.md)"
  fi

  # Laravel's cipher is AES-256-CBC: a 32-byte key, as `php artisan key:generate --show` prints it.
  local bytes
  if [[ "$APP_KEY" == base64:* ]]; then
    bytes="$(printf '%s' "${APP_KEY#base64:}" | base64 -d 2>/dev/null | wc -c)" || bytes=0
  else
    bytes="${#APP_KEY}"
  fi
  [ "$((bytes))" -eq 32 ] || die "APP_KEY is not a 32-byte key (expected base64:<44 characters>)"

  if [ "${APP_ENV:-production}" = production ]; then
    case "$(printf '%s' "${APP_DEBUG:-false}" | tr '[:upper:]' '[:lower:]')" in
      true | '(true)' | 1 | on | yes) die "APP_DEBUG must be false when APP_ENV=production" ;;
    esac
  fi
}

# Secrets Manager JSON may carry a PEM with literal "\n" sequences: turn them into newlines.
normalize_pem() {
  local name="$1" value="${!1:-}" nl=$'\n' escaped='\n'
  if [ -n "$value" ] && [[ "$value" != *"$nl"* ]] && [[ "$value" == *"$escaped"* ]]; then
    value=${value//"$escaped"/$nl}
    export "$name=$value"
  fi
  if [ "$role" = api ] && [ -n "$value" ] && [[ "$value" != *'-----BEGIN '* ]]; then
    log "WARNING: $name does not look like a PEM key; Passport tokens will fail"
  fi
}

prepare_dirs() {
  mkdir -p /run/bafo \
    /tmp/nginx/client_body /tmp/nginx/fastcgi /tmp/nginx/proxy /tmp/nginx/uwsgi /tmp/nginx/scgi \
    storage/app/private storage/app/public storage/framework/cache/data \
    storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    || die "cannot create the runtime directories as $(id -un)"
  local dir
  for dir in storage storage/framework/views bootstrap/cache /run/bafo /tmp/nginx; do
    [ -w "$dir" ] || die "$dir must be writable by $(id -un)"
  done
}

build_caches() {
  log "building the Laravel caches (config, events, routes, views, Filament, Blade icons)"
  php artisan optimize --no-ansi --no-interaction || die "php artisan optimize failed"
}

if [ "$(id -u)" = 0 ]; then
  log "WARNING: running as root; this image is meant to run as www-data"
fi
if [ "$role" != artisan ] && [ "$#" -gt 0 ]; then
  log "WARNING: arguments ignored for ROLE=$role: $*"
fi

case "$role" in
  api | reverb | horizon | scheduler | migrate | artisan) ;;
  *) die "unknown ROLE '$role' (expected api, reverb, horizon, scheduler, migrate or artisan)" ;;
esac

check_env
normalize_pem PASSPORT_PRIVATE_KEY
normalize_pem PASSPORT_PUBLIC_KEY
prepare_dirs

case "$role" in
  api)
    build_caches
    # Leftovers from a previous run of this container (docker restart) would block a fresh start.
    rm -f /run/bafo/supervisord.pid /run/bafo/nginx.pid /run/bafo/php-fpm.sock
    log "starting nginx + php-fpm on :8080"
    exec /usr/bin/supervisord -c /etc/supervisor/supervisord.conf
    ;;
  reverb)
    build_caches
    host="${REVERB_SERVER_HOST:-0.0.0.0}"
    port="${REVERB_SERVER_PORT:-8080}"
    log "starting Reverb on ${host}:${port}"
    exec php artisan reverb:start --host="$host" --port="$port" --no-ansi --no-interaction
    ;;
  horizon)
    build_caches
    exec php artisan horizon --no-ansi --no-interaction
    ;;
  scheduler)
    build_caches
    exec php artisan schedule:work --no-ansi --no-interaction
    ;;
  migrate)
    # Building the caches first also proves they build with the real environment before the
    # services roll out.
    build_caches
    # --isolated=1, not a bare --isolated: when another run holds the lock, a bare --isolated
    # prints "already running" and exits 0 without migrating, and the deploy would then roll the
    # new image out on an unmigrated schema. With =1 a held lock fails the task. A run killed
    # before it released the lock (SIGKILL, OOM, stop-task) leaves it for 1 hour (README).
    php artisan migrate --force --isolated=1 --no-ansi --no-interaction \
      || die "php artisan migrate failed (exit $?). 'already running' means another migrate" \
        "task holds the lock, or a killed one left it: docker/production/README.md, Migrations"
    # --isolated=1 (one bootstrap at a time; a held lock fails the task, as above) and --force
    # (production confirmation), each only when the command defines it.
    bootstrap_help="$(php artisan help platform:bootstrap --no-ansi 2>/dev/null || true)"
    bootstrap_args=()
    if [[ "$bootstrap_help" == *--isolated* ]]; then bootstrap_args+=(--isolated=1); fi
    if [[ "$bootstrap_help" == *--force* ]]; then bootstrap_args+=(--force); fi
    php artisan platform:bootstrap ${bootstrap_args[@]+"${bootstrap_args[@]}"} --no-ansi --no-interaction \
      || die "php artisan platform:bootstrap failed (exit $?)"
    # Read-only report in the deploy log: the e-invoicing driver and the seller settings (SELLER_*).
    # Exit 1 means new tax invoices would be held as pending; that never fails the deploy.
    if [[ "$(php artisan list --raw --no-ansi 2>/dev/null || true)" == *billing:check-einvoicing* ]]; then
      php artisan billing:check-einvoicing --no-ansi --no-interaction \
        || log "WARNING: tax invoices are held as pending until EINVOICING_DRIVER/SELLER_* are fixed (above)"
    fi
    ;;
  artisan)
    # One-off commands read the environment directly (no caches), so diagnostics such as
    # `about` or `migrate:status` work even when caching itself is what is broken.
    exec php artisan "$@"
    ;;
esac
