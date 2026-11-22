#!/usr/bin/env bash
# Set one externally issued key of bafo-prod/app (Moyasar, Anthropic) without echoing it, then
# optionally restart the API image services so new tasks read it (ECS injects secrets at task start).
#   scripts/aws/set-secret.sh [--restart] <KEY>          # prompts, input hidden
#   printf '%s' "$VALUE" | scripts/aws/set-secret.sh <KEY>   # or from stdin (CI, password manager)
# KEY: ANTHROPIC_API_KEY, MOYASAR_SECRET_KEY, MOYASAR_PUBLISHABLE_KEY, MOYASAR_WEBHOOK_SECRET.
# The generated keys (APP_KEY, PASSPORT_*, REDIS_PASSWORD, REVERB_*, ORIGIN_VERIFY_SECRET,
# ADMIN_SEED_PASSWORD) are refused: changing one needs a coordinated rotation (AWS_DEPLOY.md).
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=scripts/aws/lib.sh
source "$here/lib.sh"
require_tools aws python3

restart=false
[ "${1:-}" = "--restart" ] && { restart=true; shift; }
key="${1:-}"
case "$key" in
  ANTHROPIC_API_KEY | MOYASAR_SECRET_KEY | MOYASAR_PUBLISHABLE_KEY | MOYASAR_WEBHOOK_SECRET) ;;
  -h | --help | "") awk 'NR > 1 && /^#/ { sub(/^# ?/, ""); print; next } NR > 1 { exit }' "$0"; exit 0 ;;
  *) die "$key cannot be set here (see --help)" ;;
esac

if [ -t 0 ]; then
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
note "bafo-prod/app: $key updated (value not shown)"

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
