#!/usr/bin/env bash
# Set one externally issued key of bafo-prod/app (PayTabs, Moyasar, Anthropic) without echoing
# it, then optionally restart the API image services so new tasks read it (ECS injects secrets at
# task start).
#   scripts/aws/set-secret.sh [--restart] <KEY>          # prompts, input hidden
#   printf '%s' "$VALUE" | scripts/aws/set-secret.sh <KEY>   # or from stdin (CI, password manager)
#   scripts/aws/set-secret.sh [--restart] --clear <KEY>  # sets it to an empty value
# KEY: PAYTABS_PROFILE_ID, PAYTABS_SERVER_KEY, ANTHROPIC_API_KEY, MOYASAR_SECRET_KEY,
# MOYASAR_PUBLISHABLE_KEY, MOYASAR_WEBHOOK_SECRET; with
# --clear also ADMIN_SEED_PASSWORD (blank it once the first ops admin has signed in: the seed admin
# is only created while no active super admin exists, so the long-lived password then leaves
# every task). The other generated keys (APP_KEY, PASSPORT_*, REDIS_PASSWORD, REVERB_*,
# ORIGIN_VERIFY_SECRET) are refused: changing one needs a coordinated rotation (AWS_DEPLOY.md).
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=scripts/aws/lib.sh
source "$here/lib.sh"
require_tools aws python3

restart=false
clear=false
while :; do
  case "${1:-}" in
    --restart) restart=true; shift ;;
    --clear) clear=true; shift ;;
    *) break ;;
  esac
done
key="${1:-}"
case "$key" in
  PAYTABS_PROFILE_ID | PAYTABS_SERVER_KEY | ANTHROPIC_API_KEY | MOYASAR_SECRET_KEY | \
    MOYASAR_PUBLISHABLE_KEY | MOYASAR_WEBHOOK_SECRET) ;;
  ADMIN_SEED_PASSWORD) [ "$clear" = true ] || die "$key can only be cleared here: --clear $key (see --help)" ;;
  -h | --help | "") awk 'NR > 1 && /^#/ { sub(/^# ?/, ""); print; next } NR > 1 { exit }' "$0"; exit 0 ;;
  *) die "$key cannot be set here (see --help)" ;;
esac

if [ "$clear" = true ]; then
  BAFO_SECRET_VALUE=""
elif [ -t 0 ]; then
  read -r -s -p "$key (input hidden): " BAFO_SECRET_VALUE
  printf '\n' >&2
else
  BAFO_SECRET_VALUE="$(cat)"
fi
export BAFO_SECRET_VALUE

umask 077
make_workdir
aws secretsmanager get-secret-value --secret-id bafo-prod/app --query SecretString --output text >"$work/current.json"
python3 - "$key" "$work/current.json" "$work/next.json" <<'PY'
import json, os, sys
key, src, dst = sys.argv[1:4]
d = json.load(open(src))
d[key] = os.environ["BAFO_SECRET_VALUE"].strip()
json.dump(d, open(dst, "w"))
PY
unset BAFO_SECRET_VALUE
aws secretsmanager put-secret-value --secret-id bafo-prod/app --secret-string "file://$work/next.json" >/dev/null
if [ "$clear" = true ]; then note "bafo-prod/app: $key cleared"; else note "bafo-prod/app: $key updated (value not shown)"; fi

if [ "$restart" = true ]; then
  cluster="$(stack_output "$PREFIX-app" ClusterName)"
  for s in api horizon scheduler; do
    aws ecs update-service --cluster "$cluster" --service "$PREFIX-$s" --force-new-deployment >/dev/null
    note "$PREFIX-$s: new deployment started"
  done
else
  note "running tasks keep the old value until replaced: run again with --restart, or deploy"
fi
script_done
