#!/usr/bin/env bash
# Create (or update) the Amazon SNS platform applications for mobile push from local credential
# files, without printing them, then print their ARNs and the command that wires them into the
# API (PUSH_DRIVER=sns, SNS_FCM_PLATFORM_APPLICATION_ARN, SNS_APNS_PLATFORM_APPLICATION_ARN).
#
#   scripts/aws/setup-push.sh <firebase-service-account.json>
#   scripts/aws/setup-push.sh <firebase-service-account.json> \
#       --apns-key AuthKey_ABC123DEFG.p8 --apns-key-id ABC123DEFG --team-id TEAM123456 [--bundle-id sa.bafo.app]
#   scripts/aws/setup-push.sh --apns-key ... --apns-key-id ... --team-id ...      # APNs only
#
# Options:
#   --apns-sandbox      APNs development environment (platform APNS_SANDBOX, debug builds);
#                       default: production APNs (TestFlight and App Store builds)
#   --fcm-name NAME     default <prefix>-fcm  (existing: bafo-prod-fcm)
#   --apns-name NAME    default <prefix>-apns (APNS or APNS_SANDBOX)
#   --region REGION     default AWS_REGION or eu-central-1 (SNS mobile push is offered there)
#
# Names start with <prefix>- (the task role may publish only to endpoints of those applications),
# and scripts/aws/deploy.sh finds <prefix>-fcm and <prefix>-apns by name: the next deploy wires
# them in (SNS_*_PLATFORM_APPLICATION_ARN) and sets PUSH_DRIVER=sns.
#
# FCM (Android, HTTP v1 token auth): the service-account key of the Firebase project (Firebase
# console > Project settings > Service accounts > Generate new private key). APNs (iOS, token
# auth): an Apple Push Notifications key (.p8) of a paid Apple Developer account, its key id, the
# team id and the app's bundle id. An application with the same name and platform is updated in
# place (credentials rotated, its ARN and endpoints kept). Keep the credential files outside the
# repository; this script never echoes them, never puts them on a command line (they reach the
# AWS CLI through a file in a private temp directory) and deletes its copy on exit.
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=scripts/aws/lib.sh
source "$here/lib.sh"

usage() { awk 'NR > 1 && /^#/ { sub(/^# ?/, ""); print; next } NR > 1 { exit }' "$0"; }

fcm_file="" apns_key="" apns_key_id="" team_id="" bundle_id="sa.bafo.app" apns_platform="APNS"
fcm_name="" apns_name=""
while [ $# -gt 0 ]; do
  case "$1" in
    -h | --help) usage; exit 0 ;;
    --apns-key) apns_key="${2:?--apns-key needs a path}"; shift 2 ;;
    --apns-key-id) apns_key_id="${2:?--apns-key-id needs a value}"; shift 2 ;;
    --team-id) team_id="${2:?--team-id needs a value}"; shift 2 ;;
    --bundle-id) bundle_id="${2:?--bundle-id needs a value}"; shift 2 ;;
    --apns-sandbox) apns_platform="APNS_SANDBOX"; shift ;;
    --fcm-name) fcm_name="${2:?--fcm-name needs a value}"; shift 2 ;;
    --apns-name) apns_name="${2:?--apns-name needs a value}"; shift 2 ;;
    --region) export AWS_REGION="${2:?--region needs a value}" AWS_DEFAULT_REGION="$2"; shift 2 ;;
    -*) die "unknown option $1 (see --help)" ;;
    *) [ -z "$fcm_file" ] || die "one service-account file only (see --help)"; fcm_file="$1"; shift ;;
  esac
done

[ -n "$fcm_file" ] || [ -n "$apns_key" ] || { usage; die "give the Firebase service-account file, the APNs key, or both"; }
if [ -n "$apns_key" ] || [ -n "$apns_key_id" ] || [ -n "$team_id" ]; then
  [ -n "$apns_key" ] && [ -n "$apns_key_id" ] && [ -n "$team_id" ] \
    || die "APNs needs --apns-key, --apns-key-id and --team-id together"
fi
fcm_name="${fcm_name:-$PREFIX-fcm}"
apns_name="${apns_name:-$PREFIX-apns}"
for name in "$fcm_name" "$apns_name"; do
  [[ "$name" == "$PREFIX-"* ]] || die "$name: the name must start with $PREFIX- (task role policy, infra/aws/stacks/app.yml)"
  [[ "$name" =~ ^[A-Za-z0-9_.-]+$ ]] && [ "${#name}" -le 256 ] \
    || die "$name: up to 256 letters, digits, '_', '-' and '.'"
done

require_tools aws python3
umask 077
make_workdir

# Writes the attributes file for one platform application; validates the credentials and prints
# only non-secret facts about them (project id, service account e-mail, key id).
write_attributes() { # <fcm|apns> <out>
  python3 - "$@" <<'PY'
import json, os, re, sys

kind, out = sys.argv[1], sys.argv[2]
env = os.environ

def fail(message):
    print(f"\nerror: {message}", file=sys.stderr)
    sys.exit(1)

if kind == "fcm":
    path = env["BAFO_FCM_FILE"]
    try:
        with open(path, encoding="utf-8") as handle:
            account = json.load(handle)
    except (OSError, ValueError) as error:
        fail(f"{path}: not a readable JSON file ({type(error).__name__})")
    if not isinstance(account, dict) or account.get("type") != "service_account":
        fail(f"{path}: not a service-account key (\"type\": \"service_account\" expected)")
    for field in ("project_id", "private_key", "client_email"):
        if not account.get(field):
            fail(f"{path}: \"{field}\" is missing")
    attributes = {"PlatformCredential": json.dumps(account, separators=(",", ":"))}
    print(f"    Firebase project {account['project_id']}, service account {account['client_email']}", file=sys.stderr)
else:
    path = env["BAFO_APNS_KEY"]
    try:
        with open(path, encoding="utf-8") as handle:
            key = handle.read().strip()
    except (OSError, ValueError) as error:
        fail(f"{path}: not readable ({type(error).__name__})")
    if not key.startswith("-----BEGIN PRIVATE KEY-----") or not key.endswith("-----END PRIVATE KEY-----"):
        fail(f"{path}: not an APNs .p8 key (PEM \"PRIVATE KEY\" expected)")
    key_id, team, bundle = env["BAFO_APNS_KEY_ID"], env["BAFO_TEAM_ID"], env["BAFO_BUNDLE_ID"]
    if not re.fullmatch(r"[A-Z0-9]{10}", key_id):
        fail(f"--apns-key-id {key_id!r}: 10 upper-case letters or digits expected")
    if not re.fullmatch(r"[A-Z0-9]{10}", team):
        fail(f"--team-id {team!r}: 10 upper-case letters or digits expected")
    if not re.fullmatch(r"[A-Za-z0-9.-]+", bundle):
        fail(f"--bundle-id {bundle!r}: not a bundle identifier")
    attributes = {
        "PlatformCredential": key,
        "PlatformPrincipal": key_id,
        "ApplePlatformTeamID": team,
        "ApplePlatformBundleID": bundle,
    }
    print(f"    APNs key {key_id}, team {team}, bundle {bundle}", file=sys.stderr)

with open(out, "w", encoding="utf-8") as handle:
    json.dump(attributes, handle)
PY
}

# The ARN of the platform application <name> on <platform>, or "" when there is none.
find_application() { # <platform> <name>
  aws sns list-platform-applications --query 'PlatformApplications[].PlatformApplicationArn' --output text \
    | tr '\t' '\n' | grep -E ":app/$1/$2\$" || true
}

# Creates or updates one platform application; prints its ARN on stdout.
upsert_application() { # <platform> <name> <attributes-file>
  local platform="$1" name="$2" attributes="$3" arn
  arn="$(find_application "$platform" "$name")"
  if [ -n "$arn" ]; then
    aws sns set-platform-application-attributes --platform-application-arn "$arn" \
      --attributes "file://$attributes" >/dev/null
    note "updated $arn (credentials replaced, endpoints kept)"
  else
    arn="$(aws sns create-platform-application --name "$name" --platform "$platform" \
      --attributes "file://$attributes" --query PlatformApplicationArn --output text)"
    note "created $arn"
  fi
  [ "$(aws sns get-platform-application-attributes --platform-application-arn "$arn" \
    --query 'Attributes.Enabled' --output text)" = "true" ] || die "$arn is not enabled"
  printf '%s' "$arn"
}

fcm_arn="" apns_arn=""
log "SNS platform applications in $AWS_REGION (profile $AWS_PROFILE)"

if [ -n "$fcm_file" ]; then
  [ -r "$fcm_file" ] || die "$fcm_file is not readable"
  log "FCM (GCM, HTTP v1 token auth): $fcm_name"
  BAFO_FCM_FILE="$fcm_file" write_attributes fcm "$work/fcm.json"
  fcm_arn="$(upsert_application GCM "$fcm_name" "$work/fcm.json")"
  rm -f "$work/fcm.json"
fi

if [ -n "$apns_key" ]; then
  [ -r "$apns_key" ] || die "$apns_key is not readable"
  log "APNs ($apns_platform, token auth): $apns_name"
  BAFO_APNS_KEY="$apns_key" BAFO_APNS_KEY_ID="$apns_key_id" BAFO_TEAM_ID="$team_id" BAFO_BUNDLE_ID="$bundle_id" \
    write_attributes apns "$work/apns.json"
  apns_arn="$(upsert_application "$apns_platform" "$apns_name" "$work/apns.json")"
  rm -f "$work/apns.json"
fi

log "Platform application ARNs"
[ -n "$fcm_arn" ] && printf 'SNS_FCM_PLATFORM_APPLICATION_ARN=%s\n' "$fcm_arn"
[ -n "$apns_arn" ] && printf 'SNS_APNS_PLATFORM_APPLICATION_ARN=%s\n' "$apns_arn"

# deploy.sh sets PUSH_DRIVER=sns once these applications exist and the image it deploys has the
# `sns` driver (else log: an image without it would fail every push job, "Unknown push driver
# [sns]"). So wiring them in needs a deploy of an image that has the driver.
driver_file="apps/api/app/Modules/Notifications/Services/SnsPushNotifier.php"
repo="$(cd "$here/../.." && pwd)"
deployed="$(stack_output "$PREFIX-app" ImageTag 2>/dev/null || true)"
deployed_has_driver=false
if [ -n "$deployed" ] && git -C "$repo" cat-file -e "${deployed%%-dirty-*}:$driver_file" 2>/dev/null; then
  deployed_has_driver=true
fi

cat >&2 <<EOF

Next: the API reads them as SNS_FCM_PLATFORM_APPLICATION_ARN / SNS_APNS_PLATFORM_APPLICATION_ARN
(app stack parameters SnsFcmPlatformApplicationArn / SnsApnsPlatformApplicationArn). deploy.sh
finds $PREFIX-fcm and $PREFIX-apns by name and then sets PUSH_DRIVER=sns when the image it deploys
has the sns driver (BAFO_SNS_FCM_ARN, BAFO_SNS_APNS_ARN and BAFO_PUSH_DRIVER override that).
EOF
if [ "$deployed_has_driver" = true ]; then
  cat >&2 <<EOF
The deployed image bafo/api:$deployed has the sns push driver, so a config-only deploy wires them in:

  scripts/aws/deploy.sh --skip-build --tag $deployed
EOF
else
  cat >&2 <<EOF
The deployed image (bafo/api:${deployed:-none}) does not have the sns push driver ($driver_file),
or its commit is unknown here: with PUSH_DRIVER=sns every push job would fail. Wire them in with a
normal deploy, which builds the current checkout (it must contain $driver_file):

  scripts/aws/deploy.sh

Until then deploy.sh keeps PUSH_DRIVER=log for an older image by itself.
EOF
fi
cat >&2 <<EOF

Check after the rollout: register a device from the app, then
  aws sns list-endpoints-by-platform-application --profile $AWS_PROFILE --region $AWS_REGION \\
    --platform-application-arn <application ARN> --query 'Endpoints[].Attributes.Enabled'
and watch the push log lines: aws logs tail /ecs/$PREFIX/horizon --follow --filter-pattern push.
EOF
script_done
