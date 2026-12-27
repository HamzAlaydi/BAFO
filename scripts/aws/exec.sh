#!/usr/bin/env bash
# Interactive shell (or one command) inside a running production container through ECS Exec.
# Needs the AWS Session Manager plugin locally:
#   https://docs.aws.amazon.com/systems-manager/latest/userguide/session-manager-working-with-install-plugin.html
#   scripts/aws/exec.sh [api|web|reverb|horizon|scheduler] [command...]
# Examples:
#   scripts/aws/exec.sh                       # /bin/sh in an api task
#   scripts/aws/exec.sh horizon php artisan horizon:status
# Every session is recorded by ECS (CloudTrail ExecuteCommand). Prefer run-task.sh for anything
# that changes data: it leaves a task with its own log stream.
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=scripts/aws/lib.sh
source "$here/lib.sh"

service="${1:-api}"
[ $# -gt 0 ] && shift
case "$service" in
  api | web | reverb | horizon | scheduler) ;;
  -h | --help) awk 'NR > 1 && /^#/ { sub(/^# ?/, ""); print; next } NR > 1 { exit }' "$0"; exit 0 ;;
  *) die "service must be api, web, reverb, horizon or scheduler" ;;
esac
command="${*:-/bin/sh}"
require_tools aws session-manager-plugin

cluster="$(stack_output "$PREFIX-app" ClusterName)"
[ -n "$cluster" ] || die "stack $PREFIX-app is not deployed"
task="$(aws ecs list-tasks --cluster "$cluster" --service-name "$PREFIX-$service" --desired-status RUNNING \
  --query 'taskArns[0]' --output text)"
[ -n "$task" ] && [ "$task" != "None" ] || die "no running task for $PREFIX-$service"

log "$PREFIX-$service task ${task##*/}: $command"
# The container is named after the role (app.yml / app-role.yml).
exec aws ecs execute-command --cluster "$cluster" --task "$task" --container "$service" \
  --interactive --command "$command"
