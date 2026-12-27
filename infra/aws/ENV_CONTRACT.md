# BAFO on AWS: architecture and environment contract (production)

Binding for the API image, the API config, the web image and the CloudFormation stacks. Change
a name here first, then everywhere it is used.

## Account and region

- AWS account 108121554690, CLI profile `bafo` (admin), region **eu-central-1** (Frankfurt).
  Production first targeted me-central-1 (UAE), the nearest region to Saudi Arabia, but AWS reports
  that region damaged since March 2026 (one AZ lost, services impaired, AWS advises migrating), so
  on 2026-11-23 it moved to eu-central-1. AWS has no Saudi region yet. Every stack takes the region
  from the deploy, nothing is hard-coded, so a later move to a Saudi region is a redeploy.
- E-mail uses SES in `SES_REGION` (default `eu-central-1`) and the assistant uses Bedrock in
  `BAFO_AI_BEDROCK_REGION` (default `eu-central-1`), both through the ECS task role (no access keys).
- Backup copies go to the DR vault in `BAFO_BACKUP_DR_REGION` (default `eu-west-1`, Ireland).
- WAF for CloudFront lives in **us-east-1** (CLOUDFRONT scope), in its own small stack.
- Stack prefix `bafo-prod`. Tags on everything: `Project=bafo`, `Environment=production`.
- Docker is **not** installed locally: images are built by CodeBuild (`bafo-prod-image-build`,
  ARM64, privileged) from a source zip: `scripts/aws/remote-build.sh <api|web> [--push]`
  (stack `infra/aws/stacks/build.yml`, already deployed). Base images come from the ECR Public
  mirror of Docker Hub (`public.ecr.aws/docker/library/...`), never Docker Hub directly
  (rate limits on shared CodeBuild IPs). Images are `linux/arm64`; Fargate runs `ARM64`.

## No domain yet

Three CloudFront distributions give the public HTTPS origins until the client's domain exists:

| Distribution | Later domain | Origin (ALB, HTTP:80) | Header set by CloudFront |
|---|---|---|---|
| web | `bafo.sa` | Nuxt SSR service | `X-Bafo-Service: web` |
| api | `api.bafo.sa` | Laravel API (also `/admin`, `/horizon`, `/broadcasting/auth`, `/oauth`, `/up`) | `X-Bafo-Service: api` |
| ws  | `ws.bafo.sa` | Reverb (WebSocket `/app/{key}`, HTTP `/apps/...`) | `X-Bafo-Service: ws` |

- The ALB is internet-facing, its security group admits **only** the CloudFront origin-facing
  managed prefix list (`com.amazonaws.global.cloudfront.origin-facing`) on port 80, and every
  listener rule also requires `X-Origin-Verify: <secret>` (from Secrets Manager); the default
  action is a fixed 403. ALB idle timeout 300 s (WebSockets).
- CloudFront -> ALB is HTTP until the domain and an ACM certificate exist. The app must therefore
  **not** trust `X-Forwarded-Proto` for the scheme: in production the scheme comes from `APP_URL`
  (forced `https`). CloudFront adds `CloudFront-Forwarded-Proto`.
- Public files: S3 key prefix `public/` is served by the **api** distribution at
  `https://<api-host>/public/*` (S3 origin with OAC, read only that prefix). Private files live
  under `private/` and are only reached through the API (signed/streamed).
- Client address: CloudFront appends the viewer to `X-Forwarded-For` and the ALB appends the
  CloudFront edge, so the API takes the client from `TRUSTED_PROXY_HOPS=2` entries back (per-IP
  rate limits, audit log); a client cannot choose it by sending its own header.
- With the domain, the web distribution answers `www.<domain>` with a `301` to
  `https://<domain>` (CloudFront Function in `cdn.yml`); `WEB_URL`, `CORS_ALLOWED_ORIGINS` and
  `BILLING_ALLOWED_RETURN_ORIGINS` name the apex only.

## Services (ECS Fargate, ARM64, cluster `bafo-prod`)

All API roles run the same image `bafo/api`, chosen by `ROLE`:

| ROLE | Command | Port | Count | Size |
|---|---|---|---|---|
| `api` | nginx + php-fpm | 8080 | 2 (autoscale 2-6) | 0.5 vCPU / 1 GB |
| `reverb` | `php artisan reverb:start --host=0.0.0.0 --port=8080` | 8080 | 1 | 0.25 / 0.5 |
| `horizon` | `php artisan horizon` | - | 1 | 0.5 / 1 |
| `scheduler` | `php artisan schedule:work` | - | 1 (never more) | 0.25 / 0.5 |
| `migrate` | one-off: `migrate --force --isolated=1`, then `platform:bootstrap --isolated=1` (a held lock fails the task; creates missing reference rows only, never changes rows edited in `/admin`, and the seed admin only while no active super admin exists), then the read-only `billing:check-einvoicing` report | - | task | 0.5 / 1 |
| `artisan` | one-off: `php artisan "$@"` | - | task | 0.5 / 1 |

The web image `bafo/web` (Nuxt SSR, `node .output/server/index.mjs`, port 3000) runs 2 tasks
(autoscale 2-6), 0.5 vCPU / 1 GB. Health (target group matcher `200`): API `GET /up`, web
`GET /healthz`, Reverb `GET /up` (laravel/reverb 1.12 answers `{"health":"OK"}`). Every API role
runs with `nofile` 65535 (Reverb holds one descriptor per WebSocket; the image's ext-ev event loop
has no 1024 limit).

Tasks run in public subnets with a public IP (egress for ECR, Bedrock and SES in eu-central-1, SNS,
the Claude API with the `anthropic` driver; no NAT gateway);
their security groups only admit the ALB. Reverb registers in Cloud Map as
`reverb.bafo.internal:8080` so the API and Horizon publish events inside the VPC.

## Data

- RDS PostgreSQL **17.8**, `db.t4g.small`, Multi-AZ, gp3 20 GB (autoscale to 100), encrypted,
  backups 14 days, deletion protection, private subnets, `rds.force_ssl=1`. Master user
  `bafo_admin`, password in Secrets Manager `bafo-prod/db` (no rotation: running tasks would
  lose new connections).
- ElastiCache **Valkey 8.x**, `cache.t4g.micro` (0.5 GiB), primary + replica, Multi-AZ automatic failover,
  transit encryption (TLS) + AUTH token (Secrets Manager `bafo-prod/app` key `REDIS_PASSWORD`),
  at-rest encryption, parameter group `maxmemory-policy noeviction` (queues live in Redis).
- S3 bucket `bafo-prod-files-<account>-<region>`: block public access, SSE-S3, versioning,
  noncurrent versions expire after 90 days, TLS only. GuardDuty Malware Protection for S3 scans
  every new object under `private/` and `public/` and tags it `GuardDutyMalwareScanStatus`; the
  bucket policy denies `GetObject` on `THREATS_FOUND` to everyone but the scanner and AWS Backup,
  and the API answers such a download `403 file_blocked_by_malware_scan` (it reads the tag with
  `s3:GetObjectTagging`). AWS Backup copies the database and the bucket daily (35 days, plus a copy
  in eu-central-1).

## Secrets (Secrets Manager, never in the repo)

`bafo-prod/app` (JSON) keys: `APP_KEY`, `PASSPORT_PRIVATE_KEY`, `PASSPORT_PUBLIC_KEY`,
`REVERB_APP_KEY`, `REVERB_APP_SECRET`, `REDIS_PASSWORD`, `ADMIN_SEED_PASSWORD`,
`ORIGIN_VERIFY_SECRET`, `ANTHROPIC_API_KEY` (may be empty), `PAYTABS_PROFILE_ID`,
`PAYTABS_SERVER_KEY`, `MOYASAR_SECRET_KEY`, `MOYASAR_PUBLISHABLE_KEY`, `MOYASAR_WEBHOOK_SECRET`
(may be empty).
`bafo-prod/db` (JSON) keys: `username`, `password`.
Generated once by `scripts/aws/bootstrap-secrets.sh` (values never printed).

## API environment (every API role)

```
ROLE=api|reverb|horizon|scheduler|migrate|artisan
APP_NAME=BAFO                         # the default; the Redis (bafo-database-), cache (bafo-cache-),
                                      # Horizon (bafo_horizon:) and session cookie (bafo-session)
                                      # names are pinned in config/, and an older image derives the
                                      # same names from this value
APP_ENV=production
APP_DEBUG=false
APP_URL=https://<api-host>
WEB_URL=https://<web-host>
CORS_ALLOWED_ORIGINS=https://<web-host>
APP_LOCALE=ar
TRUSTED_PROXY_HOPS=2                  # CloudFront + ALB append to X-Forwarded-For; raise with any added proxy
LOG_CHANNEL=stderr
LOG_LEVEL=info
LOG_STDERR_FORMATTER=Monolog\Formatter\JsonFormatter

DB_CONNECTION=pgsql
DB_HOST=<rds endpoint>
DB_PORT=5432
DB_DATABASE=bafo
DB_USERNAME=<secret bafo-prod/db:username>
DB_PASSWORD=<secret bafo-prod/db:password>
DB_SSLMODE=require

REDIS_CLIENT=predis
REDIS_HOST=<valkey primary endpoint>
REDIS_PORT=6379
REDIS_SCHEME=tls
REDIS_PASSWORD=<secret>
CACHE_STORE=redis
QUEUE_CONNECTION=redis
SESSION_DRIVER=redis
SESSION_SECURE_COOKIE=true

BROADCAST_CONNECTION=reverb
REVERB_APP_ID=100001
REVERB_APP_KEY=<secret>
REVERB_APP_SECRET=<secret>
REVERB_HOST=reverb.bafo.internal      # server-to-server publish (API, Horizon)
REVERB_PORT=8080
REVERB_SCHEME=http
REVERB_SERVER_HOST=0.0.0.0            # the Reverb process itself
REVERB_SERVER_PORT=8080
REVERB_PUBLIC_HOST=<ws-host>          # what clients get in GET /app-config
REVERB_PUBLIC_PORT=443
REVERB_PUBLIC_SCHEME=https

BAFO_STORAGE=s3                       # local (default) | s3: every app disk goes to S3
AWS_DEFAULT_REGION=<region>
AWS_BUCKET=<files bucket>
AWS_URL=https://<api-host>/public     # base URL of the public/ prefix
# no AWS_ACCESS_KEY_ID / AWS_SECRET_ACCESS_KEY: the ECS task role is used

MAIL_MAILER=ses                       # or log until a sending domain is verified
SES_REGION=eu-central-1
MAIL_FROM_ADDRESS=no-reply@<domain>
MAIL_FROM_NAME="BAFO بافو"

PASSPORT_PRIVATE_KEY=<secret>
PASSPORT_PUBLIC_KEY=<secret>
APP_KEY=<secret>

ADMIN_SEED_EMAIL=<ops admin e-mail>    # platform:bootstrap creates this super admin only while no
ADMIN_SEED_PASSWORD=<secret>          # active super admin exists, never changes it; blank the
                                      # secret key after the first sign-in (set-secret.sh)
ADMIN_MFA_REQUIRED=true
DEMO_MAIL_PREVIEW=false

BAFO_ASSISTANT_DRIVER=mantle          # «مساعد بافو» help assistant (app stack AssistantDriver)
BAFO_ASSISTANT_MODEL=qwen.qwen3-235b-a22b-2507   # open model on Bedrock Mantle, task role auth
PAYMENT_GATEWAY=paytabs               # keys empty => payments answer 503 payments_unavailable
PAYTABS_PROFILE_ID=<secret>
PAYTABS_SERVER_KEY=<secret>
# PAYTABS_BASE_URL=https://secure.paytabs.sa   # default (Saudi profile); another region's endpoint
PAYTABS_ALLOW_TEST_MODE=false         # app stack parameter PaymentsAllowTestMode: true only for an
                                      # end-to-end test with a test profile; otherwise its TST…
                                      # transactions answer 503 / are never settled in production
MOYASAR_SECRET_KEY=<secret>           # only used with PAYMENT_GATEWAY=moyasar
MOYASAR_PUBLISHABLE_KEY=<secret>
MOYASAR_WEBHOOK_SECRET=<secret>
# MOYASAR_ALLOW_TEST_KEYS=true        # optional, only on a production-like staging stack: without it
#                                     # an sk_test_ key with APP_ENV=production answers 503
#                                     # payments_unavailable and logs a critical error
BILLING_ALLOWED_RETURN_ORIGINS=https://<web-host>

EINVOICING_DRIVER=phase1              # ZATCA phase 1 (generation + QR); never `fake` in production
SELLER_NAME_AR=... SELLER_NAME_EN=... SELLER_VAT_NUMBER=... SELLER_CR_NUMBER=... SELLER_ADDRESS=...
                                      # client data: NAME_AR, VAT_NUMBER and ADDRESS are required,
                                      # otherwise tax invoices are held as pending; NAME_EN and
                                      # CR_NUMBER are optional (empty: the Arabic name / no CR).
                                      # `php artisan billing:check-einvoicing`: exit 1 = new
                                      # invoices would be held (the migrate task prints it)

PUSH_DRIVER=sns                       # log | sns: deploy.sh sets sns when the SNS platform
                                      # application <prefix>-fcm exists in the region and the
                                      # image has the sns driver (else log; BAFO_PUSH_DRIVER wins).
                                      # One PublishPush job per device (queue notifications, 1 try,
                                      # 50 s); log lines push.queued/sent/failed/skipped/device_gone
SNS_REGION=<region>                   # SNS mobile push (FCM HTTP v1, APNs later), task role
SNS_FCM_PLATFORM_APPLICATION_ARN=arn:aws:sns:<region>:<account>:app/GCM/bafo-prod-fcm   # may be empty
SNS_APNS_PLATFORM_APPLICATION_ARN=    # arn:...:app/APNS/bafo-prod-apns later; empty skips iOS
                                      # (names must start with bafo-prod-: the task role publishes
                                      # only to endpoints of those platform applications)
ANTHROPIC_API_KEY=<secret, may be empty>   # only for BAFO_AI_DRIVER=anthropic
BAFO_AI_DRIVER=bedrock                # bedrock | anthropic | disabled
BAFO_AI_BEDROCK_REGION=eu-central-1   # task role, SigV4
BAFO_AI_BEDROCK_MODEL=anthropic.claude-opus-5-5
                                      # until the account is granted the model, Bedrock answers
                                      # AccessDenied and the assistant answers 503 (form only)
```

Task role additions for these (app.yml): `bedrock-mantle:CreateInference` (+ GetModel,
ListModels) on `arn:aws:bedrock-mantle:<BAFO_AI_BEDROCK_REGION>:<account>:project/*` and
`bedrock:InvokeModel*` on the Claude Opus 5.5 / 4.8 models; `aws-marketplace:Subscribe` and
`aws-marketplace:ViewSubscriptions` on `*` only when `aws:CalledViaLast` is
`bedrock-mantle.amazonaws.com` or `bedrock.amazonaws.com` (Anthropic models are third-party
Marketplace models: the account's first invocation creates the subscription as the caller, as in
the AWS managed policy `AmazonBedrockMantleInferenceAccess`); `sns:CreatePlatformEndpoint`,
`GetEndpointAttributes`, `SetEndpointAttributes`, `DeleteEndpoint` in the region (no resource-level
permissions exist for them) and `sns:Publish` on `endpoint/*/bafo-prod-*/*` only;
`s3:GetObjectTagging` on the files bucket. SES sends through the configuration set `bafo-prod`
(stack bafo-prod-mail in `SES_REGION`), the default configuration set of the domain identity; no
variable is needed.

## Web environment (Nuxt runtime config, read at container start, no rebuild per host)

The authoritative list is maintained by the web image owner in the section below.

<!-- WEB-ENV:START -->
Image `bafo/web` from `apps/web/Dockerfile` (`scripts/aws/remote-build.sh web`): Node 24 LTS,
pnpm from `packageManager`, Nitro preset `node-server`, runs as user `node`. No build args are
required and nothing host-specific is baked in: one image serves the cloudfront.net hosts now and
the domain later (optional `--build-arg NODE_VERSION=24.x.y` pins the Node patch).

Set in the image (do not override): `NODE_ENV=production`, `HOST=0.0.0.0`, `PORT=3000`,
`BAFO_STRICT_RUNTIME_CONFIG=1` (see **Start-up check**).

Task definition environment (all public values, no secrets; all five are required):

```
NUXT_PUBLIC_API_BASE=https://<api-host>/api/app/v1
NUXT_PUBLIC_BROADCAST_AUTH_ENDPOINT=https://<api-host>/broadcasting/auth
NUXT_PUBLIC_SITE_URL=https://<web-host>          # Open Graph, JSON-LD, sitemap.xml, robots.txt
NUXT_PUBLIC_I18N_BASE_URL=https://<web-host>     # canonical + hreflang; SAME value as SITE_URL
NUXT_PUBLIC_INDEXABLE=false                      # exactly `true` only on the real domain
```

| Phase | `<web-host>` | `<api-host>` | `<ws-host>` (API `REVERB_PUBLIC_HOST`) |
|---|---|---|---|
| Now (CloudFront) | `d111111abcdef8.cloudfront.net` | `d222222abcdef8.cloudfront.net` | `d333333abcdef8.cloudfront.net` |
| Domain | `bafo.sa` | `api.bafo.sa` | `ws.bafo.sa` |

Example (now): `NUXT_PUBLIC_API_BASE=https://d222222abcdef8.cloudfront.net/api/app/v1`,
`NUXT_PUBLIC_BROADCAST_AUTH_ENDPOINT=https://d222222abcdef8.cloudfront.net/broadcasting/auth`,
`NUXT_PUBLIC_SITE_URL=https://d111111abcdef8.cloudfront.net`, `NUXT_PUBLIC_I18N_BASE_URL` the same,
`NUXT_PUBLIC_INDEXABLE=false`. Moving to the domain changes these five values (plus the API's
`APP_URL`, `WEB_URL`, `CORS_ALLOWED_ORIGINS`, `BILLING_ALLOWED_RETURN_ORIGINS`, `REVERB_PUBLIC_HOST`,
`AWS_URL`) and redeploys the same image.

- **Not set in production:** `NUXT_PUBLIC_REVERB_KEY/HOST/PORT/SCHEME` are a development-only
  override and are ignored by production builds. The browser takes the Reverb endpoint from the
  API's `GET /app-config` (`REVERB_PUBLIC_HOST=<ws-host>`, `REVERB_PUBLIC_PORT=443`,
  `REVERB_PUBLIC_SCHEME=https`) and opens `wss://<ws-host>/app/<REVERB_APP_KEY>`; the web task
  needs no ws variable.
- **Must match the API:** `WEB_URL`, `CORS_ALLOWED_ORIGINS` and `BILLING_ALLOWED_RETURN_ORIGINS` are
  `https://<web-host>` (the checkout return URL is built from the browser's own origin).
- **Indexing:** while `NUXT_PUBLIC_INDEXABLE` is not exactly `true`, every response carries
  `X-Robots-Tag: noindex, nofollow`, every page a `noindex, nofollow` robots meta, and
  `/robots.txt` is `Disallow: /`.
- **Health:** `GET /healthz` answers `200 ok` from the Nitro server alone (no page render, no API
  call, `Cache-Control: no-store`); target group matcher `200`. Container check, if wanted:
  `node -e "fetch('http://127.0.0.1:3000/healthz').then(r=>process.exit(r.ok?0:1),()=>process.exit(1))"`.
- **Host headers:** no URL is derived from `Host` or `X-Forwarded-*`, so the origin request policy
  may forward the viewer `Host` or not. Server-side rendering calls `NUXT_PUBLIC_API_BASE` from the
  task (public IP egress, through the api distribution).
- **SSR and the API rate limit:** to the API, every server-side render of a task comes from that
  task's public IP (the client address CloudFront reports). The reads pages are rendered from
  (`GET /app-config` and `GET /plans` on the landing page, `GET /legal/{code}`) therefore have
  their own limiter, `public-reads` (3,000 requests/min per IP, `AppServiceProvider`), instead of
  the API's `throttle:app` (300/min per IP), so about 1,500 landing renders per minute per task.
  Above that the API answers 429 and those renders drop the plans teaser and use the default
  feature flags (legal pages show their error state) until the minute passes. The WAF rate rule
  (5,000 per IP per 5 minutes, about 1,000/min) is reached first: watch `rate-per-ip` and raise
  `BAFO_WAF_RATE_LIMIT` with the traffic.
- **Keep-alive:** the server keeps idle connections open for 305 s (`KEEP_ALIVE_TIMEOUT_MS` in
  `server/utils/runtime-config.ts`, applied from the first request, normally the health check),
  above the ALB idle timeout of 300 s, so the ALB always closes an idle connection first. Node's
  default (5 s) would let the ALB reuse connections the task had already closed, which gives
  intermittent 502s. Raising the ALB idle timeout means raising this value too.
- **Headers set by the app:** `Strict-Transport-Security: max-age=31536000`,
  `X-Frame-Options: SAMEORIGIN`, `Content-Security-Policy: frame-ancestors 'self'; base-uri 'self';
  object-src 'none'` (no script/connect policy), `X-Content-Type-Options: nosniff`,
  `Referrer-Policy: strict-origin-when-cross-origin`,
  `Permissions-Policy: camera=(), microphone=(), geolocation=()`. HTML (SSR pages, the dashboard's
  SPA shell, error pages) is `Cache-Control: private, no-cache`; `/_nuxt/*` is
  `public, max-age=31536000, immutable`; `/robots.txt` and `/sitemap.xml` are cacheable for 1 h.
  CloudFront: default behaviour without caching, `/_nuxt/*` cached; a response headers policy, if
  any, must not contradict these.
- **Shutdown:** SIGTERM drains in-flight requests for up to `NITRO_SHUTDOWN_TIMEOUT` (default
  30000 ms, optional variable); keep the ECS `stopTimeout` at 30 s or more. Idle keep-alive
  connections are closed at once.
- **Rolling deploys (version skew):** each build ships only its own hashed `/_nuxt/*` files. While
  old and new tasks are both registered (the deployment's overlap, typically under a minute), HTML
  from one version can request a chunk from a task of the other version, which answers `404`
  (`Cache-Control: no-cache`). That page then does not hydrate, and the dashboard shell stays blank,
  until the visitor reloads. Chunks loaded later during client navigation recover by themselves (Nuxt
  reloads the page on a chunk load error). CloudFront does not cache such a 404
  (`CustomErrorResponses` 404 with `ErrorCachingMinTTL: 0` on the web distribution), so it ends
  with the overlap. The lasting fix is outside the image: upload each build's
  `.output/public/_nuxt/` to S3 before the rollout, never deleting older builds' files, and serve
  CloudFront's `/_nuxt/*` behaviour from that bucket (not done yet: it needs a post-build step in
  the deployed CodeBuild project, `build.yml`).
- **Start-up check:** one line `[bafo-web] runtime config {...}` with the public values. In the
  production image (`BAFO_STRICT_RUNTIME_CONFIG=1`) the server then refuses to start, with one
  `[bafo-web] ...` error line per problem and exit code 1, when any of the five variables is not
  set, a URL is not an absolute `https` URL or points at localhost, `SITE_URL` and `I18N_BASE_URL`
  differ, or `INDEXABLE` is not `true`/`false`. The task never becomes healthy, and the ECS
  circuit breaker rolls the deployment back. Without the variable (Vercel demo, `nuxt preview`)
  the same checks, except the missing-variable and `https` ones, are only logged as warnings.
<!-- WEB-ENV:END -->
