# نشر بافو على AWS (الإنتاج) / BAFO on AWS: production runbook

How BAFO production runs on AWS and how to deploy, roll back, operate and restore it. The binding
names (variables, secrets, roles, hosts) are in [`infra/aws/ENV_CONTRACT.md`](../../infra/aws/ENV_CONTRACT.md);
this document never contradicts it. Region **me-central-1** (UAE), account 108121554690, CLI
profile `bafo`, every resource tagged `Project=bafo`, `Environment=production`.

| Path | What |
|---|---|
| `infra/aws/stacks/*.yml` | CloudFormation stacks (below) |
| `scripts/aws/deploy.sh` | full, idempotent deploy (secrets, stacks, images, migration, rollout) |
| `scripts/aws/bootstrap-secrets.sh` | creates/completes `bafo-prod/app` and `bafo-prod/db` |
| `scripts/aws/set-secret.sh` | sets an external key (Moyasar, Anthropic) without echoing it |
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
        |  X-Bafo-Service: web|api|ws        +--> S3 bafo-prod-files-<account>-me-central-1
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
  Secrets Manager bafo-prod/app, bafo-prod/db    ECR bafo/api, bafo/web (me-central-1)
  SES eu-central-1 (task role)     CloudWatch logs + alarms -> SNS bafo-prod-alerts
  WAF web ACL in us-east-1         CodeBuild bafo-prod-image-build in eu-central-1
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
| 0 | `bafo-prod-build` | `build.yml` | me-central-1 (+ eu-central-1) | ECR repos, CodeBuild project, source bucket. Already deployed. |
| 1 | `bafo-prod-waf` | `waf.yml` | **us-east-1** | Web ACL (CLOUDFRONT): IP reputation, per-IP rate limit, known bad inputs, common rules (body-size and body-pattern rules in COUNT), logs of blocked/counted requests |
| 2 | `bafo-prod-network` | `network.yml` | me-central-1 | VPC, 2 public + 2 isolated subnets, IGW, S3 endpoint, security groups, **ALB + HTTP listener** |
| 3 | `bafo-prod-data` | `data.yml` | me-central-1 | RDS, Valkey, files bucket and its policy |
| 4 | `bafo-prod-cdn` | `cdn.yml` | me-central-1 (CloudFront is global) | 3 distributions, OAC, response headers policy for public files, www -> apex redirect function (with aliases) |
| 5 | `bafo-prod-app` | `app.yml` + nested `app-role.yml` | me-central-1 | cluster, Cloud Map, target groups + listener rules, IAM, task definitions, services, autoscaling, alarms, SNS |
| - | `bafo-prod-github` | `github-oidc.yml` | any | optional GitHub Actions deploy role (section 11) |

Why this order: CloudFront needs the ALB DNS name and the tasks need the CloudFront host names
(`APP_URL`, `REVERB_PUBLIC_HOST`, ...). So the ALB and its listener live in the network stack (2),
the distributions come next (4) and the services last (5). The files bucket policy allows exactly
the api distribution, which exists only after step 4: on the very first deploy `deploy.sh` deploys
the data stack a second time right after the cdn stack (no change on later runs).

Cross-stack values go through CloudFormation exports (`bafo-prod-network-*`, `bafo-prod-data-*`,
`bafo-prod-cdn-*`); the WAF ARN (other region) and the hosts are parameters. An exported value
cannot change while another stack imports it: replacing the VPC, a security group or the database
means removing the import first. None of that happens in a normal deploy.

`app.yml` keeps one task definition per API role in the nested template `app-role.yml` (the API
environment is written once there). `deploy.sh` runs `aws cloudformation package`, which uploads
`app-role.yml` to `s3://bafo-prod-build-<account>-me-central-1/cloudformation/`.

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
   tags are in ECR me-central-1.
4. The app stack is created with **0 tasks** (`Bootstrap=true`), the `migrate` task runs
   (`migrate --force --isolated=1`, `platform:bootstrap --isolated=1`, then the read-only
   `billing:check-einvoicing` report), its log is printed; a non-zero exit stops the deploy (a
   migration lock still held by another or a killed run fails it too:
   `apps/api/docker/production/README.md`, Migrations).
5. The app stack is updated to `Bootstrap=false`: reverb, horizon and scheduler start, autoscaling
   is attached and raises api and web from 0 to their minimum of 2 (their task count is never in
   the template, so later deploys keep whatever autoscaling chose); the script waits until no
   service is at 0 and all are stable, then prints the three URLs.

Re-running after any failure is safe: every step converges to the same state.

After the first deploy:

```sh
# Health (expect 200)
curl -sS -o /dev/null -w '%{http_code}\n' https://<api-host>/up
curl -sS -o /dev/null -w '%{http_code}\n' https://<web-host>/healthz
# The ALB itself must not answer from the internet (expect a timeout)
curl -m 5 -sS http://$(aws cloudformation describe-stacks --profile bafo --region me-central-1 \
  --stack-name bafo-prod-network --query "Stacks[0].Outputs[?OutputKey=='AlbDnsName'].OutputValue" --output text)/up
# Alarm e-mails (confirm the subscription e-mail)
aws sns subscribe --profile bafo --region me-central-1 --protocol email --notification-endpoint ops@example.com \
  --topic-arn arn:aws:sns:me-central-1:108121554690:bafo-prod-alerts
# First ops-admin password (printed on your terminal only), then log in at https://<api-host>/admin
# and enrol MFA (ADMIN_MFA_REQUIRED=true)
aws secretsmanager get-secret-value --profile bafo --region me-central-1 --secret-id bafo-prod/app \
  --query SecretString --output text | python3 -c 'import json,sys; print(json.load(sys.stdin)["ADMIN_SEED_PASSWORD"])'
```

External keys start empty (payments answer `503 payments_unavailable`, the assistant is off). Set
them when the client provides them; `--restart` rolls api, horizon and scheduler so new tasks read
the value:

```sh
scripts/aws/set-secret.sh --restart MOYASAR_SECRET_KEY        # prompts, input hidden
scripts/aws/set-secret.sh --restart MOYASAR_PUBLISHABLE_KEY
scripts/aws/set-secret.sh --restart MOYASAR_WEBHOOK_SECRET
scripts/aws/set-secret.sh --restart ANTHROPIC_API_KEY
```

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

The current tag: `aws cloudformation describe-stacks --profile bafo --region me-central-1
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
`BAFO_WAF_RATE_LIMIT`, `MIGRATE_TIMEOUT` (seconds, default 1800). `scripts/aws/deploy.sh --help`.

## 5. التراجع / Rollback

- **Automatic.** A service whose new tasks fail their health checks is rolled back by the ECS
  deployment circuit breaker, which fails the CloudFormation update, which rolls the whole app stack
  back to the previous parameters. A failed migration stops the deploy before any rollout.
- **To a previous release.** Redeploy its image (still in ECR, the last 30 are kept):

  ```sh
  aws ecr describe-images --profile bafo --region me-central-1 --repository-name bafo/api \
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
aws logs tail /ecs/bafo-prod/api --follow --profile bafo --region me-central-1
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

Alarms (SNS `bafo-prod-alerts`, no subscription until you add one): ALB 5xx and target 5xx, unhealthy
targets per target group, RDS CPU / free storage / connections, Valkey memory / engine CPU (highest
node), running tasks below desired per service. The WAF COUNT rules should be reviewed in the WAF
log after a few weeks; any that never matches legitimate traffic can go back to BLOCK in `waf.yml`.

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
   mobile app's API base URL, Moyasar callback/webhook URLs and any OAuth client redirect URIs.
   Keep the three distributions (never recreate them): a store build of the mobile app made
   before the domain keeps calling `https://<dxxxx>.cloudfront.net/api/app/v1` until users update,
   and that host stays valid only while the api distribution exists (the domain is an alternate
   name on the same distribution). The invoice `callback_url` of payments opened before the switch
   points at the old api host too.
6. **E-mail through SES (eu-central-1; SES is not offered in me-central-1):**

   ```sh
   aws sesv2 create-email-identity --profile bafo --region eu-central-1 --email-identity bafo.sa
   # publish the 3 DKIM CNAMEs it returns; add SPF (TXT "v=spf1 include:amazonses.com ~all") on a
   # custom MAIL FROM domain (aws sesv2 put-email-identity-mail-from-attributes ... mail.bafo.sa,
   # MX 10 feedback-smtp.eu-central-1.amazonses.com) and a DMARC TXT on _dmarc.bafo.sa.
   aws sesv2 put-account-details --profile bafo --region eu-central-1 --production-access-enabled \
     --mail-type TRANSACTIONAL --website-url https://bafo.sa --contact-language EN \
     --use-case-description "Transactional e-mail of the BAFO tendering platform"   # leaves the sandbox
   BAFO_MAIL_MAILER=ses BAFO_MAIL_FROM=no-reply@bafo.sa scripts/aws/deploy.sh --skip-build --tag <current-tag>
   ```

   The task role already allows `ses:SendEmail`/`SendRawEmail` on identities of `SES_REGION`.
7. **Optional: TLS between CloudFront and the ALB.** Today that hop is HTTP inside AWS, protected
   by the prefix list and the origin secret. With the domain it can become HTTPS: a CNAME
   `origin.bafo.sa` -> ALB DNS name, an HTTPS:443 listener with the same default 403 and the three
   rules, port 443 from the prefix list in the ALB security group, and in `cdn.yml` the origin
   `DomainName: origin.bafo.sa` with `OriginProtocolPolicy: https-only`. These are template changes
   (network, app, cdn), not parameters yet.

   **The ALB certificate (ACM, me-central-1) must cover every host CloudFront sends, not only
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
| PostgreSQL | automated backups 14 days with point-in-time restore (about 5 min RPO), Multi-AZ standby, deletion protection, final snapshot if the stack ever deletes it |
| Valkey | daily snapshot kept 3 days, replica with automatic failover; holds cache, sessions, queues (lost queued jobs are the risk, not records) |
| Files (S3) | versioning; overwritten/deleted versions kept 90 days; bucket retained if the stack is deleted |
| Secrets | Secrets Manager versions (AWSPREVIOUS); deletion has a 7-30 day recovery window |

Before a risky migration: `aws rds create-db-snapshot --profile bafo --region me-central-1
--db-instance-identifier bafo-prod-db --db-snapshot-identifier bafo-prod-db-before-<tag>`.

**Restore drill (quarterly, about 30 minutes, production untouched):**

```sh
out() { aws cloudformation describe-stacks --profile bafo --region me-central-1 --stack-name "$1" \
  --query "Stacks[0].Outputs[?OutputKey=='$2'].OutputValue" --output text; }
aws rds restore-db-instance-to-point-in-time --profile bafo --region me-central-1 \
  --source-db-instance-identifier bafo-prod-db --target-db-instance-identifier bafo-prod-db-drill \
  --use-latest-restorable-time --db-instance-class db.t4g.small --no-multi-az --no-publicly-accessible \
  --db-subnet-group-name "$(out bafo-prod-data DbSubnetGroupName)" \
  --db-parameter-group-name "$(out bafo-prod-data DbParameterGroupName)" \
  --vpc-security-group-ids "$(out bafo-prod-network DatabaseSecurityGroup)"
aws rds wait db-instance-available --profile bafo --region me-central-1 --db-instance-identifier bafo-prod-db-drill
DRILL=$(aws rds describe-db-instances --profile bafo --region me-central-1 --db-instance-identifier bafo-prod-db-drill \
  --query 'DBInstances[0].Endpoint.Address' --output text)
scripts/aws/run-task.sh --env DB_HOST=$DRILL migrate:status        # schema is complete
scripts/aws/run-task.sh --env DB_HOST=$DRILL tinker --execute='echo \App\Modules\Admin\Models\Admin::count();'
aws rds delete-db-instance --profile bafo --region me-central-1 --db-instance-identifier bafo-prod-db-drill \
  --skip-final-snapshot --delete-automated-backups
```

The drill instance uses the production security group, so the one-off tasks reach it; it is
single-AZ and deleted at the end. Record the date, the restore point and the duration.

**Real restore (data loss or corruption):**

1. Stop writers: `aws ecs update-service --cluster bafo-prod --service bafo-prod-<s> --desired-count 0`
   for horizon and scheduler. api (only if the data is being damaged) is autoscaled with a minimum
   of 2, which would start it again: lower and suspend its scalable target first, then set 0:

   ```sh
   aws application-autoscaling register-scalable-target --profile bafo --region me-central-1 \
     --service-namespace ecs --scalable-dimension ecs:service:DesiredCount \
     --resource-id service/bafo-prod/bafo-prod-api --min-capacity 0 --max-capacity 6 \
     --suspended-state DynamicScalingInSuspended=true,DynamicScalingOutSuspended=true,ScheduledScalingSuspended=true
   aws ecs update-service --profile bafo --region me-central-1 --cluster bafo-prod --service bafo-prod-api --desired-count 0
   ```
2. Restore to a new instance with **every setting of `data.yml`**. CloudFormation adopts the
   instance by name in step 3 but changes nothing on it until the template itself changes, so
   whatever the restore leaves out (storage autoscaling, log exports, tags) stays missing:

   ```sh
   # out() as in the drill
   aws rds restore-db-instance-to-point-in-time --profile bafo --region me-central-1 \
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
   aws rds wait db-instance-available --profile bafo --region me-central-1 --db-instance-identifier bafo-prod-db-restored
   # Not options of the restore call:
   aws rds modify-db-instance --profile bafo --region me-central-1 --db-instance-identifier bafo-prod-db-restored \
     --enable-performance-insights --performance-insights-retention-period 7 \
     --preferred-maintenance-window fri:00:00-fri:00:30 --apply-immediately
   ```
3. Swap names so the endpoint and the CloudFormation physical id stay `bafo-prod-db`:
   rename `bafo-prod-db` -> `bafo-prod-db-old` (`modify-db-instance --new-db-instance-identifier
   ... --apply-immediately`), wait, rename `bafo-prod-db-restored` -> `bafo-prod-db`, wait. Then
   compare the two instances; every line must match `data.yml` (MultiAZ True, gp3, 100, 14,
   `postgresql upgrade`, True, True, True):

   ```sh
   aws rds describe-db-instances --profile bafo --region me-central-1 \
     --query "DBInstances[?starts_with(DBInstanceIdentifier,'bafo-prod-db')].[DBInstanceIdentifier,MultiAZ,StorageType,MaxAllocatedStorage,BackupRetentionPeriod,join(' ',EnabledCloudwatchLogsExports||[]),CopyTagsToSnapshot,DeletionProtection,PerformanceInsightsEnabled]" \
     --output table
   ```
4. Restart api, horizon, scheduler (`--force-new-deployment`, desired counts back), check, keep
   `bafo-prod-db-old` until sure, then delete it with a final snapshot (remove its deletion
   protection first). If api was stopped in step 1, give its scalable target back its template
   values (CloudFormation does not reapply them on its own): `register-scalable-target` as above
   with `--min-capacity 2 --max-capacity 6 --suspended-state
   DynamicScalingInSuspended=false,DynamicScalingOutSuspended=false,ScheduledScalingSuspended=false`.

S3 object: `aws s3api list-object-versions --bucket bafo-prod-files-108121554690-me-central-1
--prefix <key>` then `aws s3api copy-object --copy-source '<bucket>/<key>?versionId=<id>' --bucket
<bucket> --key <key>`.

## 10. التكلفة الشهرية / Monthly cost estimate (me-central-1, on-demand, USD)

AWS price list for me-central-1, 730 h per month, baseline task counts, low traffic. Taxes excluded.

| Service | Basis | USD / month |
|---|---|---|
| Fargate ARM64 | api 2 x (0.5 vCPU, 1 GB) 37.49, web 2 x (0.5, 1) 37.49, horizon (0.5, 1) 18.75, reverb (0.25, 0.5) 9.37, scheduler (0.25, 0.5) 9.37; vCPU-h 0.04208, GB-h 0.00464 | 112 |
| RDS PostgreSQL | db.t4g.small Multi-AZ 0.076/h = 55.48; gp3 20 GB Multi-AZ x 0.279 = 5.58; backups within the free allowance; Performance Insights 7 days free | 61 |
| ElastiCache Valkey | 2 x cache.t3.micro x 0.01584/h | 23 |
| Public IPv4 | 9 addresses (ALB 2, tasks 7) x 0.005/h | 33 |
| Application Load Balancer | 0.028224/h = 20.60 + about 1 LCU 6.54 | 27 |
| CloudWatch | Container Insights (about 70 metrics x 0.30), 18 alarms, logs 5-10 GB x 0.63 ingest + 0.033 storage | 28 |
| WAF | web ACL 5 + 4 rules x 1 + 0.60 per million requests (about 5 M) | 12 |
| CodeBuild (eu-central-1) | arm1.large 0.0175/min, about 25 min per deploy, 15 deploys | 7 |
| ECR, S3, Secrets Manager, Cloud Map / Route 53 private zone | images about 15 GB x 0.10; files bucket; 2 secrets x 0.40; zone 0.50 | 4 |
| CloudFront | first 1 TB and 10 M requests per month free; then 0.110/GB (Middle East); the www redirect function (web pages only, once the domain exists) 2 M invocations free, then 0.10 per million | 0 |
| SES | 0.10 per 1,000 e-mails | < 1 |
| NAT gateway | none (tasks use public IPs) | 0 |
| **Total** | | **about 310** |

Variable: autoscaling to 6 api + 6 web tasks adds up to 150 while it lasts; traffic above the
CloudFront free tier; RDS storage autoscaling (0.279 per GB-month Multi-AZ). Savings when stable:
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
   `BAFO_INDEXABLE`, the five `BAFO_SELLER_*` and `BAFO_WAF_RATE_LIMIT`. An unset or empty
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
- Moyasar's server-to-server calls (`POST /api/app/v1/billing/gateway-webhooks/*`) skip the WAF
  common rule set (`NoUserAgent_HEADER` would block a call without a User-Agent); the app
  authenticates them itself. During the first Sandbox payment, check `aws-waf-logs-bafo-prod-waf`
  (us-east-1) for BLOCK entries on that path anyway (IP reputation and the rate rule still apply).
- `cache.t3.micro`, not `cache.t4g.micro`: ElastiCache has no t4g nodes in me-central-1.
- No CloudFront/ALB access logs and no VPC flow logs yet (cost); WAF logs cover blocked requests.
- AWS opens a Saudi region later: every stack takes its region from the deploy, so moving is a new
  deploy there plus a data migration (pg_dump/restore or DMS, S3 copy).
