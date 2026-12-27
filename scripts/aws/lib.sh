# shellcheck shell=bash
# Shared helpers for scripts/aws/*.sh (sourced, never executed). BAFO production on AWS:
# infra/aws/ENV_CONTRACT.md and docs/build/AWS_DEPLOY.md. No function prints a secret value.

set -euo pipefail

export AWS_PROFILE="${AWS_PROFILE:-bafo}"
export AWS_REGION="${AWS_REGION:-eu-central-1}"
export AWS_DEFAULT_REGION="$AWS_REGION"
export AWS_PAGER=""
PREFIX="${PREFIX:-bafo-prod}"
WAF_REGION="us-east-1" # CloudFront-scope WAF and Route 53 health check metrics live there
SES_REGION="${BAFO_SES_REGION:-eu-central-1}"             # SES region (the runtime region by default)
BACKUP_DR_REGION="${BAFO_BACKUP_DR_REGION:-eu-west-1}"    # copies of the daily backups

# Private temp directory removed on exit. bash 3.2 (macOS) hands an EXIT trap status 0 after a
# `set -u` or ${x:?} error, so a script that has a work dir and did not call script_done exits 1.
BAFO_SCRIPT_DONE=false
make_workdir() {
  work="$(mktemp -d)"
  trap '__rc=$?; rm -rf "$work"; if [ "$BAFO_SCRIPT_DONE" != true ] && [ "$__rc" -eq 0 ]; then exit 1; fi; exit "$__rc"' EXIT
}
script_done() { BAFO_SCRIPT_DONE=true; }

log() { printf '\n==> %s\n' "$*" >&2; }
note() { printf '    %s\n' "$*" >&2; }
die() { printf '\nerror: %s\n' "$*" >&2; exit 1; }

require_tools() {
  local t
  for t in "$@"; do command -v "$t" >/dev/null 2>&1 || die "$t is required"; done
}

# Stack status, NONE when the stack does not exist. Any other error (credentials, throttling)
# stops the script: "does not exist" must never be guessed, the first-deploy path depends on it.
stack_status() { # <stack> [region]
  local out
  if out="$(aws cloudformation describe-stacks --stack-name "$1" --region "${2:-$AWS_REGION}" \
    --query 'Stacks[0].StackStatus' --output text 2>&1)"; then
    printf '%s' "$out"
  elif grep -q 'does not exist' <<<"$out"; then
    printf 'NONE'
  else
    die "describe-stacks $1: $out"
  fi
}

# One output value ("" when the output is missing).
stack_output() { # <stack> <key> [region]
  local v
  v="$(aws cloudformation describe-stacks --stack-name "$1" --region "${3:-$AWS_REGION}" \
    --query "Stacks[0].Outputs[?OutputKey=='$2'].OutputValue | [0]" --output text)"
  [ "$v" = "None" ] && v=""
  printf '%s' "$v"
}

stack_param() { # <stack> <key> [region]
  local v
  v="$(aws cloudformation describe-stacks --stack-name "$1" --region "${3:-$AWS_REGION}" \
    --query "Stacks[0].Parameters[?ParameterKey=='$2'].ParameterValue | [0]" --output text)"
  [ "$v" = "None" ] && v=""
  printf '%s' "$v"
}

show_stack_failures() { # <stack> [region]
  aws cloudformation describe-stack-events --stack-name "$1" --region "${2:-$AWS_REGION}" --max-items 40 \
    --query "StackEvents[?contains(ResourceStatus, 'FAILED')].[Timestamp, LogicalResourceId, ResourceStatusReason]" \
    --output text 2>/dev/null | head -n 15 >&2 || true
}

# aws cloudformation deploy with the project tags; parameters as Key=Value arguments.
# Parameters not given keep their current value on an existing stack.
# CFN_BUCKET (optional): S3 bucket for templates over 51,200 bytes.
deploy_stack() { # <stack> <template> <region> [Key=Value ...]
  local stack="$1" template="$2" region="$3"; shift 3
  local status
  status="$(stack_status "$stack" "$region")"
  case "$status" in
    ROLLBACK_COMPLETE | ROLLBACK_FAILED)
      die "stack $stack is $status (its creation failed and nothing is left to update). Read the events, fix the cause, then delete it: aws cloudformation delete-stack --stack-name $stack --region $region" ;;
    UPDATE_ROLLBACK_FAILED | DELETE_FAILED | *_IN_PROGRESS)
      die "stack $stack is $status; resolve that first (CloudFormation console or continue-update-rollback)" ;;
  esac
  log "stack $stack ($region, ${status/NONE/new})"
  local args=(cloudformation deploy --region "$region" --stack-name "$stack" --template-file "$template"
    --no-fail-on-empty-changeset
    --capabilities CAPABILITY_IAM CAPABILITY_NAMED_IAM CAPABILITY_AUTO_EXPAND
    --tags Project=bafo Environment=production)
  # The build bucket is in AWS_REGION; CloudFormation only reads templates from its own region.
  [ -n "${CFN_BUCKET:-}" ] && [ "$region" = "$AWS_REGION" ] && args+=(--s3-bucket "$CFN_BUCKET" --s3-prefix cloudformation)
  [ $# -gt 0 ] && args+=(--parameter-overrides "$@")
  if ! aws "${args[@]}"; then
    show_stack_failures "$stack" "$region"
    die "deploy of $stack failed (events above)"
  fi
}

secret_arn() { # <name>
  aws secretsmanager describe-secret --secret-id "$1" --query ARN --output text
}

image_exists() { # <repository> <tag>
  aws ecr describe-images --repository-name "$1" --image-ids "imageTag=$2" >/dev/null 2>&1
}

# Runs a one-off Fargate task of the app stack's cluster in the public subnets with the worker
# security group, waits for it, prints its logs and returns the container's exit code (1 when the
# container never ran). Never stops the task on timeout: a migration is left to finish.
#   run_task <task-definition-arn> <container> <timeout-seconds> [overrides-json]
run_task() {
  local td="$1" container="$2" timeout="$3" overrides="${4:-}"
  local cluster subnets sg
  cluster="$(stack_output "$PREFIX-app" ClusterName)"
  subnets="$(stack_output "$PREFIX-network" PublicSubnets)"
  sg="$(stack_output "$PREFIX-network" WorkerTaskSecurityGroup)"
  [ -n "$cluster" ] && [ -n "$subnets" ] && [ -n "$sg" ] || die "stacks $PREFIX-app/$PREFIX-network are not deployed"

  local args=(ecs run-task --cluster "$cluster" --task-definition "$td" --launch-type FARGATE
    --platform-version LATEST --started-by scripts-aws --propagate-tags TASK_DEFINITION
    --network-configuration "awsvpcConfiguration={subnets=[$subnets],securityGroups=[$sg],assignPublicIp=ENABLED}"
    --output json)
  [ -n "$overrides" ] && args+=(--overrides "$overrides")
  local out task
  out="$(aws "${args[@]}")"
  task="$(python3 -c 'import json,sys; d=json.load(sys.stdin); t=d.get("tasks") or []; print(t[0]["taskArn"] if t else "")' <<<"$out")"
  if [ -z "$task" ]; then
    python3 -c 'import json,sys; [print("    ", f.get("arn",""), f.get("reason",""), f.get("detail",""), file=sys.stderr) for f in json.load(sys.stdin).get("failures",[])]' <<<"$out"
    die "run-task started nothing"
  fi
  local id="${task##*/}" start=$SECONDS status=""
  note "task $id ($container) started"
  while :; do
    status="$(aws ecs describe-tasks --cluster "$cluster" --tasks "$task" --query 'tasks[0].lastStatus' --output text)"
    [ "$status" = "STOPPED" ] && break
    if (( SECONDS - start > timeout )); then
      note "still $status after ${timeout}s; not stopped. Follow it with:"
      note "aws logs tail $(task_log_group "$td") --log-stream-name-prefix ecs/$container/$id --follow"
      return 124
    fi
    sleep 10
  done

  local group
  group="$(task_log_group "$td")"
  sleep 5 # log delivery lags the task stop by a few seconds
  log "logs of $container ($group, ecs/$container/$id)"
  aws logs filter-log-events --log-group-name "$group" --log-stream-names "ecs/$container/$id" \
    --query 'events[].[message]' --output text 2>/dev/null || note "(no log stream: the container never started)"

  local code reason
  code="$(aws ecs describe-tasks --cluster "$cluster" --tasks "$task" \
    --query "tasks[0].containers[?name=='$container'].exitCode | [0]" --output text)"
  reason="$(aws ecs describe-tasks --cluster "$cluster" --tasks "$task" \
    --query "[tasks[0].stoppedReason, tasks[0].containers[?name=='$container'].reason | [0]]" --output text)"
  if [ "$code" = "None" ] || [ -z "$code" ]; then
    note "the container did not run: $reason"
    return 1
  fi
  note "exit code $code"
  return "$code"
}

task_log_group() { # <task-definition-arn>
  aws ecs describe-task-definition --task-definition "$1" \
    --query 'taskDefinition.containerDefinitions[0].logConfiguration.options."awslogs-group"' --output text
}
