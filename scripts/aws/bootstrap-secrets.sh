#!/usr/bin/env bash
# Create or complete the production secrets in Secrets Manager (infra/aws/ENV_CONTRACT.md):
#   bafo-prod/app  APP_KEY, PASSPORT_PRIVATE_KEY/PUBLIC_KEY (RSA 4096 PEM), REVERB_APP_KEY/SECRET,
#                  REDIS_PASSWORD, ADMIN_SEED_PASSWORD, ORIGIN_VERIFY_SECRET, and empty
#                  ANTHROPIC_API_KEY, PAYTABS_PROFILE_ID, PAYTABS_SERVER_KEY, MOYASAR_SECRET_KEY,
#                  MOYASAR_PUBLISHABLE_KEY, MOYASAR_WEBHOOK_SECRET
#   bafo-prod/db   username (bafo_admin), password
# Idempotent: only missing keys are added, an existing value is never changed (no rotation: RDS,
# Valkey AUTH, CloudFront and running tasks all hold them). Values are never printed and never
# appear on a command line (they travel through 0600 files in a private temp directory).
#   scripts/aws/bootstrap-secrets.sh
# Read a value yourself when needed (for example the first admin password):
#   aws secretsmanager get-secret-value --secret-id bafo-prod/app --query SecretString --output text \
#     | python3 -c 'import json,sys; print(json.load(sys.stdin)["ADMIN_SEED_PASSWORD"])'
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=scripts/aws/lib.sh
source "$here/lib.sh"
require_tools aws python3 openssl

umask 077
make_workdir

# Writes the current SecretString of <name> to <file>; returns 1 when the secret does not exist.
fetch_secret() { # <name> <file>
  local err
  if aws secretsmanager get-secret-value --secret-id "$1" --query SecretString --output text >"$2" 2>"$work/err"; then
    return 0
  fi
  err="$(cat "$work/err")"
  case "$err" in
    *ResourceNotFoundException*) return 1 ;;
    *"marked for deletion"*) die "secret $1 is scheduled for deletion: aws secretsmanager restore-secret --secret-id $1" ;;
    *) die "reading $1: $err" ;;
  esac
}

# Merges the generated values for the missing keys of <current-file> into <out-file> and prints
# the names of the keys it added (names only).
complete_json() { # <kind app|db> <current-file or ""> <out-file>
  python3 - "$@" <<'PY'
import json, os, secrets, string, sys

kind, current_file, out_file = sys.argv[1], sys.argv[2], sys.argv[3]
current = {}
if current_file:
    raw = open(current_file).read().strip()
    try:
        current = json.loads(raw) if raw else {}
    except json.JSONDecodeError:
        sys.exit(f"the existing secret is not JSON; fix it by hand (values not shown)")
    if not isinstance(current, dict):
        sys.exit("the existing secret is not a JSON object")

ALNUM = string.ascii_letters + string.digits
LOWER_ALNUM = string.ascii_lowercase + string.digits

def token(n, alphabet=ALNUM):
    return "".join(secrets.choice(alphabet) for _ in range(n))

def strong_password(n=32):
    # Upper, lower, digit and symbol guaranteed; symbols safe in env files, URLs and shells.
    symbols = "-_.+=#%"
    while True:
        p = token(n - 4) + secrets.choice(string.ascii_uppercase) + secrets.choice(string.ascii_lowercase) \
            + secrets.choice(string.digits) + secrets.choice(symbols)
        p = "".join(secrets.SystemRandom().sample(p, len(p)))
        if p[0].isalnum():
            return p

def passport_key(name):
    path = os.environ[name]
    return open(path).read().strip() + "\n"

if kind == "app":
    wanted = {
        # Laravel: base64: + 32 random bytes.
        "APP_KEY": lambda: "base64:" + __import__("base64").b64encode(secrets.token_bytes(32)).decode(),
        "PASSPORT_PRIVATE_KEY": lambda: passport_key("PASSPORT_PRIVATE_PEM"),
        "PASSPORT_PUBLIC_KEY": lambda: passport_key("PASSPORT_PUBLIC_PEM"),
        # Pusher-protocol credentials travel in URLs and signatures: alphanumeric only.
        "REVERB_APP_KEY": lambda: token(32, LOWER_ALNUM),
        "REVERB_APP_SECRET": lambda: token(32, LOWER_ALNUM),
        # ElastiCache AUTH: 16-128 printable characters without @ " / -> alphanumeric 64.
        "REDIS_PASSWORD": lambda: token(64),
        "ADMIN_SEED_PASSWORD": lambda: strong_password(32),
        # ALB header condition: up to 128 characters, no * or ? (wildcards) -> alphanumeric 64.
        "ORIGIN_VERIFY_SECRET": lambda: token(64),
        "ANTHROPIC_API_KEY": lambda: "",
        # Issued by PayTabs (dashboard: Profile, Developers > Key management); set-secret.sh.
        "PAYTABS_PROFILE_ID": lambda: "",
        "PAYTABS_SERVER_KEY": lambda: "",
        "MOYASAR_SECRET_KEY": lambda: "",
        "MOYASAR_PUBLISHABLE_KEY": lambda: "",
        "MOYASAR_WEBHOOK_SECRET": lambda: "",
    }
else:
    wanted = {
        "username": lambda: "bafo_admin",
        # RDS master password: no / @ " or space -> alphanumeric 40.
        "password": lambda: token(40),
    }

added = []
for key, make in wanted.items():
    if key not in current:
        current[key] = make()
        added.append(key)

with open(out_file, "w") as f:
    json.dump(current, f)
print(" ".join(added))
PY
}

ensure_secret() { # <name> <kind> <description>
  local name="$1" kind="$2" description="$3" added exists=true
  fetch_secret "$name" "$work/current.json" || exists=false

  # Passport keys are generated only when both are missing; a lone public key cannot be completed.
  if [ "$kind" = "app" ]; then
    local has
    has="$(python3 -c 'import json,sys
try: d=json.load(open(sys.argv[1]))
except Exception: d={}
print(("1" if "PASSPORT_PRIVATE_KEY" in d else "0") + ("1" if "PASSPORT_PUBLIC_KEY" in d else "0"))' "$work/current.json" 2>/dev/null || echo 00)"
    [ "$exists" = true ] || has=00
    case "$has" in
      00)
        openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:4096 -out "$work/passport.key" 2>/dev/null
        openssl pkey -in "$work/passport.key" -pubout -out "$work/passport.pub" 2>/dev/null ;;
      10)
        python3 -c 'import json,sys; open(sys.argv[2],"w").write(json.load(open(sys.argv[1]))["PASSPORT_PRIVATE_KEY"])' "$work/current.json" "$work/passport.key"
        openssl pkey -in "$work/passport.key" -pubout -out "$work/passport.pub" 2>/dev/null ;;
      01) die "$name has PASSPORT_PUBLIC_KEY but no PASSPORT_PRIVATE_KEY; restore the private key (a new pair would invalidate every token)" ;;
    esac
    export PASSPORT_PRIVATE_PEM="$work/passport.key" PASSPORT_PUBLIC_PEM="$work/passport.pub"
  fi

  if [ "$exists" = true ]; then
    added="$(complete_json "$kind" "$work/current.json" "$work/next.json")"
    if [ -z "$added" ]; then
      note "$name: complete, unchanged"
    else
      aws secretsmanager put-secret-value --secret-id "$name" --secret-string "file://$work/next.json" >/dev/null
      note "$name: added $added"
    fi
  else
    added="$(complete_json "$kind" "" "$work/next.json")"
    aws secretsmanager create-secret --name "$name" --description "$description" \
      --secret-string "file://$work/next.json" \
      --tags Key=Project,Value=bafo Key=Environment,Value=production >/dev/null
    note "$name: created with $added"
  fi
  rm -f "$work/current.json" "$work/next.json" "$work/passport.key" "$work/passport.pub"
}

log "secrets ($AWS_REGION)"
ensure_secret "bafo-prod/db" db "BAFO production RDS master user (never rotated, see infra/aws/ENV_CONTRACT.md)"
ensure_secret "bafo-prod/app" app "BAFO production application secrets (infra/aws/ENV_CONTRACT.md)"
script_done
