# BAFO API production image

One image, `bafo/api` (linux/arm64), for every API service on ECS Fargate. The role is chosen at run
time by `ROLE`; the environment contract is `infra/aws/ENV_CONTRACT.md`. The hosted demo
(Render/Railway) keeps using `apps/api/Dockerfile` and `docker/start.sh`.

## Roles

| `ROLE` | Process (exec'd, the direct child of tini) | Port |
|---|---|---|
| `api` (default) | supervisord: php-fpm + nginx, `GET /up` for the ALB | 8080 |
| `reverb` | `php artisan reverb:start --host=$REVERB_SERVER_HOST --port=$REVERB_SERVER_PORT` (default `0.0.0.0:8080`), on the ext-ev event loop | 8080 |
| `horizon` | `php artisan horizon` | - |
| `scheduler` | `php artisan schedule:work` (run exactly one) | - |
| `migrate` | `php artisan migrate --force --isolated=1`, then `php artisan platform:bootstrap --isolated=1` (see **Migrations**), then the read-only `php artisan billing:check-einvoicing` report (a warning in the log, never a failure) | - |
| `artisan` | `php artisan "$@"` (the ECS `command`, e.g. `["migrate:status"]`) | - |

At start the entrypoint (`entrypoint.sh`):

1. fails fast, naming every missing variable: `APP_KEY` (checked to be a 32-byte key), `APP_URL`,
   `DB_HOST DB_DATABASE DB_USERNAME DB_PASSWORD` (or `DB_URL`), `REDIS_HOST` (or `REDIS_URL`);
   `REVERB_APP_ID/KEY/SECRET` for `reverb` and whenever `BROADCAST_CONNECTION=reverb` (plus
   `REVERB_HOST` for the publishers); `PASSPORT_PRIVATE_KEY/PUBLIC_KEY` for `api`;
   `AWS_BUCKET AWS_DEFAULT_REGION` when `BAFO_STORAGE=s3`. `APP_DEBUG=true` with
   `APP_ENV=production` is refused. A PEM stored with literal `\n` is turned into newlines.
2. builds the Laravel caches with `php artisan optimize` (config, events, routes, views, Filament
   components, Blade icons; no database needed), because the environment only exists at run time.
   `artisan` skips this so diagnostics still work when caching is what fails; `migrate` runs it
   first, so a deploy proves the caches build with the real environment.
3. `exec`s the role. tini (PID 1) forwards SIGTERM and reaps orphans: Horizon finishes its jobs,
   Reverb closes connections, schedule:work waits for running tasks, supervisord stops nginx and
   then php-fpm with SIGQUIT (graceful). If nginx or php-fpm cannot be restarted, a supervisord
   watchdog stops the container so ECS replaces the task.

Everything runs as `www-data`. Code is root-owned and read-only; only `storage/`,
`bootstrap/cache/`, `/run/bafo` (pids, php-fpm socket) and `/tmp` are written. With a read-only
root filesystem, mount writable volumes there.

## Image-only settings (optional)

| Variable | Default | |
|---|---|---|
| `PHP_FPM_PM_MAX_CHILDREN` | 10 | php-fpm pool for a 1 GB task (`pm = dynamic`) |
| `PHP_FPM_PM_START_SERVERS` / `MIN_SPARE_SERVERS` / `MAX_SPARE_SERVERS` | 3 / 2 / 5 | |
| `PHP_FPM_PM_MAX_REQUESTS` | 500 | worker recycling |
| `BAFO_SKIP_ENV_CHECK` | 0 | `1` skips step 1 (debugging only) |

PHP: `memory_limit 256M`, OPcache with `validate_timestamps=0`, `expose_php off`,
`upload_max_filesize 100M` (largest app upload: competition attachments) and `post_max_size 110M`.
php-fpm keeps the ECS environment (`clear_env = no`, needed for the
task-role credentials) and sends worker stderr (Laravel `LOG_CHANNEL=stderr`) to the container log.
nginx logs one JSON object per request on stdout (`/up` excluded), errors on stderr.

Request bodies (nginx `client_max_body_size`, the limits of `App\Support\Files\FilePurpose`):

| Paths | Limit |
|---|---|
| `/api/{app,public}/v1/competitions/{id}/attachments` (100 MB files) | 110m, = `post_max_size` |
| `/api/app/v1/{integrations/imports, vendors/imports, organization/profile-document}` (20 MB) | 25m |
| everything else: JSON, ops panel (Livewire), avatar and logo (2 MB) | 4m |

A new upload route with a larger file needs its own `location` in `nginx.conf` (it passes to
php-fpm directly through `bafo-php.conf`: a `try_files` redirect would apply the 4m limit again)
and a check in `build-checks.sh`.

## Reverb event loop

Reverb runs on ReactPHP. Without an event-loop extension ReactPHP uses `stream_select`, which
cannot watch a descriptor above `FD_SETSIZE` (1024): at about 1000 open WebSockets Reverb logs the
error and exits, every client reconnects at once and the single task crash-loops. The image
builds ext-ev (`EV_VERSION`, libev bundled), so ReactPHP picks `ExtEvLoop` (epoll); the
open-files limit is then the task's `nofile` ulimit (65535 on Fargate). A SIGTERM is handled the
next time the loop runs PHP code (Reverb has a 5 s timer); the build check measures 0-1 s, well
inside the 30 s StopTimeout.

## Migrations

`ROLE=migrate` runs `migrate --force --isolated=1`, then `platform:bootstrap --isolated=1`. Each
takes a lock in Redis (the default cache store, 1 hour). `=1` makes a held lock **fail** the task
(exit 1, `The [migrate] command is already running.`); a bare `--isolated` would exit 0 without
migrating, and the deploy would roll the new image out on an unmigrated schema.

`platform:bootstrap` (every deploy) only **creates missing** reference rows (catalog, billing
plans and their features): rows edited or deactivated in `/admin` are never changed back. A seeded
row deleted in the panel is created again, active. `platform:bootstrap --sync-reference` resets
them to the seeded values on purpose (as `db:seed` does; through the `artisan` role,
`scripts/aws/run-task.sh platform:bootstrap --sync-reference --isolated=1`). The seed admin
(`ADMIN_SEED_EMAIL` / `ADMIN_SEED_PASSWORD`, e-mail trimmed and lower-cased) is created only while
no active super admin exists, and never changed or recreated otherwise; blank
`ADMIN_SEED_PASSWORD` once the first sign-in is done (`scripts/aws/set-secret.sh --restart --clear
ADMIN_SEED_PASSWORD`).

When a migrate task fails that way:

1. Another migrate task is still running (for example one a timed-out deploy left to finish,
   `aws ecs list-tasks --cluster bafo-prod --family <migrate family>`): wait for it to end, then
   deploy again.
2. None is running: a killed run (SIGKILL, out of memory, `stop-task`, a stop during the run) left
   its lock behind. It expires 1 hour after it was taken; to release it sooner, run the `artisan`
   role once with the command
   `["tinker", "--execute=Cache::lock('framework/command-migrate')->forceRelease();"]`
   (for `platform:bootstrap`: `framework/command-platform:bootstrap`), then deploy again. Only do
   this when no migrate task is running.

## Build

No local Docker is needed: CodeBuild builds from the working tree (context `apps/api`).

```sh
LOG_LINES=150 scripts/aws/remote-build.sh api          # build and check only
scripts/aws/remote-build.sh api --push                  # build and push to ECR (eu-central-1)
docker build -f docker/production/Dockerfile .           # from apps/api, where Docker exists
```

Stages: PHP extensions compiled in a throwaway stage (`pdo_pgsql intl zip gd bcmath pcntl`,
ext-ev from PECL, plus the image's built-ins, OPcache among them); Composer `--no-dev` with an
optimized autoloader and `composer check-platform-reqs`; then package discovery and
`filament:assets` in the final image. `build-checks.sh` fails the build unless the extensions load
and ReactPHP picks `ExtEvLoop`, php.ini has the values above, `nginx -t` and `php-fpm -t` pass,
artisan runs without an environment, the entrypoint rejects a missing variable, `ROLE=api` serves
`GET /up` through nginx and php-fpm (Filament assets with year-long cache headers, dotfiles 404, no
version headers, the body limit of each location) and stops cleanly on SIGTERM, `ROLE=reverb`
holds 1100 WebSockets at once and stops within 20 s of SIGTERM, the watchdog stops supervisord
when a program is FATAL, and `ROLE=migrate` fails while the migration lock is held and gets past it
once the release command above has run. There is no HEALTHCHECK:
the ALB checks `api` (`GET /up`) and `reverb`; the other roles have no port.
