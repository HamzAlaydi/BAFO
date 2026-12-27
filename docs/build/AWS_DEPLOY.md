# نشر بافو على AWS (الإنتاج) / BAFO on AWS: production runbook

How BAFO production runs on AWS and how to deploy, roll back, operate and restore it. The binding
names (variables, secrets, roles, hosts) are in [`infra/aws/ENV_CONTRACT.md`](../../infra/aws/ENV_CONTRACT.md);
this document never contradicts it. Region **eu-central-1** (Frankfurt; moved from me-central-1 on 2026-11-23, see ENV_CONTRACT), account 108121554690, CLI
profile `bafo`, every resource tagged `Project=bafo`, `Environment=production`.

| Path | What |
|---|---|
| `infra/aws/stacks/*.yml` | CloudFormation stacks (below) |
| `scripts/aws/deploy.sh` | full, idempotent deploy (secrets, stacks, images, migration, rollout) |
| `scripts/aws/bootstrap-secrets.sh` | creates/completes `bafo-prod/app` and `bafo-prod/db` |
| `scripts/aws/set-secret.sh` | sets an external key (PayTabs, Moyasar, Anthropic) without echoing it; `--clear ADMIN_SEED_PASSWORD` |
| `scripts/aws/run-task.sh` | one-off `php artisan ...` task with its logs and exit code |
| `scripts/aws/exec.sh` | shell in a running container (ECS Exec) |
| `scripts/aws/validate-stacks.sh` | read-only check of every template (size, validate-template) |
| `scripts/aws/remote-build.sh` | image build in CodeBuild (no local Docker) |
| `.github/workflows/deploy-aws.yml` | optional manual deploy from GitHub (OIDC) |

---

## 1. البنية / Architecture

```
                       browsers, mobile app
                                |  HTTPS (TLS at CloudFront)
        +-----------------------+------------------------+
        |                       |                        |
  CloudFront web          CloudFront api            CloudFront ws
  WAF, security headers   WAF                       WebSocket, no WAF
  /_nuxt/*, /_i18n/*      /public/* --(OAC)--+      (Reverb /app/{key})
  cached, rest uncached   rest uncached      |
        |  X-Bafo-Service: web|api|ws        +--> S3 bafo-prod-files-<account>-eu-central-1
        |  X-Origin-Verify: <secret>              (public/ via CloudFront, private/ via the API)
        +-----------------------+------------------------+
                                | HTTP :80 (only the CloudFront origin-facing prefix list)
                                v
        ALB bafo-prod-alb  listener :80, default 403; a rule per X-Bafo-Service + X-Origin-Verify
             |                       |                        |
        TG api :8080 /up       TG web :3000 /healthz    TG reverb :8080 /up
             |                       |                        |
  VPC 10.40.0.0/16, 2 AZs ---------------------------------------------------------------
  | public subnets (tasks get a public IP for egress; no NAT gateway)                    |
  |   ECS Fargate ARM64, cluster bafo-prod                                               |
  |   api 2-6 (nginx+php-fpm)  web 2-6 (Nuxt SSR)  reverb 1  horizon 1  scheduler 1      |
  |   one-off tasks: migrate, artisan       Cloud Map: reverb.bafo.internal:8080         |
  |   S3 gateway endpoint                                                                |
  | private subnets (no route to the internet)                                           |
  |   RDS PostgreSQL 17 Multi-AZ, TLS only     ElastiCache Valkey 8 primary+replica,     |
  |                                             TLS + AUTH, noeviction                   |
  ----------------------------------------------------------------------------------------
  Secrets Manager bafo-prod/app, bafo-prod/db    ECR bafo/api, bafo/web (eu-central-1)
  SES eu-central-1 (task role)     CloudWatch logs + alarms -> SNS bafo-prod-alerts
  WAF web ACL in us-east-1         CodeBuild bafo-prod-image-build in eu-central-1
  Bedrock (Mantle) eu-central-1    SNS mobile push, platform application bafo-prod-fcm (FCM)
  GuardDuty Malware Protection on the files bucket (private/, public/), tag-based blocking
  AWS Backup daily (RDS + files) -> vault bafo-prod, copy -> vault bafo-prod-dr (eu-west-1)
  Route 53 health checks of the 3 hosts + alarms (us-east-1)   CloudWatch dashboard bafo-prod
```

Request path: viewer -> CloudFront (TLS, WAF) -> ALB over HTTP with two headers -> the target
group of the service. Anything reaching the ALB without the CloudFront prefix list (security group)
or without the right `X-Origin-Verify` (listener rule) is dropped or gets 403. The API therefore
never trusts `X-Forwarded-Proto` (the ALB sees `http`): its scheme and host come from `APP_URL`.
The client address is `TRUSTED_PROXY_HOPS=2` entries back in `X-Forwarded-For` (CloudFront appends
the viewer, the ALB appends the CloudFront edge), so a client cannot choose the address the per-IP
rate limits and the audit log see by sending its own `X-Forwarded-For`. Any proxy added in front of
the tasks (another CDN, a TLS hop that appends) means raising that value in `app-role.yml`.

## 2. الحزم وترتيبها / Stacks and order

| # | Stack | Template | Region | Contents |
|---|---|---|---|---|
| 0 | `bafo-prod-build` | `build.yml` | eu-central-1 | ECR repos, CodeBuild project, source bucket. Already deployed. |
| 1 | `bafo-prod-waf` | `waf.yml` | **us-east-1** | Web ACL (CLOUDFRONT): IP reputation, per-IP rate limit, known bad inputs, common rules (body-size and body-pattern rules in COUNT), stricter per-IP rate limit on the sign-in endpoints (429 in the API's error envelope), logs of blocked/counted requests |
| 2 | `bafo-prod-network` | `network.yml` | eu-central-1 | VPC, 2 public + 2 isolated subnets, IGW, S3 endpoint, security groups, **ALB + HTTP listener** |
| 3 | `bafo-prod-data` | `data.yml` | eu-central-1 | RDS, Valkey, files bucket and its policy, GuardDuty Malware Protection plan for the bucket and its role |
| 4 | `bafo-prod-cdn` | `cdn.yml` | eu-central-1 (CloudFront is global) | 3 distributions, OAC, response headers policy for public files, www -> apex redirect function (with aliases) |
| 5 | `bafo-prod-app` | `app.yml` + nested `app-role.yml` | eu-central-1 | cluster, Cloud Map, target groups + listener rules, IAM (Bedrock and its Marketplace subscription, SNS push, SES, S3), task definitions, services, autoscaling, alarms (error-log metric filters included), SNS |
| 6 | `bafo-prod-backup-dr` | `backup-dr.yml` | **eu-west-1** (`BAFO_BACKUP_DR_REGION`) | KMS key + backup vault `bafo-prod-dr` receiving the daily copies |
| 7 | `bafo-prod-ops` | `ops.yml` | eu-central-1 | KMS key, backup vault `bafo-prod`, backup plan (daily, 35 days, copy to DR) and role `bafo-prod-backup`, backup failure topic, EventBridge rule `bafo-prod-malware-found` -> topic `bafo-prod-security-alerts`, CloudWatch dashboard `bafo-prod` |
| 8 | `bafo-prod-health` | `health.yml` | **us-east-1** | Route 53 HTTPS health checks of web `/healthz`, api `/up`, ws `/up`, their alarms, topic `bafo-prod-health-alerts` |
| 9 | `bafo-prod-mail` | `mail.yml` | **eu-central-1** (`SES_REGION`) | SES configuration set `bafo-prod` (events to CloudWatch, suppression list), reputation alarms, topic `bafo-prod-mail-alerts`, optional domain identity with Easy DKIM (`BAFO_SENDER_DOMAIN`) |
| - | `bafo-prod-github` | `github-oidc.yml` | any | optional GitHub Actions deploy role (section 11) |

Why this order: CloudFront needs the ALB DNS name and the tasks need the CloudFront host names
(`APP_URL`, `REVERB_PUBLIC_HOST`, ...). So the ALB and its listener live in the network stack (2),
the distributions come next (4) and the services last (5). The files bucket policy allows exactly
the api distribution, which exists only after step 4: on the very first deploy `deploy.sh` deploys
the data stack a second time right after the cdn stack (no change on later runs).

Cross-stack values go through CloudFormation exports (`bafo-prod-network-*`, `bafo-prod-data-*`,
`bafo-prod-cdn-*`); the WAF ARN (other region) and the hosts are parameters, and so are the values
the operations stacks (6 to 9, deployed after the app) read from the cdn and app stacks
(distribution ids, target group names, the DR vault ARN): no new export, nothing they read is locked. An exported value
cannot change while another stack imports it: replacing the VPC, a security group or the database
means removing the import first. None of that happens in a normal deploy.

`app.yml` keeps one task definition per API role in the nested template `app-role.yml` (the API
environment is written once there). `deploy.sh` runs `aws cloudformation package`, which uploads
`app-role.yml` to `s3://bafo-prod-build-<account>-eu-central-1/cloudformation/`.

Validate after editing a template (read-only: size limit and `validate-template` per region):

```sh
scripts/aws/validate-stacks.sh
```

## 3. أول نشر / First deploy

Prerequisites: AWS CLI v2 with profile `bafo` (admin), `git`, `python3`, `openssl`, `zip`;
`bafo-prod-build` deployed (it is). Docker is not needed. Commit first: the image tag is the commit
(`<sha>-dirty-<time>` when `apps/api` or `apps/web` have uncommitted changes).

```sh
BAFO_ADMIN_EMAIL=ops@example.com scripts/aws/deploy.sh
```

What happens (60 to 90 minutes, mostly RDS Multi-AZ, Valkey and CloudFront):

1. `bootstrap-secrets.sh` creates `bafo-prod/db` and `bafo-prod/app` (values never printed).
2. WAF (us-east-1), network, data (20-40 min), cdn (5-15 min), data again (bucket policy).
3. `remote-build.sh api|web --push --tag <tag>` in parallel in CodeBuild, then a check that both
   tags are in ECR eu-central-1.
4. The app stack is created with **0 tasks** (`Bootstrap=true`), the `migrate` task runs
   (`migrate --force --isolated=1`, `platform:bootstrap --isolated=1`, then the read-only
   `billing:check-einvoicing` report), its log is printed; a non-zero exit stops the deploy (a
   migration lock still held by another or a killed run fails it too:
   `apps/api/docker/production/README.md`, Migrations). `platform:bootstrap` runs on every deploy
   and only **creates missing** reference rows (categories, regions, close reasons, presets, plans):
   a row an administrator edited or deactivated in `/admin` is never changed back. A seeded row
   deleted in the panel comes back, active, on the next deploy; deactivate instead. To reset the
   reference data to the seeded values on purpose: `scripts/aws/run-task.sh platform:bootstrap
   --sync-reference --isolated=1`. The ops admin `ADMIN_SEED_EMAIL` is created only while no active
   super admin exists (first deploy, or a recovery after all of them were deactivated or deleted);
   it is never changed or recreated otherwise, and a new `BAFO_ADMIN_EMAIL` does not add a second
   one.
5. The app stack is updated to `Bootstrap=false`: reverb, horizon and scheduler start, autoscaling
   is attached and raises api and web from 0 to their minimum of 2 (their task count is never in
   the template, so later deploys keep whatever autoscaling chose); the script waits until no
   service is at 0 and all are stable.
6. Operations: the DR backup vault (eu-west-1), the backup plan and the dashboard
   (`bafo-prod-ops`), the health checks (us-east-1) and the SES configuration set (SES region);
   then the URLs, the dashboard link and the five alert topics are printed.

Re-running after any failure is safe: every step converges to the same state.

After the first deploy:

```sh
# Health (expect 200)
curl -sS -o /dev/null -w '%{http_code}\n' https://<api-host>/up
curl -sS -o /dev/null -w '%{http_code}\n' https://<web-host>/healthz
# The ALB itself must not answer from the internet (expect a timeout)
curl -m 5 -sS http://$(aws cloudformation describe-stacks --profile bafo --region eu-central-1 \
  --stack-name bafo-prod-network --query "Stacks[0].Outputs[?OutputKey=='AlbDnsName'].OutputValue" --output text)/up
# Alarm e-mails: subscribes the address to all five topics (app, backups, security, health in
# us-east-1, mail in the SES region); AWS sends one confirmation e-mail per topic, click each link
BAFO_ALERT_EMAIL=ops@example.com scripts/aws/deploy.sh --skip-build --tag <current-tag>
# First ops-admin password (printed on your terminal only), then log in at https://<api-host>/admin
# and enrol MFA (ADMIN_MFA_REQUIRED=true)
aws secretsmanager get-secret-value --profile bafo --region eu-central-1 --secret-id bafo-prod/app \
  --query SecretString --output text | python3 -c 'import json,sys; print(json.load(sys.stdin)["ADMIN_SEED_PASSWORD"])'
# Once that admin has changed its password (and the personal admins exist): remove the long-lived
# seed password from every task (the seed admin is never recreated while a super admin is active)
scripts/aws/set-secret.sh --restart --clear ADMIN_SEED_PASSWORD
```

External keys start empty (payments answer `503 payments_unavailable`). Set them when the client
provides them; `--restart` rolls api, horizon and scheduler so new tasks read the value:

```sh
scripts/aws/set-secret.sh PAYTABS_PROFILE_ID                  # prompts, input hidden
scripts/aws/set-secret.sh --restart PAYTABS_SERVER_KEY
```

The production gateway is PayTabs (`PAYMENT_GATEWAY=paytabs`). The Moyasar keys
(`MOYASAR_SECRET_KEY`, `MOYASAR_PUBLISHABLE_KEY`, `MOYASAR_WEBHOOK_SECRET`) only matter if the
stack is switched back to `moyasar`.

The assistant needs no key: `BAFO_AI_DRIVER=bedrock` calls Claude on Amazon Bedrock (Mantle) in
eu-central-1 with the task role. Until AWS grants the account the model it answers 503 and the web
shows the form; the api log says why (`aws_error_code`, `AccessDeniedException` until access is
granted). Anthropic models are third-party (AWS Marketplace) models: the first invocation in the
account creates the Marketplace subscription on behalf of the caller, so the task role holds
`aws-marketplace:Subscribe` and `aws-marketplace:ViewSubscriptions`, limited to calls made through
Bedrock (`aws:CalledViaLast` = `bedrock-mantle.amazonaws.com` or `bedrock.amazonaws.com`, as in the
AWS managed policy `AmazonBedrockMantleInferenceAccess`). The first assistant request after access
is granted subscribes the account; nobody has to invoke the model by hand. If the account's
subscription was ever cancelled or a later model needs a new offer accepted, the api log shows
`AccessDeniedException` again. Check the account's state with
`aws bedrock get-foundation-model-availability --region eu-central-1 --model-id anthropic.claude-opus-5-5`
(on 2026-11-22: `agreementAvailability.status` `NOT_AVAILABLE`, while entitlement, authorization
and region are available; the assistant works once that status changes).
`ANTHROPIC_API_KEY` (`set-secret.sh`) only matters with `BAFO_AI_DRIVER=anthropic`.

**PayTabs.** The client opens the merchant account in the company's name (KYC: commercial
registration, VAT certificate, owner ID, bank IBAN letter; the live website is checked, so the
domain must be live first). From the PayTabs dashboard: the **Profile ID** (Profile page) and the
**Server Key** (Developers > Key management; the Client Key is not used: there is no in-app card
form). `PAYTABS_BASE_URL` defaults to the Saudi endpoint `https://secure.paytabs.sa`; a profile
in another region needs its own endpoint. Nothing else is configured in the dashboard: each
transaction carries its own signed `callback` (`/api/app/v1/billing/gateway-webhooks/paytabs`) and
`return` (`/api/app/v1/billing/gateway-returns/paytabs`, a form POST answered with 303 to the web
return page). Turn on **Digital Product Mode** in the dashboard, so the hosted page asks for
the name and e-mail only (the app prefills both). Without it, the page also asks for a billing
address. A transaction PayTabs holds for anti-fraud review (`H`) is accepted or rejected in the
PayTabs dashboard. If the 30-minute checkout hold ends first, the payment expires flagged
`needs_manual_review` (an error log line names it). After the decision, open it in `/admin` and
use **Reconcile now**: an accepted transaction is applied as a late confirmation.

A test profile works on the real stack only for an end-to-end test. PayTabs has no test key
prefix: test transactions have `TST…` references, and in production they are refused (checkout
503, never settled, a critical log) unless the app stack runs with
`BAFO_PAYMENTS_ALLOW_TEST_MODE=true scripts/aws/deploy.sh --skip-build --tag <current-tag>`. That
deploy-log line shows `paytabs: test mode allowed`. Pay with PayTabs' test cards, check a success,
a decline and a closed page (the payment expires with its 30-minute hold). Then deploy again with
`BAFO_PAYMENTS_ALLOW_TEST_MODE=false` (the stack keeps the last value) before setting the live
profile id and server key.

Moyasar in production takes the **live** secret key (`sk_live_…`): a test key (`sk_test_…`) is
refused there (payments answer `503 payments_unavailable`, a critical log line, and the migrate
task's `platform:bootstrap` report says so), because its hosted pages accept Moyasar's published
test cards. In the Moyasar dashboard, set the webhook URL to
`https://<api-host>/api/app/v1/billing/gateway-webhooks/moyasar` with the secret token of
`MOYASAR_WEBHOOK_SECRET`, subscribed to `payment_paid` and `payment_failed`. Before go-live, in the
Moyasar sandbox: a declined attempt followed by a successful one on the same hosted invoice, and
the exact query Moyasar appends to the return URL (the app handles both cases, but neither has
been seen live).

Client data for ZATCA phase 1 invoices (parameters of the app stack, kept by later deploys). Until
the Arabic name, the VAT number and the address are set, every tax invoice is held as `pending`
(`php artisan billing:check-einvoicing` says what is missing):

```sh
BAFO_SELLER_NAME_AR='...' BAFO_SELLER_NAME_EN='...' BAFO_SELLER_VAT_NUMBER='3xxxxxxxxxxxxx3' \
BAFO_SELLER_CR_NUMBER='...' BAFO_SELLER_ADDRESS='...' \
  scripts/aws/deploy.sh --skip-build --tag <current-tag>
scripts/aws/run-task.sh billing:check-einvoicing
```

## 4. إعادة النشر / Redeploy

```sh
git commit ...                      # the tag is the commit
scripts/aws/deploy.sh               # build, migrate, roll out
scripts/aws/deploy.sh --skip-build --tag <tag>   # images already in ECR (config-only change, retry)
```

The current tag: `aws cloudformation describe-stacks --profile bafo --region eu-central-1
--stack-name bafo-prod-app --query "Stacks[0].Outputs[?OutputKey=='ImageTag'].OutputValue" --output text`.

Order on every deploy: the migration runs **before** the new code, while the old tasks still serve.
Migrations must therefore be backward compatible (expand, deploy, contract in a later release):
add columns nullable or with defaults, never rename or drop in the same release that stops using
them. The migrate task uses the new image with the environment currently deployed; new environment
values arrive with the app stack update right after it.

Rolling update per service: api, web, reverb and horizon start new tasks before stopping old ones
(min 100 %, max 200 %); the scheduler stops the old task first (min 0 %, max 100 %) so two
schedulers never run. Horizon gets 120 s to finish running jobs; the ALB drains targets for 30 s.

Environment variables of `deploy.sh` (only `BAFO_ADMIN_EMAIL` is required, on the first deploy;
anything unset keeps its current value): `BAFO_MAIL_FROM`, `BAFO_MAIL_MAILER` (`log`|`ses`),
`BAFO_SES_REGION`, `BAFO_WEB_HOST`/`BAFO_API_HOST`/`BAFO_WS_HOST`, `BAFO_CERTIFICATE_ARN` with
`BAFO_WEB_ALIASES`/`BAFO_API_ALIASES`/`BAFO_WS_ALIASES`, `BAFO_INDEXABLE`, `BAFO_SELLER_*`,
`BAFO_WAF_RATE_LIMIT`, `BAFO_WAF_AUTH_RATE_LIMIT` (sign-in POSTs per IP per 5 minutes, default
100), `BAFO_ALERT_EMAIL`, `BAFO_AI_DRIVER` (`bedrock` default, `anthropic`, `disabled`) with
`BAFO_AI_BEDROCK_REGION`/`BAFO_AI_BEDROCK_MODEL`, `BAFO_PUSH_DRIVER`, `BAFO_SNS_FCM_ARN`/
`BAFO_SNS_APNS_ARN`, `BAFO_MALWARE_SCANNING` (`enabled`|`disabled`), `BAFO_BACKUP_DR_REGION`,
`BAFO_BACKUP_RETENTION_DAYS`, `BAFO_SENDER_DOMAIN`, `MIGRATE_TIMEOUT` (seconds, default 1800).
`scripts/aws/deploy.sh --help`.

Push: without `BAFO_PUSH_DRIVER`, each deploy looks up the SNS platform applications named
`bafo-prod-fcm` (GCM) and `bafo-prod-apns` (APNS or APNS_SANDBOX) in eu-central-1
(`scripts/aws/setup-push.sh` creates them) and sets `PUSH_DRIVER=sns` when one exists **and** the
image has the `sns` driver (the checkout being built, or the commit of `--tag`; a `-dirty-` tag
counts as its base commit), else `log` with a note: an image without the driver would fail every
push job. An ARN given explicitly must be in eu-central-1 and named `bafo-prod-*` (the task role
publishes only to endpoints of those applications).

Older images with these templates (a rollback, section 5): `PUSH_DRIVER` falls back to `log` as
above, an image without the `bedrock` assistant driver treats `BAFO_AI_DRIVER=bedrock` as disabled
(503 `assistant_unavailable`, the form), and `APP_NAME=BAFO` (set in `app-role.yml`) gives it the
same Redis, cache, Horizon and session names as the current code.

**One-time move with the first wave-2 deploy.** The Redis key prefix, cache prefix, Horizon prefix
and session cookie are now pinned to `bafo-database-`, `bafo-cache-`, `bafo_horizon:` and
`bafo-session` (they were derived from `APP_NAME`, unset on the wave-1 stack: `laravel-*`). That
deploy therefore leaves jobs still queued or delayed under the old prefix behind, resets Horizon's
history and signs `/admin` users out once. Deploy it before real traffic; if jobs must survive,
let the queue drain first (`scripts/aws/run-task.sh horizon:status`, Horizon dashboard), since
the old keys are not migrated.

## 5. التراجع / Rollback

- **Automatic.** A service whose new tasks fail their health checks is rolled back by the ECS
  deployment circuit breaker, which fails the CloudFormation update, which rolls the whole app stack
  back to the previous parameters. A failed migration stops the deploy before any rollout.
- **To a previous release.** Redeploy its image (still in ECR, the last 30 are kept):

  ```sh
  aws ecr describe-images --profile bafo --region eu-central-1 --repository-name bafo/api \
    --query 'reverse(sort_by(imageDetails,&imagePushedAt))[:10].[imageTags[0],imagePushedAt]' --output table
  scripts/aws/deploy.sh --skip-build --tag <previous-tag>
  ```

  The migrate step of that run is a no-op (later migrations stay applied; old code must cope, see
  the expand/contract rule). To undo a migration, run it **before** going back, with the image
  that has the migration file: `scripts/aws/run-task.sh migrate:rollback --step=1 --force`.
- **Infrastructure.** A failed stack update rolls back by itself. To undo a template change,
  deploy the templates of the previous commit.
- **Data.** Point-in-time restore (section 9).

## 6. المهام والدخول للحاويات / One-off tasks, ECS Exec, logs

```sh
scripts/aws/run-task.sh migrate:status          # artisan in a fresh task, logs + exit code
scripts/aws/run-task.sh horizon:status
scripts/aws/exec.sh                              # /bin/sh in an api task
scripts/aws/exec.sh horizon php artisan horizon:status
aws logs tail /ecs/bafo-prod/api --follow --profile bafo --region eu-central-1
```

`exec.sh` needs the Session Manager plugin locally and uses ECS Exec (enabled on every service,
task role `ssmmessages:*`); sessions are recorded in CloudTrail. Prefer `run-task.sh` for anything
that changes data: it leaves its own log stream. Never put a secret in `run-task.sh` arguments
(visible in the task details).

Log groups (30 days): `/ecs/bafo-prod/{api,web,reverb,horizon,scheduler,migrate,artisan}`,
`/aws/rds/instance/bafo-prod-db/postgresql` (statements slower than 1 s, lock waits),
`/aws/elasticache/bafo-prod-valkey/slow-log`, `aws-waf-logs-bafo-prod-waf` (us-east-1, blocked and
counted requests only). API logs are JSON (`LOG_STDERR_FORMATTER`), so Logs Insights can filter:
`fields @timestamp, level_name, message | filter level_name = "ERROR" | sort @timestamp desc`.

Push (`PUSH_DRIVER=sns`): a notification queues one `PublishPush` job per device on the
`notifications` queue (Horizon; 1 try, 50 s timeout, payload encrypted in Redis). Log lines (`push`
channel, JSON): `push.queued` (one per recipient) and `push.skipped` (no platform application for a
platform) where the notification is sent (api or horizon); in `/ecs/bafo-prod/horizon`
`push.sent` / `push.failed` (one per device, `error` = the SNS error code), `push.device_gone` (the
device was removed or its session ended after the push was queued), `push.device_removed` (FCM/APNs
rejected the token or SNS disabled the endpoint: the row and the SNS endpoint are deleted) and
`push.endpoint_delete_failed`. Device rows belong to the app session that
registered them (deleted with it at sign-out, password change or reset); a user keeps at most 10.
`aws logs tail /ecs/bafo-prod/horizon --follow --filter-pattern '"push."' --profile bafo --region eu-central-1`.

Alarms (no subscription until `BAFO_ALERT_EMAIL` or `aws sns subscribe`):

| Topic (region) | Alarms / events |
|---|---|
| `bafo-prod-alerts` (eu-central-1) | ALB 5xx and target 5xx, unhealthy targets per target group, RDS CPU / free storage / connections, Valkey memory / engine CPU (highest node), running tasks below desired per service, **more than 10 ERROR+ log lines in 5 minutes** (`bafo-prod-error-logs`: metric filters `{ $.level >= 400 }` on the JSON logs of api, reverb, horizon, scheduler, metrics `bafo-prod/app <role>-error-logs`) |
| `bafo-prod-health-alerts` (us-east-1) | `bafo-prod-{web,api,ws}-down`: the Route 53 health check of that host fails for 2 minutes |
| `bafo-prod-backup-alerts` (eu-central-1) | AWS Backup vault events: backup job failed or expired, copy to DR failed, restore failed, S3 objects not backed up / restored |
| `bafo-prod-security-alerts` (eu-central-1) | GuardDuty Malware Protection found a threat in an object of the files bucket (rule `bafo-prod-malware-found`, one e-mail per object with its key and the CloudFront invalidation command) |
| `bafo-prod-mail-alerts` (SES region) | SES account bounce rate above 2.5 %, complaint rate above 0.05 % (SES reviews an account at 5 % / 0.1 %) |

The WAF COUNT rules should be reviewed in the WAF log after a few weeks; any that never matches
legitimate traffic can go back to BLOCK in `waf.yml`.

**Dashboard.** CloudWatch dashboard `bafo-prod` (eu-central-1, link printed by `deploy.sh`):
CloudFront requests and 5xx rate, WAF blocks per rule (us-east-1 metrics), ALB requests / 5xx /
p95 latency / healthy targets per service, ECS CPU, memory and running tasks per service, ERROR+
log lines per role, backup jobs, RDS, Valkey per node, and a table of the latest 50 ERROR+ log lines.

**Health checks.** Route 53 checks every 30 s, from its checkers around the world, through
CloudFront, WAF and the ALB like a visitor: `https://<web-host>/healthz` must contain `ok`,
`https://<api-host>/up` `Application up` (Laravel's page; 500 when a health listener fails),
`https://<ws-host>/up` `"health":"OK"` (Reverb). Status: `aws route53 get-health-check-status
--health-check-id <id>` (ids are outputs of `bafo-prod-health`). With the real domain, redeploy
with `BAFO_*_HOST` (section 7) and the checks follow.

**Sign-in rate limit (WAF).** `rate-auth-per-ip`: more than `BAFO_WAF_AUTH_RATE_LIMIT` (100)
POSTs per IP in 5 minutes to `/api/app/v1/auth/*` (login, register, OTP send/verify/check, password
forgot/reset, team invitations) or `/api/public/v1/oauth/token` get `429` with the API's own body
(`code: too_many_requests`, `details.retry_after_seconds: 300`, bilingual message) until the rate
drops. Other paths only see `rate-per-ip`. Filament's `/admin` login is a Livewire request that the
rule does not see; Filament limits it to 5 attempts a minute. Blocked requests are in the WAF log
(`terminatingRuleId: rate-auth-per-ip`).

### فحص البرمجيات الضارة / Malware scanning of stored files

GuardDuty Malware Protection for S3 (plan in `data.yml`, `BAFO_MALWARE_SCANNING=enabled`) scans
every object written under `private/` and `public/` of the files bucket (uploads, generated PDFs,
imports, exports) seconds after the write, and tags it `GuardDutyMalwareScanStatus` =
`NO_THREATS_FOUND` | `THREATS_FOUND` | `UNSUPPORTED` | `ACCESS_DENIED` | `FAILED`. The bucket policy
denies `s3:GetObject`/`GetObjectVersion` on `THREATS_FOUND` to every principal except the scanner
role and the AWS Backup role (`bafo-prod-backup`): the API answers such a download `403
file_blocked_by_malware_scan` (localized message, `FileStorage::download()`, used by every
`/api` download route; the invoice download in `/admin` shows the same message as a notification),
CloudFront's origin fetch of such a `public/` file gets 403, and
administrators cannot read it either. Only the scanner (and an AWS Backup restore) may set the
tag. Not yet scanned objects stay readable (the first seconds after an upload): the scan is a
safety net, not a gate.

One gap remains, acted on from the alert below:

- **CloudFront cache.** `/public/*` on the api distribution uses the managed `CachingOptimized`
  policy and the app sets no `Cache-Control` on its writes, so an edge keeps a `public/` object for
  up to 1 day after its first request. A new avatar or logo is usually shown (and so cached) before
  its verdict arrives; the bucket policy then only stops new origin fetches, and the edges keep
  serving the cached copy. Invalidate it (the alert e-mail carries the exact command):
  `aws cloudfront create-invalidation --distribution-id <ApiDistributionId of bafo-prod-cdn> --paths /public/<path>`
  (`/` + the object key, which starts with `public/`). `private/` objects are never served by
  CloudFront.

Every `THREATS_FOUND` verdict on the files bucket is sent by the EventBridge rule
`bafo-prod-malware-found` (stack `bafo-prod-ops`) to the topic `bafo-prod-security-alerts` (e-mail
with `BAFO_ALERT_EMAIL`): bucket, key, version, time, and the invalidation command above.

```sh
# Plan status (ACTIVE expected) and findings
aws guardduty list-malware-protection-plans --profile bafo --region eu-central-1
aws guardduty get-malware-protection-plan --profile bafo --region eu-central-1 \
  --malware-protection-plan-id "$(aws cloudformation describe-stacks --profile bafo --region eu-central-1 \
  --stack-name bafo-prod-data --query "Stacks[0].Outputs[?OutputKey=='MalwareProtectionPlanId'].OutputValue" --output text)"
# Verdict of one object (key = private/<files.path> or public/<files.path>)
aws s3api get-object-tagging --profile bafo --region eu-central-1 \
  --bucket bafo-prod-files-108121554690-eu-central-1 --key private/<path>
# False positive confirmed: an administrator removes the tag, the file is served again
aws s3api delete-object-tagging --profile bafo --region eu-central-1 \
  --bucket bafo-prod-files-108121554690-eu-central-1 --key private/<path>
```

Every verdict (clean ones too) is an EventBridge event on the default bus of eu-central-1
(`source aws.guardduty`, `detail-type "GuardDuty Malware Protection Object Scan Result"`); only
`THREATS_FOUND` on the files bucket is forwarded today. The files row of the `files` table stays:
the file is listed but cannot be downloaded; deleting it is a business decision (the owner uploads
a clean copy).

## 7. النطاق الحقيقي / Moving to the real domain (bafo.sa)

Done in steps so the CloudFront hosts keep working until the new names resolve.

1. **DNS zone.** Either keep the registrar's DNS or create a Route 53 public hosted zone for
   `bafo.sa` and set its four name servers at the registrar. Route 53 is simpler: the apex
   `bafo.sa` needs an ALIAS record to CloudFront, which plain DNS cannot express as a CNAME.
2. **Certificate for CloudFront (us-east-1):**

   ```sh
   aws acm request-certificate --profile bafo --region us-east-1 --validation-method DNS \
     --domain-name bafo.sa --subject-alternative-names www.bafo.sa api.bafo.sa ws.bafo.sa
   aws acm describe-certificate --profile bafo --region us-east-1 --certificate-arn <arn> \
     --query 'Certificate.DomainValidationOptions[].ResourceRecord'   # add these CNAMEs, wait ISSUED
   ```
3. **Aliases on the distributions** (the app keeps its current hosts):

   ```sh
   BAFO_CERTIFICATE_ARN=<arn> BAFO_WEB_ALIASES=bafo.sa,www.bafo.sa \
   BAFO_API_ALIASES=api.bafo.sa BAFO_WS_ALIASES=ws.bafo.sa \
     scripts/aws/deploy.sh --skip-build --tag <current-tag>
   ```
   With aliases, the web distribution also gets the CloudFront Function `bafo-prod-cdn-www-redirect`
   (viewer request, pages only): `https://www.bafo.sa/<path>?<query>` answers
   `301 https://bafo.sa/<path>?<query>`. The site is served on the apex only, because the API
   accepts browser calls (CORS), checkout return URLs and e-mail links for `https://<web-host>`
   alone: a page served on www could not log in. Other hosts pass through. The function's code is
   tested by `scripts/aws/validate-stacks.sh` (`test-www-redirect.js`).
4. **DNS records:** `bafo.sa` and `www.bafo.sa` -> web distribution, `api.bafo.sa` -> api,
   `ws.bafo.sa` -> ws (Route 53 alias A/AAAA to the `*.cloudfront.net` names printed by the
   deploy, or CNAMEs for the subdomains). Check `curl -sI https://api.bafo.sa/up` and
   `curl -sI 'https://www.bafo.sa/en?x=1'` (`301`, `location: https://bafo.sa/en?x=1`).
5. **Switch the application** (APP_URL, WEB_URL, CORS, AWS_URL, REVERB_PUBLIC_HOST, NUXT_PUBLIC_*,
   search indexing on):

   ```sh
   BAFO_WEB_HOST=bafo.sa BAFO_API_HOST=api.bafo.sa BAFO_WS_HOST=ws.bafo.sa BAFO_INDEXABLE=true \
     scripts/aws/deploy.sh --skip-build --tag <current-tag>
   ```

   Hosts, aliases and the certificate stay on later deploys without these variables. Update the
   mobile app's API base URL, a Moyasar dashboard webhook URL if Moyasar is used, and any OAuth
   client redirect URIs (PayTabs URLs are sent with each transaction from APP_URL; payments opened
   before the switch keep their CloudFront URLs, which keep working).
   Keep the three distributions (never recreate them): a store build of the mobile app made
   before the domain keeps calling `https://<dxxxx>.cloudfront.net/api/app/v1` until users update,
   and that host stays valid only while the api distribution exists (the domain is an alternate
   name on the same distribution). The invoice `callback_url` of payments opened before the switch
   points at the old api host too.
6. **E-mail through SES (eu-central-1, the runtime region).** The domain identity
   is part of the mail stack (`bafo-prod-mail`): Easy DKIM (RSA 2048), custom MAIL FROM
   `mail.bafo.sa`, configuration set `bafo-prod` by default (events, suppression, alarms):

   ```sh
   BAFO_SENDER_DOMAIN=bafo.sa scripts/aws/deploy.sh --skip-build --tag <current-tag>
   # deploy.sh prints the records to publish (also outputs of bafo-prod-mail): 3 DKIM CNAMEs,
   # mail.bafo.sa MX 10 feedback-smtp.eu-central-1.amazonses.com, mail.bafo.sa TXT
   # "v=spf1 include:amazonses.com ~all", _dmarc.bafo.sa TXT "v=DMARC1; p=none; ...".
   aws sesv2 get-email-identity --profile bafo --region eu-central-1 --email-identity bafo.sa \
     --query '[VerifiedForSendingStatus, DkimAttributes.Status, MailFromAttributes.MailFromDomainStatus]'
   # once verified (true, SUCCESS, SUCCESS): request production access (leaves the sandbox; AWS
   # answers within about a day, by e-mail and in the console)
   aws sesv2 put-account-details --profile bafo --region eu-central-1 --production-access-enabled \
     --mail-type TRANSACTIONAL --website-url https://bafo.sa --contact-language EN \
     --use-case-description "Transactional e-mail of the BAFO tendering platform: account verification codes, tender invitations and deadlines, award notices, invoices. Recipients are registered users and invited suppliers; bounces and complaints are suppressed (configuration set) and alarmed."
   aws sesv2 get-account --profile bafo --region eu-central-1 --query '[ProductionAccessEnabled, SendQuota]'
   BAFO_MAIL_MAILER=ses BAFO_MAIL_FROM=no-reply@bafo.sa scripts/aws/deploy.sh --skip-build --tag <current-tag>
   ```

   A domain identity created by hand earlier must be deleted first (`aws sesv2
   delete-email-identity`), or CloudFormation cannot create it. The task role already allows
   `ses:SendEmail`/`SendRawEmail` on identities and configuration sets of `SES_REGION`.

   **Before the domain (sandbox).** SES sends only from and to verified addresses, at most 200
   messages a day. `MAIL_MAILER=log` is the default; to try real delivery, verify a sender and each
   recipient (each address gets an AWS link to click), attach the configuration set to the sender,
   then switch:

   ```sh
   aws sesv2 create-email-identity --profile bafo --region eu-central-1 --email-identity ops@example.com
   aws sesv2 create-email-identity --profile bafo --region eu-central-1 --email-identity tester@example.com
   aws sesv2 put-email-identity-configuration-set-attributes --profile bafo --region eu-central-1 \
     --email-identity ops@example.com --configuration-set-name bafo-prod
   aws sesv2 list-email-identities --profile bafo --region eu-central-1 \
     --query 'EmailIdentities[].[IdentityName, VerificationStatus]' --output table
   BAFO_MAIL_MAILER=ses BAFO_MAIL_FROM=ops@example.com scripts/aws/deploy.sh --skip-build --tag <current-tag>
   ```

   Mail to an unverified recipient then fails (the send is logged as an error; queued mail is
   retried by Horizon and then fails), so keep `log` while real users sign up.
7. **Optional: TLS between CloudFront and the ALB.** Today that hop is HTTP inside AWS, protected
   by the prefix list and the origin secret. With the domain it can become HTTPS: a CNAME
   `origin.bafo.sa` -> ALB DNS name, an HTTPS:443 listener with the same default 403 and the three
   rules, port 443 from the prefix list in the ALB security group, and in `cdn.yml` the origin
   `DomainName: origin.bafo.sa` with `OriginProtocolPolicy: https-only`. These are template changes
   (network, app, cdn), not parameters yet.

   **The ALB certificate (ACM, eu-central-1) must cover every host CloudFront sends, not only
   `origin.bafo.sa`.** The distributions forward the viewer `Host` header
   (`Managed-AllViewerAndCloudFrontHeaders`), and CloudFront then uses that host for SNI and checks
   the origin certificate against it (`bafo.sa`, `api.bafo.sa`, `ws.bafo.sa`); a mismatch is a 502
   on every request. Request it for `bafo.sa` plus `*.bafo.sa` (covers `origin`, `api`, `ws`,
   `www`). The `*.cloudfront.net` hosts can never match an ALB certificate, so from then on only the
   domain works. The alternative is a custom origin request policy that forwards everything except
   `Host` (`HeaderBehavior: allExcept`, `Headers: [Host]`, plus cookies and query strings `all`):
   CloudFront then sends `origin.bafo.sa` and a certificate for that name is enough. Neither the
   API (scheme and host from `APP_URL`) nor Nuxt (URLs from `NUXT_PUBLIC_*`) reads `Host`, and no
   code reads the `CloudFront-*` headers that the managed policy adds. The ALB keeps the same
   listener rules either way. Moving this hop to TLS does not add a proxy, so
   `TRUSTED_PROXY_HOPS` stays 2.

## 8. الأسرار / Secrets

`bafo-prod/app` and `bafo-prod/db` (JSON) are created by `bootstrap-secrets.sh`, which only adds
missing keys and never changes a value. ECS injects them per key at task start; CloudFormation
resolves `ORIGIN_VERIFY_SECRET` (CloudFront header, ALB rules), `REDIS_PASSWORD` (Valkey AUTH) and
`bafo-prod/db` (RDS master user) at deploy time. Rotation is manual and coordinated, never
automatic:

- `APP_KEY`: invalidates encrypted values and sessions; needs Laravel's `APP_PREVIOUS_KEYS`.
- `PASSPORT_*`: invalidates every issued token (all users log in again).
- `REDIS_PASSWORD`: ElastiCache AUTH token rotation (`ROTATE` then `SET`) with a rolling restart.
- `ORIGIN_VERIFY_SECRET`: change the secret, deploy cdn and app the same minute (short 403s), or
  add a second accepted value to the rules first.
- `bafo-prod/db` password: `aws rds modify-db-instance --master-user-password`, then the secret,
  then a rolling restart of api, horizon, scheduler.

## 9. النسخ الاحتياطي والاستعادة / Backups and restore drill

| Data | Protection |
|---|---|
| PostgreSQL | automated backups 14 days with point-in-time restore (about 5 min RPO), Multi-AZ standby, deletion protection, final snapshot if the stack ever deletes it; **plus AWS Backup**: daily snapshot at 01:30 UTC kept 35 days in vault `bafo-prod` (eu-central-1) and copied to vault `bafo-prod-dr` (eu-west-1), 35 days |
| Valkey | daily snapshot kept 3 days, replica with automatic failover; holds cache, sessions, queues (lost queued jobs are the risk, not records) |
| Files (S3) | versioning; overwritten/deleted versions kept 90 days; bucket retained if the stack is deleted; **plus AWS Backup**: daily recovery point kept 35 days, copied to eu-west-1 (35 days) |
| Secrets | Secrets Manager versions (AWSPREVIOUS); deletion has a 7-30 day recovery window |

AWS Backup (stacks `bafo-prod-ops` and `bafo-prod-backup-dr`): both vaults are encrypted with their
own KMS key (rotated yearly, retained if a stack is deleted) and refuse `DeleteRecoveryPoint` to
everyone but the account root user, so a compromised role cannot erase the backups; recovery points
expire by their lifecycle. The DR copy protects against losing the region or the primary vault.
Failures reach `bafo-prod-backup-alerts`. Status: `aws backup list-backup-jobs --by-backup-vault-name
bafo-prod` and `aws backup list-copy-jobs` (eu-central-1).

Before a risky migration: `aws rds create-db-snapshot --profile bafo --region eu-central-1
--db-instance-identifier bafo-prod-db --db-snapshot-identifier bafo-prod-db-before-<tag>`.

**Restore drill (quarterly, about 30 minutes, production untouched):**

```sh
out() { aws cloudformation describe-stacks --profile bafo --region eu-central-1 --stack-name "$1" \
  --query "Stacks[0].Outputs[?OutputKey=='$2'].OutputValue" --output text; }
aws rds restore-db-instance-to-point-in-time --profile bafo --region eu-central-1 \
  --source-db-instance-identifier bafo-prod-db --target-db-instance-identifier bafo-prod-db-drill \
  --use-latest-restorable-time --db-instance-class db.t4g.small --no-multi-az --no-publicly-accessible \
  --db-subnet-group-name "$(out bafo-prod-data DbSubnetGroupName)" \
  --db-parameter-group-name "$(out bafo-prod-data DbParameterGroupName)" \
  --vpc-security-group-ids "$(out bafo-prod-network DatabaseSecurityGroup)"
aws rds wait db-instance-available --profile bafo --region eu-central-1 --db-instance-identifier bafo-prod-db-drill
DRILL=$(aws rds describe-db-instances --profile bafo --region eu-central-1 --db-instance-identifier bafo-prod-db-drill \
  --query 'DBInstances[0].Endpoint.Address' --output text)
scripts/aws/run-task.sh --env DB_HOST=$DRILL migrate:status        # schema is complete
scripts/aws/run-task.sh --env DB_HOST=$DRILL tinker --execute='echo \App\Modules\Admin\Models\Admin::count();'
aws rds delete-db-instance --profile bafo --region eu-central-1 --db-instance-identifier bafo-prod-db-drill \
  --skip-final-snapshot --delete-automated-backups
```

The drill instance uses the production security group, so the one-off tasks reach it; it is
single-AZ and deleted at the end. Record the date, the restore point and the duration.

**Real restore (data loss or corruption):**

1. Stop writers: `aws ecs update-service --cluster bafo-prod --service bafo-prod-<s> --desired-count 0`
   for horizon and scheduler. api (only if the data is being damaged) is autoscaled with a minimum
   of 2, which would start it again: lower and suspend its scalable target first, then set 0:

   ```sh
   aws application-autoscaling register-scalable-target --profile bafo --region eu-central-1 \
     --service-namespace ecs --scalable-dimension ecs:service:DesiredCount \
     --resource-id service/bafo-prod/bafo-prod-api --min-capacity 0 --max-capacity 6 \
     --suspended-state DynamicScalingInSuspended=true,DynamicScalingOutSuspended=true,ScheduledScalingSuspended=true
   aws ecs update-service --profile bafo --region eu-central-1 --cluster bafo-prod --service bafo-prod-api --desired-count 0
   ```
2. Restore to a new instance with **every setting of `data.yml`**. CloudFormation adopts the
   instance by name in step 3 but changes nothing on it until the template itself changes, so
   whatever the restore leaves out (storage autoscaling, log exports, tags) stays missing:

   ```sh
   # out() as in the drill
   aws rds restore-db-instance-to-point-in-time --profile bafo --region eu-central-1 \
     --source-db-instance-identifier bafo-prod-db --target-db-instance-identifier bafo-prod-db-restored \
     --restore-time <UTC before the incident, e.g. 2026-11-22T08:15:00Z> \
     --db-instance-class db.t4g.small --multi-az --no-publicly-accessible \
     --storage-type gp3 --max-allocated-storage 100 \
     --db-subnet-group-name "$(out bafo-prod-data DbSubnetGroupName)" \
     --db-parameter-group-name "$(out bafo-prod-data DbParameterGroupName)" \
     --vpc-security-group-ids "$(out bafo-prod-network DatabaseSecurityGroup)" \
     --backup-retention-period 14 --preferred-backup-window 23:00-23:30 \
     --enable-cloudwatch-logs-exports postgresql upgrade --copy-tags-to-snapshot \
     --deletion-protection --auto-minor-version-upgrade \
     --tags Key=Project,Value=bafo Key=Environment,Value=production
   aws rds wait db-instance-available --profile bafo --region eu-central-1 --db-instance-identifier bafo-prod-db-restored
   # Not options of the restore call:
   aws rds modify-db-instance --profile bafo --region eu-central-1 --db-instance-identifier bafo-prod-db-restored \
     --enable-performance-insights --performance-insights-retention-period 7 \
     --preferred-maintenance-window fri:00:00-fri:00:30 --apply-immediately
   ```
3. Swap names so the endpoint and the CloudFormation physical id stay `bafo-prod-db`:
   rename `bafo-prod-db` -> `bafo-prod-db-old` (`modify-db-instance --new-db-instance-identifier
   ... --apply-immediately`), wait, rename `bafo-prod-db-restored` -> `bafo-prod-db`, wait. Then
   compare the two instances; every line must match `data.yml` (MultiAZ True, gp3, 100, 14,
   `postgresql upgrade`, True, True, True):

   ```sh
   aws rds describe-db-instances --profile bafo --region eu-central-1 \
     --query "DBInstances[?starts_with(DBInstanceIdentifier,'bafo-prod-db')].[DBInstanceIdentifier,MultiAZ,StorageType,MaxAllocatedStorage,BackupRetentionPeriod,join(' ',EnabledCloudwatchLogsExports||[]),CopyTagsToSnapshot,DeletionProtection,PerformanceInsightsEnabled]" \
     --output table
   ```
4. Restart api, horizon, scheduler (`--force-new-deployment`, desired counts back), check, keep
   `bafo-prod-db-old` until sure, then delete it with a final snapshot (remove its deletion
   protection first). If api was stopped in step 1, give its scalable target back its template
   values (CloudFormation does not reapply them on its own): `register-scalable-target` as above
   with `--min-capacity 2 --max-capacity 6 --suspended-state
   DynamicScalingInSuspended=false,DynamicScalingOutSuspended=false,ScheduledScalingSuspended=false`.

S3 object: `aws s3api list-object-versions --bucket bafo-prod-files-108121554690-eu-central-1
--prefix <key>` then `aws s3api copy-object --copy-source '<bucket>/<key>?versionId=<id>' --bucket
<bucket> --key <key>`.

**AWS Backup restore drill (quarterly, with the RDS drill above; production untouched).** Restores
the latest recovery points into new resources, checks them, deletes them. Once a year do it from the
DR vault (`--region eu-west-1`, vault `bafo-prod-dr`: same commands, the database lands in
eu-central-1, so check it with a temporary instance there or with `pg_restore --list` of a dump).

```sh
R="--profile bafo --region eu-central-1"
ROLE=$(aws cloudformation describe-stacks $R --stack-name bafo-prod-ops \
  --query "Stacks[0].Outputs[?OutputKey=='BackupRoleArn'].OutputValue" --output text)
latest() { aws backup list-recovery-points-by-backup-vault $R --backup-vault-name bafo-prod \
  --by-resource-type "$1" --query 'reverse(sort_by(RecoveryPoints,&CreationDate))[0].RecoveryPointArn' --output text; }
# 1. Database: a new single-AZ instance from the latest snapshot (same subnet group and SG as the RDS drill)
RP=$(latest RDS)
aws backup get-restore-metadata $R --backup-vault-name bafo-prod --recovery-point-arn "$RP"   # shows the keys below
aws backup start-restore-job $R --recovery-point-arn "$RP" --iam-role-arn "$ROLE" --resource-type RDS \
  --metadata DBInstanceIdentifier=bafo-prod-db-bkdrill,DBInstanceClass=db.t4g.small,MultiAZ=false,PubliclyAccessible=false,DBSubnetGroupName=<DbSubnetGroupName>,VpcSecurityGroupIds='["<DatabaseSecurityGroup>"]'
# 2. Files: the latest recovery point into a new bucket (AWS Backup creates it)
RP=$(latest S3)
aws backup start-restore-job $R --recovery-point-arn "$RP" --iam-role-arn "$ROLE" --resource-type S3 \
  --metadata DestinationBucketName=bafo-prod-files-bkdrill-108121554690,NewBucket=true,Encrypted=true,EncryptionType=SSE-S3,CreationToken=drill-$(date +%Y%m%d)
aws backup list-restore-jobs $R --query 'RestoreJobs[:2].[RestoreJobId,Status,StatusMessage,CreatedResourceArn]' --output table
# 3. Check: the RDS drill's run-task.sh commands against bafo-prod-db-bkdrill; for the files, compare
#    object counts (aws s3 ls --recursive --summarize) of the two buckets, and open a few files.
# 4. Clean up: delete-db-instance --skip-final-snapshot --delete-automated-backups; aws s3 rb --force.
```

Record the date, the recovery point times and the durations next to the RDS drill. For a real
restore of the files, restore into a new bucket, check it, then copy the needed keys back with
`aws s3 sync` (the bucket name and policy stay those of `data.yml`); for the database, the restore
job's instance replaces the production one with the rename steps of the real restore above.

## 10. التكلفة الشهرية / Monthly cost estimate (eu-central-1, on-demand, USD)

Computed from the me-central-1 price list before the move to eu-central-1 (Frankfurt prices are about the same or slightly lower), 730 h per month, baseline task counts, low traffic. Taxes excluded.

| Service | Basis | USD / month |
|---|---|---|
| Fargate ARM64 | api 2 x (0.5 vCPU, 1 GB) 37.49, web 2 x (0.5, 1) 37.49, horizon (0.5, 1) 18.75, reverb (0.25, 0.5) 9.37, scheduler (0.25, 0.5) 9.37; vCPU-h 0.04208, GB-h 0.00464 | 112 |
| RDS PostgreSQL | db.t4g.small Multi-AZ 0.076/h = 55.48; gp3 20 GB Multi-AZ x 0.279 = 5.58; backups within the free allowance; Performance Insights 7 days free | 61 |
| ElastiCache Valkey | 2 x cache.t3.micro x 0.01584/h | 23 |
| Public IPv4 | 9 addresses (ALB 2, tasks 7) x 0.005/h | 33 |
| Application Load Balancer | 0.028224/h = 20.60 + about 1 LCU 6.54 | 27 |
| CloudWatch | Container Insights (about 70 metrics x 0.30), 18 alarms, logs 5-10 GB x 0.63 ingest + 0.033 storage | 28 |
| CloudWatch, wave 2 | dashboard (56 metrics, over the free 50) 3; error-log metrics 4 x 0.30; SES event metrics up to 7 x 0.30 (eu-central-1); alarms: error logs (4 metrics) 0.40, health 3 x 0.10, SES 2 x 0.10; Logs Insights table on the dashboard 0.0063 per GB scanned when viewed | 7 |
| WAF | web ACL 5 + 5 rules x 1 (the sign-in rate rule is the fifth; 991 of 1,500 WCU) + 0.60 per million requests (about 5 M) | 13 |
| GuardDuty Malware Protection for S3 | 0.1005 per GB scanned and 0.000242 per object (first 1 GB and 1,000 objects a month free); e.g. 5 GB, 5,000 uploads; tags and EventBridge events negligible | 2 |
| AWS Backup | warm storage S3 about 0.06 per GB-month (eu-central-1 and eu-west-1), RDS snapshots about 0.10 per GB-month in each region, copy transfer 0.085 per GB; e.g. 20 GB of files and 5 GB of database: about 2.5 S3, 1.5 RDS, 1.3 daily increments copied; 2 KMS keys x 1 | 7 |
| Route 53 health checks | 3 checks with HTTPS and string matching: 3 x (0.50 + 1 + 1) for AWS endpoints, 3 x (0.75 + 2 + 2) if AWS bills the CloudFront hosts as non-AWS endpoints | 8-14 |
| CodeBuild (eu-central-1) | arm1.large 0.0175/min, about 25 min per deploy, 15 deploys | 7 |
| ECR, S3, Secrets Manager, Cloud Map / Route 53 private zone | images about 15 GB x 0.10; files bucket; 2 secrets x 0.40; zone 0.50 | 4 |
| CloudFront | first 1 TB and 10 M requests per month free; then 0.110/GB (Middle East); the www redirect function (web pages only, once the domain exists) 2 M invocations free, then 0.10 per million | 0 |
| SES | 0.10 per 1,000 e-mails; configuration set and identities free | < 1 |
| Bedrock (Claude Opus on Mantle, eu-central-1) | per token, only while the assistant is used (zero until the account is granted the model) | usage |
| SNS mobile push | first 1 million publishes a month free, then 0.50 per million | 0 |
| NAT gateway | none (tasks use public IPs) | 0 |
| **Total** | | **about 340** |

Variable: autoscaling to 6 api + 6 web tasks adds up to 150 while it lasts; traffic above the
CloudFront free tier; RDS storage autoscaling (0.279 per GB-month Multi-AZ); backup storage and
malware scanning grow with the files (about 0.12 per GB of files a month for the two backup copies,
0.10 per GB uploaded for the scan); the one-off first copy to eu-west-1 is about 0.085 per GB. Savings when stable:
a 1-year Compute Savings Plan (Fargate about 20 %), an RDS reserved instance (about 35 %), Fargate
Spot is not suitable for these services.

## 11. النشر من GitHub (اختياري) / Deploy from GitHub Actions (optional)

1. Once, as an administrator: deploy `infra/aws/stacks/github-oidc.yml` (stack `bafo-prod-github`,
   parameter `GitHubRepository=<owner>/<repo>`, `CreateProvider=false` if the account already has
   the GitHub OIDC provider). It outputs `DeployRoleArn`.
2. In the repository: environment `production` (add required reviewers), variable
   `AWS_DEPLOY_ROLE_ARN` = that ARN, and optionally any `BAFO_*` variable of `deploy.sh` as a
   repository variable (none is a secret): `BAFO_ADMIN_EMAIL`, `BAFO_MAIL_FROM`, `BAFO_MAIL_MAILER`,
   `BAFO_SES_REGION`, the hosts, `BAFO_CERTIFICATE_ARN` with the three `*_ALIASES`,
   `BAFO_INDEXABLE`, the five `BAFO_SELLER_*`, `BAFO_WAF_RATE_LIMIT` and the other variables of
   section 4 (`BAFO_WAF_AUTH_RATE_LIMIT`, `BAFO_ALERT_EMAIL`, `BAFO_AI_*`, `BAFO_PUSH_DRIVER`,
   `BAFO_SNS_*_ARN`, `BAFO_MALWARE_SCANNING`, `BAFO_BACKUP_*`, `BAFO_SENDER_DOMAIN`). An unset or empty
   variable keeps the value of the previous deploy, so the domain steps of section 7 work from the
   workflow too (step 3: certificate and aliases only; step 5: the hosts).
3. Actions -> "Deploy AWS production" -> Run workflow (optional tag, skip build). The job runs the
   same `scripts/aws/deploy.sh` with 2-hour credentials.

## 12. حدود معروفة / Known limits

- One Reverb task (no Redis fan-out): during its rollout clients reconnect, and events published
  in that moment can be missed. Scaling Reverb needs `REVERB_SCALING_ENABLED` with a TLS-capable
  Redis connection in the app.
- Server-side rendering calls the public api host from the web tasks' public IPs, through the WAF
  rate rule (5,000 requests per IP per 5 minutes, about 500 landing renders a minute per task, 2
  API calls each). The API's own limit on those reads (`public-reads`, 3,000/min per IP) is higher.
  Watch the `rate-per-ip` metric and raise `BAFO_WAF_RATE_LIMIT` with the traffic; an internal
  path (web -> api inside the VPC) would remove the dependency.
- The gateway's server-to-server calls (`POST /api/app/v1/billing/gateway-webhooks/*`: the
  PayTabs callback, Moyasar's callback and webhook) skip the WAF common rule set
  (`NoUserAgent_HEADER` would block a call without a User-Agent); the app authenticates them itself.
  During the first test payment, check `aws-waf-logs-bafo-prod-waf` (us-east-1) for BLOCK entries
  on that path and on the browser return (`/api/app/v1/billing/gateway-returns/paytabs`) anyway
  (IP reputation and the rate rule still apply).
- `cache.t4g.micro` (Graviton, 0.5 GiB).
- No CloudFront/ALB access logs and no VPC flow logs yet (cost); WAF logs cover blocked requests.
- Malware scanning is asynchronous: a file is downloadable during the few seconds before its scan
  ends, and a download that started before the verdict finishes. A file blocked after
  `FileStorage::download()` checked it (a race of milliseconds) ends the stream early instead of
  answering 403. A `public/` object that CloudFront cached before its verdict stays served from the
  edges for up to 1 day unless it is invalidated (section 6, malware scanning; the
  `bafo-prod-security-alerts` e-mail gives the command).
- The assistant runs on Bedrock in eu-central-1: until AWS grants the account the Claude model
  (support case open), every request answers `AccessDeniedException` and the assistant stays off
  (`503 assistant_unavailable`, the form remains). No code or configuration change is needed when
  access comes: the first request creates the Marketplace subscription through the task role's
  `aws-marketplace:Subscribe` (only via Bedrock), which needs the app stack of this version or
  later deployed. An app stack deployed without that statement keeps answering 503: redeploy it,
  or have an administrator invoke the model once in eu-central-1 to create the subscription.
  The 403 is logged at WARNING, so it does not count toward `bafo-prod-error-logs`; the 503s do
  count toward `bafo-prod-targets-5xx` (more than 25 in 5 minutes). The web stops calling after the
  first 503 of a visit, so only a burst of visitors trying the assistant at once reaches that; if
  it pages, deploy with `BAFO_AI_DRIVER=disabled` until access is granted, then `bedrock` again.
  The SNS endpoint actions have no resource-level IAM permissions; the task role may call them in
  eu-central-1 only, and publish only to endpoints of the `bafo-prod-*` platform applications.
- SES stays in the sandbox until a domain is verified and production access is granted (section 7).
- AWS opens a Saudi region later: every stack takes its region from the deploy, so moving is a new
  deploy there plus a data migration (pg_dump/restore or DMS, S3 copy).
