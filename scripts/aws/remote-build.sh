#!/usr/bin/env bash
# Build a BAFO image in AWS CodeBuild (no local Docker needed).
#   scripts/aws/remote-build.sh <api|web> [--push] [--tag TAG] [--dockerfile PATH] [--build-arg K=V ...]
# Uploads the working tree (tracked + untracked, not ignored) as a zip, starts the build and
# prints the build log. Exit code 0 only when the build succeeded.
set -euo pipefail

export AWS_PROFILE="${AWS_PROFILE:-bafo}"
# Runtime region (ECR the services pull from) and build region (CodeBuild). Builds run in
# eu-central-1 (the runtime region since 2026-11-23; me-central-1 is impaired, see ENV_CONTRACT).
export AWS_REGION="${AWS_REGION:-eu-central-1}"
BUILD_REGION="${BUILD_REGION:-eu-central-1}"
PREFIX="${PREFIX:-bafo-prod}"

target="${1:?usage: remote-build.sh <api|web> [--push] [--tag TAG] [--dockerfile PATH] [--build-arg K=V]}"
shift
push=false
tag="$(git rev-parse --short HEAD)$(git diff --quiet HEAD -- || echo -dirty)"
dockerfile=""
build_args=""
while [ $# -gt 0 ]; do
  case "$1" in
    --push) push=true ;;
    --tag) tag="$2"; shift ;;
    --dockerfile) dockerfile="$2"; shift ;;
    --build-arg) build_args="$build_args --build-arg $2"; shift ;;
    *) echo "unknown option $1" >&2; exit 2 ;;
  esac
  shift
done

case "$target" in
  api) context=apps/api; dockerfile="${dockerfile:-apps/api/docker/production/Dockerfile}"; repo=bafo/api ;;
  web) context=apps/web; dockerfile="${dockerfile:-apps/web/Dockerfile}"; repo=bafo/web ;;
  *) echo "target must be api or web" >&2; exit 2 ;;
esac

account="$(aws sts get-caller-identity --query Account --output text)"
bucket="${PREFIX}-build-${account}-${BUILD_REGION}"
registry="${account}.dkr.ecr.${AWS_REGION}.amazonaws.com"
root="$(git rev-parse --show-toplevel)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

cd "$root"
git ls-files -co --exclude-standard -- "$context" | while IFS= read -r f; do
  [ -f "$f" ] && printf '%s\n' "$f"
done > "$work/files.txt"
zip -q -@ "$work/source.zip" < "$work/files.txt"
key="source/${target}-${tag}-$(date +%s).zip"
aws s3 cp --region "$BUILD_REGION" --only-show-errors "$work/source.zip" "s3://${bucket}/${key}"
echo "source: s3://${bucket}/${key} ($(du -h "$work/source.zip" | cut -f1)), tag ${tag}, push ${push}"

build_id="$(aws codebuild start-build --region "$BUILD_REGION" \
  --project-name "${PREFIX}-image-build" \
  --source-type-override S3 \
  --source-location-override "${bucket}/${key}" \
  --environment-variables-override \
    "name=DOCKERFILE,value=${dockerfile},type=PLAINTEXT" \
    "name=CONTEXT,value=${context},type=PLAINTEXT" \
    "name=ECR_REGISTRY,value=${registry},type=PLAINTEXT" \
    "name=ECR_REGION,value=${AWS_REGION},type=PLAINTEXT" \
    "name=IMAGE_URI,value=${registry}/${repo},type=PLAINTEXT" \
    "name=IMAGE_TAG,value=${tag},type=PLAINTEXT" \
    "name=PUSH,value=${push},type=PLAINTEXT" \
    "name=BUILD_ARGS,value=${build_args:- },type=PLAINTEXT" \
  --query build.id --output text)"
echo "build: ${build_id}"

status=IN_PROGRESS
poll_errors=0
while [ "$status" = "IN_PROGRESS" ]; do
  sleep 15
  # A read timeout or a throttled poll must not abort the script (set -e) while the build runs
  # on; 20 failed polls in a row (5 minutes) do.
  if status="$(aws codebuild batch-get-builds --region "$BUILD_REGION" --cli-read-timeout 30 --ids "$build_id" \
    --query 'builds[0].buildStatus' --output text)" && [ -n "$status" ]; then
    poll_errors=0
  else
    poll_errors=$((poll_errors + 1))
    [ "$poll_errors" -lt 20 ] || { echo "cannot read the status of ${build_id}" >&2; exit 1; }
    status=IN_PROGRESS
  fi
done

stream="$(aws codebuild batch-get-builds --region "$BUILD_REGION" --ids "$build_id" --query 'builds[0].logs.streamName' --output text)"
group="$(aws codebuild batch-get-builds --region "$BUILD_REGION" --ids "$build_id" --query 'builds[0].logs.groupName' --output text)"
aws logs get-log-events --region "$BUILD_REGION" --log-group-name "$group" --log-stream-name "$stream" --start-from-head \
  --query 'events[].message' --output text 2>/dev/null | tr '\t' '\n' | tail -n "${LOG_LINES:-120}"
echo "status: ${status}"
[ "$status" = "SUCCEEDED" ] && echo "image: ${registry}/${repo}:${tag}"
[ "$status" = "SUCCEEDED" ]
