#!/usr/bin/env bash
# Read-only check of every CloudFormation template in infra/aws/stacks: strict YAML (ruby), size within
# the 51,200-byte template body limit and `aws cloudformation validate-template` in the stack's region, plus the
# local test of the CloudFront Function in cdn.yml (node). Run after editing a template (it
# creates nothing).
#   scripts/aws/validate-stacks.sh
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=scripts/aws/lib.sh
source "$here/lib.sh"
require_tools aws
cd "$(git -C "$here" rev-parse --show-toplevel)/infra/aws/stacks"

failed=0
for template in *.yml; do
  region="$AWS_REGION"
  case "$template" in
    waf.yml | health.yml) region="$WAF_REGION" ;;            # CloudFront WAF, Route 53 health metrics
    mail.yml) region="$SES_REGION" ;;                         # SES region
    backup-dr.yml) region="$BACKUP_DR_REGION" ;;              # cross-region copy destination
  esac
  size="$(wc -c <"$template" | tr -d ' ')"
  if [ "$size" -gt 51200 ]; then
    printf 'FAIL %-16s %6s bytes: over 51,200 (split it or nest it, see app-role.yml)\n' "$template" "$size"
    failed=1
    continue
  fi
  # Strict YAML parse first: the CloudFormation service accepts some invalid YAML (e.g. ": " inside
  # a plain scalar) that `aws cloudformation package` (deploy.sh) then rejects.
  if command -v ruby >/dev/null 2>&1 &&
    ! out="$(ruby -ryaml -e 'YAML.safe_load(File.read(ARGV[0]), aliases: true)' "$template" 2>&1)"; then
    printf 'FAIL %-16s YAML: %s\n' "$template" "$(printf '%s' "$out" | head -1)"
    failed=1
    continue
  fi
  if out="$(aws cloudformation validate-template --region "$region" --template-body "file://$template" 2>&1 >/dev/null)"; then
    printf 'ok   %-16s %6s bytes  %s\n' "$template" "$size" "$region"
  else
    printf 'FAIL %-16s %s\n' "$template" "$out"
    failed=1
  fi
done

# The CloudFront Function inside cdn.yml (www -> apex redirect), run locally against sample requests.
if command -v node >/dev/null 2>&1; then
  node "$here/test-www-redirect.js" || failed=1
else
  printf 'skip test-www-redirect.js (node is not installed)\n'
fi
exit "$failed"
