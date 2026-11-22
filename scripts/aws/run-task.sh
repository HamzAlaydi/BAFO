#!/usr/bin/env bash
# One-off artisan command in production (ROLE=artisan task definition of bafo-prod-app, the image
# the services run), in the public subnets with the worker security group. Prints the logs and
# exits with the command's exit code.
#   scripts/aws/run-task.sh [--timeout SECONDS] [--env NAME=VALUE ...] <artisan arguments...>
# Examples:
#   scripts/aws/run-task.sh migrate:status
#   scripts/aws/run-task.sh horizon:status
#   scripts/aws/run-task.sh tinker --execute='echo \App\Modules\Admin\Models\Admin::count();'
#   scripts/aws/run-task.sh --env DB_HOST=<restored-endpoint> migrate:status   # restore drill
# The arguments are visible in the ECS task details and CloudTrail: never pass a secret.
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=scripts/aws/lib.sh
source "$here/lib.sh"
require_tools aws python3

timeout=1800
env_overrides=()
while [ $# -gt 0 ]; do
  case "$1" in
    --timeout) [ $# -ge 2 ] || die "--timeout needs seconds"; timeout="$2"; shift 2 ;;
    --env) [[ "${2:-}" == [A-Z_]*=* ]] || die "--env needs NAME=VALUE"; env_overrides+=("$2"); shift 2 ;;
    -h | --help) awk 'NR > 1 && /^#/ { sub(/^# ?/, ""); print; next } NR > 1 { exit }' "$0"; exit 0 ;;
    --) shift; break ;;
    *) break ;;
  esac
done
[ $# -gt 0 ] || die "usage: run-task.sh [--timeout SECONDS] [--env NAME=VALUE ...] <artisan arguments...>"

td="$(stack_output "$PREFIX-app" ArtisanTaskDefinitionArn)"
[ -n "$td" ] || die "stack $PREFIX-app has no ArtisanTaskDefinitionArn (deploy it first)"
# The container command is passed to the image entrypoint, which runs `php artisan "$@"` for
# ROLE=artisan (ENV_CONTRACT.md).
overrides="$(python3 -c '
import json, sys
n = int(sys.argv[1]); env = sys.argv[2:2 + n]; cmd = sys.argv[2 + n:]
c = {"name": "artisan", "command": cmd}
if env:
    c["environment"] = [{"name": e.split("=", 1)[0], "value": e.split("=", 1)[1]} for e in env]
print(json.dumps({"containerOverrides": [c]}))' "${#env_overrides[@]}" ${env_overrides[@]+"${env_overrides[@]}"} "$@")"

log "artisan $* (task definition ${td##*/})"
rc=0
run_task "$td" artisan "$timeout" "$overrides" || rc=$?
exit "$rc"
