#!/usr/bin/env bash
# Deploy BAFO production to AWS (docs/build/AWS_DEPLOY.md, infra/aws/ENV_CONTRACT.md).
#   scripts/aws/deploy.sh [--skip-build] [--tag TAG]
#
# Order (each step is idempotent; re-running after a failure continues where it stopped):
#   1. secrets      scripts/aws/bootstrap-secrets.sh (adds missing keys only)
#   2. waf          bafo-prod-waf      (us-east-1, CLOUDFRONT scope)
#   3. network      bafo-prod-network  (VPC, security groups, ALB + listener)
#   4. data         bafo-prod-data     (RDS, Valkey, files bucket)
#   5. cdn          bafo-prod-cdn      (CloudFront web/api/ws -> ALB; needs the ALB DNS name)
#      data again   only the first time: opens public/ of the bucket to the new api distribution
#   6. images       scripts/aws/remote-build.sh api|web --push --tag TAG (CodeBuild), then ECR check
#   7. migrate      first deploy: app stack created with 0 tasks (Bootstrap=true); later: a migrate
#                   task definition revision with the new image. One-off task, logs, exit code.
#   8. app          bafo-prod-app with ImageTag=TAG (needs the CloudFront hosts), services stable
#   9. operations   bafo-prod-backup-dr (DR vault, BAFO_BACKUP_DR_REGION), bafo-prod-ops (AWS Backup
#                   plan + dashboard), bafo-prod-health (Route 53 health checks, us-east-1),
#                   bafo-prod-mail (SES configuration set, SES region)
#
# --skip-build  deploy images that are already in ECR (--tag, default: the current commit)
# --tag TAG     image tag (default: short commit, plus -dirty-<UTC time> for uncommitted changes)
#
# Environment (all optional except BAFO_ADMIN_EMAIL on the first deploy; later runs keep the
# values of the previous deploy for whatever is not set):
#   BAFO_ADMIN_EMAIL   ops admin e-mail (ADMIN_SEED_EMAIL)
#   BAFO_MAIL_FROM     MAIL_FROM_ADDRESS (first deploy default no-reply@bafo.sa)
#   BAFO_MAIL_MAILER   log | ses        BAFO_SES_REGION  (default eu-central-1)
#   BAFO_WEB_HOST, BAFO_API_HOST, BAFO_WS_HOST   public hosts (default: the current ones, on the
#                      first deploy the CloudFront domains)
#   BAFO_CERTIFICATE_ARN  ACM certificate (us-east-1) for the CloudFront aliases
#                      BAFO_WEB_ALIASES, BAFO_API_ALIASES, BAFO_WS_ALIASES (default: the
#                      BAFO_*_HOST values), e.g. bafo.sa,www.bafo.sa / api.bafo.sa / ws.bafo.sa
#   BAFO_INDEXABLE     true on the real domain only
#   BAFO_SELLER_NAME_AR, BAFO_SELLER_NAME_EN, BAFO_SELLER_VAT_NUMBER, BAFO_SELLER_CR_NUMBER,
#   BAFO_SELLER_ADDRESS  seller on ZATCA tax invoices (name AR, VAT number and address are required;
#                      until they are set, invoices are held as pending)
#   BAFO_WAF_RATE_LIMIT  requests per IP per 5 minutes (waf stack)
#   BAFO_WAF_AUTH_RATE_LIMIT  sign-in POSTs per IP per 5 minutes (waf stack, default 100)
#   BAFO_ALERT_EMAIL   subscribes this address to every alert topic (app, backup, security,
#                      health, mail; AWS sends one confirmation e-mail per topic)
#   BAFO_PAYMENTS_ALLOW_TEST_MODE  true lets a PayTabs test profile take test-card payments
#                      (an end-to-end test on this stack); the stack keeps the last value, so
#                      deploy again with false before launch
#   BAFO_AI_DRIVER     bedrock (template default) | anthropic | disabled;
#                      BAFO_AI_BEDROCK_REGION (default eu-central-1), BAFO_AI_BEDROCK_MODEL
#   BAFO_ASSISTANT_DRIVER  mantle (template default) | disabled: «مساعد بافو», the in-product help
#                      assistant; BAFO_ASSISTANT_MODEL (default qwen.qwen3-235b-a22b-2507, Bedrock Mantle)
#   BAFO_PUSH_DRIVER   log | sns (default: sns when an SNS platform application exists and the
#                      image has the sns driver, else log)
#   BAFO_SNS_FCM_ARN, BAFO_SNS_APNS_ARN  platform applications (default: looked up by name,
#                      <PREFIX>-fcm (GCM) and <PREFIX>-apns (APNS or APNS_SANDBOX), in AWS_REGION;
#                      names must start with <PREFIX>-: the task role publishes only to their endpoints)
#   BAFO_MALWARE_SCANNING  enabled (default) | disabled: GuardDuty Malware Protection for S3
#   BAFO_BACKUP_DR_REGION  region of the backup copies (default eu-west-1; must differ from AWS_REGION)
#   BAFO_BACKUP_RETENTION_DAYS  days each daily backup is kept (default 35)
#   BAFO_SENDER_DOMAIN SES domain identity with Easy DKIM (mail stack), e.g. bafo.sa
#   AWS_PROFILE (default bafo), AWS_REGION (default eu-central-1), PREFIX (default bafo-prod: the
#                      stack names; resource names in the templates assume it, ENV_CONTRACT.md)
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=scripts/aws/lib.sh
source "$here/lib.sh"

skip_build=false
tag=""
while [ $# -gt 0 ]; do
  case "$1" in
    --skip-build) skip_build=true ;;
    --tag) [ $# -ge 2 ] || die "--tag needs a value"; tag="$2"; shift ;;
    -h | --help) awk 'NR > 1 && /^#/ { sub(/^# ?/, ""); print; next } NR > 1 { exit }' "$0"; exit 0 ;;
    *) die "unknown option $1 (see --help)" ;;
  esac
  shift
done

require_tools aws git python3 openssl zip
root="$(git -C "$here" rev-parse --show-toplevel)"
cd "$root"
stacks="infra/aws/stacks"
make_workdir

if [ -z "$tag" ]; then
  tag="$(git rev-parse --short HEAD)"
  if [ -n "$(git status --porcelain -- apps/api apps/web)" ]; then
    tag="${tag}-dirty-$(date -u +%Y%m%d%H%M%S)"
  fi
fi
[[ "$tag" =~ ^[A-Za-z0-9_.-]{1,128}$ ]] || die "invalid image tag: $tag"

account="$(aws sts get-caller-identity --query Account --output text)"
log "BAFO production deploy: account $account, region $AWS_REGION, prefix $PREFIX, image tag $tag"
case "$tag" in *-dirty-*) note "uncommitted changes in apps/api or apps/web are part of this build" ;; esac
# Preflight: fail before touching anything.
app_status="$(stack_status "$PREFIX-app")"
case "$app_status" in
  NONE) [ -n "${BAFO_ADMIN_EMAIL:-}" ] || die "first deploy: set BAFO_ADMIN_EMAIL (ops admin e-mail, ADMIN_SEED_EMAIL)" ;;
  ROLLBACK_COMPLETE | ROLLBACK_FAILED | UPDATE_ROLLBACK_FAILED | DELETE_FAILED | *_IN_PROGRESS)
    show_stack_failures "$PREFIX-app"
    die "stack $PREFIX-app is $app_status. A failed first creation (ROLLBACK_COMPLETE) holds no data: delete it (aws cloudformation delete-stack --stack-name $PREFIX-app) and run again" ;;
esac
[ "$(stack_status "$PREFIX-build")" != "NONE" ] || die "stack $PREFIX-build is not deployed in $AWS_REGION (infra/aws/stacks/build.yml)"
if [ "$skip_build" = true ]; then
  image_exists bafo/api "$tag" || die "bafo/api:$tag is not in ECR ($AWS_REGION); build it or pass --tag"
  image_exists bafo/web "$tag" || die "bafo/web:$tag is not in ECR ($AWS_REGION); build it or pass --tag"
fi

# ---------------------------------------------------------------- 1. secrets
"$here/bootstrap-secrets.sh"
app_secret_arn="$(secret_arn bafo-prod/app)"
db_secret_arn="$(secret_arn bafo-prod/db)"

# ---------------------------------------------------------------- 2. waf (us-east-1)
waf_params=()
[ -n "${BAFO_WAF_RATE_LIMIT:-}" ] && waf_params+=("RateLimit=$BAFO_WAF_RATE_LIMIT")
[ -n "${BAFO_WAF_AUTH_RATE_LIMIT:-}" ] && waf_params+=("AuthRateLimit=$BAFO_WAF_AUTH_RATE_LIMIT")
deploy_stack "$PREFIX-waf" "$stacks/waf.yml" "$WAF_REGION" ${waf_params[@]+"${waf_params[@]}"}
web_acl_arn="$(stack_output "$PREFIX-waf" WebAclArn "$WAF_REGION")"
[ -n "$web_acl_arn" ] || die "no WebAclArn output on $PREFIX-waf"

# ---------------------------------------------------------------- 3. network
prefix_list="$(aws ec2 describe-managed-prefix-lists \
  --filters Name=prefix-list-name,Values=com.amazonaws.global.cloudfront.origin-facing \
  --query 'PrefixLists[0].PrefixListId' --output text)"
[[ "$prefix_list" == pl-* ]] || die "CloudFront origin-facing prefix list not found in $AWS_REGION"
deploy_stack "$PREFIX-network" "$stacks/network.yml" "$AWS_REGION" "CloudFrontPrefixListId=$prefix_list"

# ---------------------------------------------------------------- 4. data
distribution_arn=""
if [ "$(stack_status "$PREFIX-cdn")" != "NONE" ]; then
  distribution_arn="$(stack_output "$PREFIX-cdn" ApiDistributionArn)"
fi
data_params=("NetworkStack=$PREFIX-network" "BackupRoleName=$PREFIX-backup")
[ -n "$distribution_arn" ] && data_params+=("PublicFilesDistributionArn=$distribution_arn")
[ -n "${BAFO_MALWARE_SCANNING:-}" ] && data_params+=("MalwareScanning=$BAFO_MALWARE_SCANNING")
deploy_stack "$PREFIX-data" "$stacks/data.yml" "$AWS_REGION" "${data_params[@]}"

# ---------------------------------------------------------------- 5. cdn
cdn_params=("WebAclArn=$web_acl_arn" "NetworkStack=$PREFIX-network" "DataStack=$PREFIX-data")
if [ -n "${BAFO_CERTIFICATE_ARN:-}" ]; then
  # Real domain: CloudFront aliases with the us-east-1 ACM certificate (AWS_DEPLOY.md).
  web_aliases="${BAFO_WEB_ALIASES:-${BAFO_WEB_HOST:-}}"
  api_aliases="${BAFO_API_ALIASES:-${BAFO_API_HOST:-}}"
  ws_aliases="${BAFO_WS_ALIASES:-${BAFO_WS_HOST:-}}"
  [ -n "$web_aliases" ] && [ -n "$api_aliases" ] && [ -n "$ws_aliases" ] ||
    die "BAFO_CERTIFICATE_ARN needs the aliases: BAFO_WEB_ALIASES/BAFO_API_ALIASES/BAFO_WS_ALIASES (or BAFO_*_HOST)"
  cdn_params+=("CertificateArn=$BAFO_CERTIFICATE_ARN" "WebAliases=$web_aliases" "ApiAliases=$api_aliases" "WsAliases=$ws_aliases")
fi
deploy_stack "$PREFIX-cdn" "$stacks/cdn.yml" "$AWS_REGION" "${cdn_params[@]}"
new_distribution_arn="$(stack_output "$PREFIX-cdn" ApiDistributionArn)"
if [ "$new_distribution_arn" != "$distribution_arn" ]; then
  deploy_stack "$PREFIX-data" "$stacks/data.yml" "$AWS_REGION" "PublicFilesDistributionArn=$new_distribution_arn"
fi
# Public hosts: BAFO_*_HOST when set, else the ones the app runs with now (so a real domain stays
# once configured), else the CloudFront domains (first deploy).
current_host() { # <app parameter> <cdn output>
  local v=""
  [ "$app_status" != "NONE" ] && v="$(stack_param "$PREFIX-app" "$1")"
  [ -n "$v" ] || v="$(stack_output "$PREFIX-cdn" "$2")"
  printf '%s' "$v"
}
web_host="${BAFO_WEB_HOST:-$(current_host WebHost WebDomain)}"
api_host="${BAFO_API_HOST:-$(current_host ApiHost ApiDomain)}"
ws_host="${BAFO_WS_HOST:-$(current_host WsHost WsDomain)}"
note "hosts: web $web_host, api $api_host, ws $ws_host"

# ---------------------------------------------------------------- 6. images
wait_for_images() {
  local i
  for i in $(seq 1 30); do
    if image_exists bafo/api "$tag" && image_exists bafo/web "$tag"; then return 0; fi
    sleep 10
  done
  return 1
}

if [ "$skip_build" = true ]; then
  log "images: using bafo/api:$tag and bafo/web:$tag from ECR (checked in preflight)"
else
  log "images: building api and web in CodeBuild (in parallel, several minutes)"
  # Refresh the CLI credentials once, then stagger the two builds: two processes refreshing an
  # `aws login` session at the same moment fail with CreateOAuth2Token ValidationException.
  aws sts get-caller-identity >/dev/null
  LOG_LINES="${LOG_LINES:-60}" "$here/remote-build.sh" api --push --tag "$tag" >"$work/build-api.log" 2>&1 &
  api_pid=$!
  sleep 20
  LOG_LINES="${LOG_LINES:-60}" "$here/remote-build.sh" web --push --tag "$tag" >"$work/build-web.log" 2>&1 &
  web_pid=$!
  api_ok=true; web_ok=true
  wait "$api_pid" || api_ok=false
  wait "$web_pid" || web_ok=false
  for target in api web; do
    printf '\n----- build %s -----\n' "$target" >&2
    cat "$work/build-$target.log" >&2
  done
  [ "$api_ok" = true ] || die "api image build failed (log above)"
  [ "$web_ok" = true ] || die "web image build failed (log above)"
  wait_for_images || die "images $tag not visible in ECR $AWS_REGION after 5 minutes"
fi
note "bafo/api:$tag and bafo/web:$tag are in ECR"

# ---------------------------------------------------------------- 7. app stack, migrate
CFN_BUCKET="$(stack_output "$PREFIX-build" SourceBucket)"
[ -n "$CFN_BUCKET" ] || die "stack $PREFIX-build (build bucket) is not deployed in $AWS_REGION"
export CFN_BUCKET
log "packaging app.yml (nested app-role.yml -> s3://$CFN_BUCKET/cloudformation/)"
aws cloudformation package --template-file "$stacks/app.yml" --s3-bucket "$CFN_BUCKET" \
  --s3-prefix cloudformation --output-template-file "$work/app.packaged.yml" >/dev/null

app_params=("Prefix=$PREFIX" "ApiHost=$api_host" "WebHost=$web_host" "WsHost=$ws_host"
  "AppSecretArn=$app_secret_arn" "DbSecretArn=$db_secret_arn")
add_param() { [ -n "${2:-}" ] && app_params+=("$1=$2") || true; }
add_param MailMailer "${BAFO_MAIL_MAILER:-}"
add_param SesRegion "${BAFO_SES_REGION:-}"
add_param Indexable "${BAFO_INDEXABLE:-}"
add_param SellerNameAr "${BAFO_SELLER_NAME_AR:-}"
add_param SellerNameEn "${BAFO_SELLER_NAME_EN:-}"
add_param SellerVatNumber "${BAFO_SELLER_VAT_NUMBER:-}"
add_param SellerCrNumber "${BAFO_SELLER_CR_NUMBER:-}"
add_param SellerAddress "${BAFO_SELLER_ADDRESS:-}"
add_param AiDriver "${BAFO_AI_DRIVER:-}"
add_param BedrockRegion "${BAFO_AI_BEDROCK_REGION:-}"
add_param BedrockModel "${BAFO_AI_BEDROCK_MODEL:-}"
add_param AlertEmail "${BAFO_ALERT_EMAIL:-}"
add_param PaymentsAllowTestMode "${BAFO_PAYMENTS_ALLOW_TEST_MODE:-}"
add_param AssistantDriver "${BAFO_ASSISTANT_DRIVER:-}"
add_param AssistantModel "${BAFO_ASSISTANT_MODEL:-}"

# Mobile push (SNS): explicit ARN, else the platform application named <PREFIX>-fcm / -apns in this
# region (scripts/aws/setup-push.sh), else what the stack has. PUSH_DRIVER follows unless set.
platform_app() { # <ARN suffix regex> -> ARN or ""
  aws sns list-platform-applications --query 'PlatformApplications[].PlatformApplicationArn' \
    --output text | tr '\t' '\n' | grep -E ":app/$1\$" | head -n 1 || true
}
check_platform_arn() { # <arn> <expected platform regex>
  [[ "$1" =~ ^arn:aws[a-z-]*:sns:([a-z0-9-]+):[0-9]{12}:app/($2)/(.+)$ ]] || die "not an SNS $2 platform application ARN: $1"
  [ "${BASH_REMATCH[1]}" = "$AWS_REGION" ] || die "$1 is not in $AWS_REGION (SNS_REGION is the stack region)"
  [[ "${BASH_REMATCH[3]}" == "$PREFIX-"* ]] || die "$1: the name must start with $PREFIX- (task role policy)"
}
fcm_arn="${BAFO_SNS_FCM_ARN:-$(platform_app "GCM/$PREFIX-fcm")}"
apns_arn="${BAFO_SNS_APNS_ARN:-$(platform_app "APNS(_SANDBOX)?/$PREFIX-apns")}"
if [ "$app_status" != "NONE" ]; then
  [ -n "$fcm_arn" ] || fcm_arn="$(stack_param "$PREFIX-app" SnsFcmPlatformApplicationArn)"
  [ -n "$apns_arn" ] || apns_arn="$(stack_param "$PREFIX-app" SnsApnsPlatformApplicationArn)"
fi
[ -z "$fcm_arn" ] || check_platform_arn "$fcm_arn" GCM
[ -z "$apns_arn" ] || check_platform_arn "$apns_arn" 'APNS|APNS_SANDBOX'
# An API image without the sns driver fails every push job with PUSH_DRIVER=sns ("Unknown push
# driver [sns]"), e.g. a rollback with --skip-build --tag <older tag>. The driver must be provably
# in the image: the checkout being built, or the tag's commit (a -dirty- tag counts as its base
# commit). Otherwise push stays log unless BAFO_PUSH_DRIVER says sns.
sns_driver_file="apps/api/app/Modules/Notifications/Services/SnsPushNotifier.php"
image_has_sns_driver() {
  if [ "$skip_build" = false ]; then
    [ -f "$sns_driver_file" ]
  else
    git cat-file -e "${tag%%-dirty-*}:$sns_driver_file" 2>/dev/null
  fi
}
push_driver="${BAFO_PUSH_DRIVER:-}"
if [ -z "$push_driver" ]; then
  if [ -z "$fcm_arn" ] && [ -z "$apns_arn" ]; then
    push_driver=log
  elif image_has_sns_driver; then
    push_driver=sns
  else
    push_driver=log
    note "bafo/api:$tag has no sns push driver ($sns_driver_file not in ${tag%%-dirty-*}): PUSH_DRIVER=log (BAFO_PUSH_DRIVER=sns overrides)"
  fi
fi
app_params+=("PushDriver=$push_driver" "SnsFcmPlatformApplicationArn=$fcm_arn" "SnsApnsPlatformApplicationArn=$apns_arn")
note "push: PUSH_DRIVER=$push_driver, FCM ${fcm_arn:-none}, APNs ${apns_arn:-none}"
if [ "$app_status" = "NONE" ]; then
  [ -n "${BAFO_ADMIN_EMAIL:-}" ] || die "first deploy: set BAFO_ADMIN_EMAIL (ops admin e-mail, ADMIN_SEED_EMAIL)"
  add_param AdminEmail "$BAFO_ADMIN_EMAIL"
  add_param MailFromAddress "${BAFO_MAIL_FROM:-no-reply@bafo.sa}"
  # Services exist but run nothing until the database is migrated.
  log "first deploy: app stack with 0 tasks (Bootstrap=true)"
  deploy_stack "$PREFIX-app" "$work/app.packaged.yml" "$AWS_REGION" "${app_params[@]}" \
    "ImageTag=$tag" "Bootstrap=true"
else
  add_param AdminEmail "${BAFO_ADMIN_EMAIL:-}"
  add_param MailFromAddress "${BAFO_MAIL_FROM:-}"
fi

# The migrate task definition of the stack, with the new image. The other settings (environment,
# roles) are those currently deployed; the app stack update below brings the new ones.
base_td="$(stack_output "$PREFIX-app" MigrateTaskDefinitionArn)"
[ -n "$base_td" ] || die "no MigrateTaskDefinitionArn output on $PREFIX-app"
aws ecs describe-task-definition --task-definition "$base_td" --include TAGS --output json >"$work/td.json"
migrate_td="$(python3 - "$work/td.json" "$work/td-new.json" "$tag" <<'PY'
import json, sys
src, dst, tag = sys.argv[1:4]
d = json.load(open(src)); td = d["taskDefinition"]
c = td["containerDefinitions"][0]
repo, _, current = c["image"].rpartition(":")
if current == tag:
    print(td["taskDefinitionArn"]); sys.exit(0)
c["image"] = f"{repo}:{tag}"
keep = ["family", "taskRoleArn", "executionRoleArn", "networkMode", "containerDefinitions", "volumes",
        "placementConstraints", "requiresCompatibilities", "cpu", "memory", "runtimePlatform", "ephemeralStorage"]
out = {k: td[k] for k in keep if k in td}
tags = [t for t in d.get("tags", []) if not t["key"].startswith("aws:")]
if tags: out["tags"] = tags
json.dump(out, open(dst, "w"))
print("")
PY
)"
registered=""
if [ -z "$migrate_td" ]; then
  migrate_td="$(aws ecs register-task-definition --cli-input-json "file://$work/td-new.json" \
    --query taskDefinition.taskDefinitionArn --output text)"
  registered="$migrate_td"
fi

log "migrate (bafo/api:$tag): migrate --force --isolated=1, platform:bootstrap --isolated=1, billing:check-einvoicing"
migrate_rc=0
run_task "$migrate_td" migrate "${MIGRATE_TIMEOUT:-1800}" || migrate_rc=$?
if [ -n "$registered" ] && [ "$migrate_rc" -ne 124 ]; then
  aws ecs deregister-task-definition --task-definition "$registered" >/dev/null || true
fi
[ "$migrate_rc" -eq 0 ] || die "migration failed (exit $migrate_rc): nothing was rolled out; the services still run $(stack_param "$PREFIX-app" ImageTag). 'already running' in the log: another migrate task holds the lock, or a killed one left it (apps/api/docker/production/README.md, Migrations)"

# ---------------------------------------------------------------- 8. app
deploy_stack "$PREFIX-app" "$work/app.packaged.yml" "$AWS_REGION" "${app_params[@]}" \
  "ImageTag=$tag" "Bootstrap=false"

cluster="$(stack_output "$PREFIX-app" ClusterName)"
read -r -a services <<<"$(stack_output "$PREFIX-app" ServiceNames)"
# api and web have no DesiredCount in the template (autoscaled): after the Bootstrap=true creation
# they stay at 0 until their scalable target (MinCapacity 2) raises them, which may lag the stack
# update. A service at 0 tasks counts as stable, so wait for that first.
idle=""
for _ in $(seq 1 24); do
  idle="$(aws ecs describe-services --cluster "$cluster" --services "${services[@]}" \
    --query 'services[?desiredCount==`0`].serviceName' --output text)"
  [ -z "$idle" ] && break
  sleep 5
done
[ -z "$idle" ] || die "still 0 desired tasks after 2 minutes: $idle (aws application-autoscaling describe-scalable-targets --service-namespace ecs)"
log "waiting for ${services[*]} to be stable"
aws ecs wait services-stable --cluster "$cluster" --services "${services[@]}"
aws ecs describe-services --cluster "$cluster" --services "${services[@]}" \
  --query 'services[].[serviceName, runningCount, desiredCount, taskDefinition]' --output text |
  sed 's/^/    /' >&2

log "deployed bafo/api:$tag and bafo/web:$tag"

# ---------------------------------------------------------------- 9. operations
alert_params=()
[ -n "${BAFO_ALERT_EMAIL:-}" ] && alert_params+=("AlertEmail=$BAFO_ALERT_EMAIL")

# Backups: the DR vault first (other region), then the plan that copies into it.
deploy_stack "$PREFIX-backup-dr" "$stacks/backup-dr.yml" "$BACKUP_DR_REGION" "Prefix=$PREFIX"
dr_vault_arn="$(stack_output "$PREFIX-backup-dr" VaultArn "$BACKUP_DR_REGION")"
[ -n "$dr_vault_arn" ] || die "no VaultArn output on $PREFIX-backup-dr ($BACKUP_DR_REGION)"
ops_params=("Prefix=$PREFIX" "NetworkStack=$PREFIX-network" "DataStack=$PREFIX-data" "DrVaultArn=$dr_vault_arn"
  "WebDistributionId=$(stack_output "$PREFIX-cdn" WebDistributionId)"
  "ApiDistributionId=$(stack_output "$PREFIX-cdn" ApiDistributionId)"
  "WsDistributionId=$(stack_output "$PREFIX-cdn" WsDistributionId)"
  "ApiTargetGroupFullName=$(stack_output "$PREFIX-app" ApiTargetGroupFullName)"
  "WebTargetGroupFullName=$(stack_output "$PREFIX-app" WebTargetGroupFullName)"
  "ReverbTargetGroupFullName=$(stack_output "$PREFIX-app" ReverbTargetGroupFullName)")
[ -n "${BAFO_BACKUP_RETENTION_DAYS:-}" ] && ops_params+=("RetentionDays=$BAFO_BACKUP_RETENTION_DAYS")
deploy_stack "$PREFIX-ops" "$stacks/ops.yml" "$AWS_REGION" "${ops_params[@]}" ${alert_params[@]+"${alert_params[@]}"}

# External health checks of the public hosts (Route 53 metrics are in us-east-1).
deploy_stack "$PREFIX-health" "$stacks/health.yml" "$WAF_REGION" \
  "Prefix=$PREFIX" "WebHost=$web_host" "ApiHost=$api_host" "WsHost=$ws_host" ${alert_params[@]+"${alert_params[@]}"}

# SES configuration set (and the domain identity once BAFO_SENDER_DOMAIN is set), where the app sends.
mail_region="${BAFO_SES_REGION:-$(stack_param "$PREFIX-app" SesRegion)}"
mail_region="${mail_region:-eu-central-1}"
mail_params=("Prefix=$PREFIX")
[ -n "${BAFO_SENDER_DOMAIN:-}" ] && mail_params+=("SenderDomain=$BAFO_SENDER_DOMAIN")
deploy_stack "$PREFIX-mail" "$stacks/mail.yml" "$mail_region" "${mail_params[@]}" ${alert_params[@]+"${alert_params[@]}"}
dkim="$(aws cloudformation describe-stacks --stack-name "$PREFIX-mail" --region "$mail_region" \
  --query "Stacks[0].Outputs[?starts_with(OutputKey, 'Dkim') || starts_with(OutputKey, 'MailFrom') || OutputKey=='DmarcRecord'].OutputValue" \
  --output text | tr '\t' '\n')"

cat <<EOF
    web   https://$web_host
    api   https://$api_host   (ops panel /admin, health /up)
    ws    wss://$ws_host
    dashboard  $(stack_output "$PREFIX-ops" DashboardUrl)
    alert topics (subscribe once with BAFO_ALERT_EMAIL, or aws sns subscribe; docs/build/AWS_DEPLOY.md):
      $(stack_output "$PREFIX-app" AlertsTopicArn)
      $(stack_output "$PREFIX-ops" BackupAlertsTopicArn)
      $(stack_output "$PREFIX-ops" SecurityAlertsTopicArn)
      $(stack_output "$PREFIX-health" HealthAlertsTopicArn "$WAF_REGION")
      $(stack_output "$PREFIX-mail" MailAlertsTopicArn "$mail_region")
EOF
if [ -n "$dkim" ]; then
  printf '    DNS records for the SES domain (publish them once):\n' >&2
  printf '%s\n' "$dkim" | sed 's/^/      /' >&2
fi
script_done
