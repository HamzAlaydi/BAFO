#!/usr/bin/env bash
# Production build of the BAFO mobile app (apps/mobile) against the AWS API.
#
#   scripts/build-mobile-prod.sh --api-host HOST [--build-name X.Y.Z] [--build-number N]
#                                [--out DIR] [--apk] [--aab] [--ios] [--allow-debug-signing]
#
# Default targets: --apk and --aab (Android release APK + Play app bundle). --ios builds the IPA
# on macOS (needs Xcode, CocoaPods and a signing team); the equivalent command is printed at the
# end of every run. Every build is a release build with --obfuscate and --split-debug-info.
# A store build passes only the API host: everything else comes from the API at run time.
#
# Options (each also reads the environment variable in brackets; the flag wins):
#   --api-host HOST       [BAFO_API_HOST]       API host without scheme, e.g. api.bafo.sa (the
#                                               host of the API's APP_URL). Gives
#                                               API_BASE_URL=https://HOST/api/app/v1. A public
#                                               DNS name: IP addresses and local names are refused.
#   --api-base-url URL    [BAFO_API_BASE_URL]   The same as a URL: https://HOST/api/app/v1.
#   --build-name X.Y.Z    [BAFO_BUILD_NAME]     versionName / CFBundleShortVersionString.
#   --build-number N      [BAFO_BUILD_NUMBER]   versionCode / CFBundleVersion. Google Play and
#                                               App Store Connect need a higher number than the
#                                               last upload. Defaults to apps/mobile/pubspec.yaml.
#   --out DIR             [BAFO_MOBILE_OUT]     Output folder (default apps/mobile/build/prod/NAME+N).
#   --allow-debug-signing                       Build even without the upload key (the artifacts
#                                               are then for testing only: Play rejects them).
#
# The API host is compiled into the app for the lifetime of every install of that build. Use the
# final domain (api.bafo.sa) for store builds. A build made on the CloudFront host
# (dxxxx.cloudfront.net, the ApiDomain output of the bafo-prod-cdn stack) keeps calling it until
# users update, so that distribution must then stay in service: attach the domain to it as an
# alternate domain name instead of replacing it. The script warns about this.
#
# Realtime: the app reads its Reverb settings from GET /app-config at start (the API's
# REVERB_PUBLIC_HOST/PORT/SCHEME and REVERB_APP_KEY), so a move to ws.bafo.sa, a new ws
# distribution or a REVERB_APP_KEY rotation needs no new release. Pinning them into the build is
# for tests only and needs --pin-realtime, because the pinned values beat app-config for the
# lifetime of that build:
#   --pin-realtime        [BAFO_PIN_REALTIME=1] Allow the following options.
#   --ws-host HOST        [BAFO_WS_HOST]        Reverb host (REVERB_HOST define).
#   --ws-port PORT        [BAFO_WS_PORT]        Default 443.
#   --ws-scheme SCHEME    [BAFO_WS_SCHEME]      Default https (https or wss).
#   --reverb-key KEY      [BAFO_REVERB_APP_KEY] Public Reverb app key (REVERB_APP_KEY define).
#
# Android release signing (apps/mobile/android/app/build.gradle.kts): ANDROID_KEYSTORE_PATH,
# ANDROID_KEYSTORE_PASSWORD, ANDROID_KEY_ALIAS, ANDROID_KEY_PASSWORD, or the same values in the
# git-ignored apps/mobile/android/key.properties (storeFile, storePassword, keyAlias, keyPassword).
#
# iOS (--ios): BAFO_IOS_EXPORT_OPTIONS_PLIST optionally points to an ExportOptions.plist for
# `flutter build ipa`; otherwise Xcode's App Store Connect defaults and automatic signing apply.
#
# Checks on every Android artifact, the APK and the AAB alike (the AAB is what Google Play gets):
# no storage or media permissions (Play photo and video permissions policy), no cleartext traffic
# (manifest and network security config), 16 KB aligned native libraries (ELF segments; zip
# alignment too for the APK) and the signer. They need the Android build-tools (aapt2, zipalign,
# apksigner), unzip and zip, an objdump that reads ELF (NDK llvm-objdump, Xcode's objdump) and a
# Java runtime (JAVA_HOME) for the signer; a missing tool is reported as a WARNING.
#
# Output: the APK, the AAB, R8 mapping files, Dart symbol folders and obfuscation maps (keep them
# with the release: `flutter symbolize` needs them for crash stack traces) and SHA256SUMS.
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
app="$root/apps/mobile"

die() { echo "build-mobile-prod: $*" >&2; exit 1; }
note() { echo "==> $*"; }
warn() { echo "WARNING: $*" >&2; }

api_host="${BAFO_API_HOST:-}"
api_base_url="${BAFO_API_BASE_URL:-}"
ws_host="${BAFO_WS_HOST:-}"
ws_port="${BAFO_WS_PORT:-443}"
ws_scheme="${BAFO_WS_SCHEME:-https}"
reverb_key="${BAFO_REVERB_APP_KEY:-}"
build_name="${BAFO_BUILD_NAME:-}"
build_number="${BAFO_BUILD_NUMBER:-}"
out="${BAFO_MOBILE_OUT:-}"
allow_debug_signing=false
pin_realtime=false
[ "${BAFO_PIN_REALTIME:-}" = 1 ] && pin_realtime=true
want_apk=false
want_aab=false
want_ios=false

usage() { sed -n '2,/^set -euo pipefail/p' "$0" | sed -e '$d' -e 's/^# \{0,1\}//'; }

while [ $# -gt 0 ]; do
  case "$1" in
    --api-host) api_host="${2:?--api-host needs a value}"; shift ;;
    --api-base-url) api_base_url="${2:?--api-base-url needs a value}"; shift ;;
    --ws-host) ws_host="${2:?--ws-host needs a value}"; shift ;;
    --ws-port) ws_port="${2:?--ws-port needs a value}"; shift ;;
    --ws-scheme) ws_scheme="${2:?--ws-scheme needs a value}"; shift ;;
    --reverb-key) reverb_key="${2:?--reverb-key needs a value}"; shift ;;
    --build-name) build_name="${2:?--build-name needs a value}"; shift ;;
    --build-number) build_number="${2:?--build-number needs a value}"; shift ;;
    --out) out="${2:?--out needs a value}"; shift ;;
    --apk) want_apk=true ;;
    --aab) want_aab=true ;;
    --ios) want_ios=true ;;
    --allow-debug-signing) allow_debug_signing=true ;;
    --pin-realtime) pin_realtime=true ;;
    -h|--help) usage; exit 0 ;;
    *) die "unknown option $1 (see --help)" ;;
  esac
  shift
done
if ! $want_apk && ! $want_aab && ! $want_ios; then
  want_apk=true
  want_aab=true
fi

# ---- Configuration --------------------------------------------------------------------------

strip_host() { # "https://Host/" -> "host"; refuses anything that is not a public DNS name.
  local host="${1#https://}"
  host="${host%/}"
  host="$(printf '%s' "$host" | tr '[:upper:]' '[:lower:]')"
  # Letters, digits and hyphens in dot-separated labels: no scheme, port, path, user or IPv6.
  [[ "$host" =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]] \
    || die "$2 must be a public host name without scheme, port or path (got '$1')"
  # An all-digit last label is an IPv4 address (127.0.0.1, 10.0.2.2, 192.168.x.x, …), never a
  # host with a public certificate the app can rely on.
  [[ "${host##*.}" =~ ^[0-9]+$ ]] && die "$2 must be a host name, not an IP address (got '$host')"
  case "$host" in
    localhost|*.localhost|*.local|*.test|*.internal|*.invalid|*.example|*.lan|*.home.arpa)
      die "$2 '$host' is not a public host" ;;
  esac
  printf '%s' "$host"
}

if [ -n "$api_base_url" ]; then
  # Exactly the API root the app is built for: a bare origin would 404 on every call.
  [[ "$api_base_url" =~ ^https://([^/?#]+)/api/app/v1/?$ ]] \
    || die "--api-base-url must be https://HOST/api/app/v1 (got '$api_base_url'); or use --api-host HOST"
  api_host="${BASH_REMATCH[1]}"
  api_base_url="https://$(strip_host "$api_host" --api-base-url)/api/app/v1"
elif [ -n "$api_host" ]; then
  api_base_url="https://$(strip_host "$api_host" --api-host)/api/app/v1"
else
  die "the production API is required: --api-host HOST or BAFO_API_HOST (see --help)"
fi
api_host="$(strip_host "$api_host" --api-host)"
case "$api_host" in
  *.cloudfront.net)
    warn "the API host $api_host is a CloudFront distribution domain. It is compiled into this build \
for the lifetime of every install: if this build goes to the stores, keep that distribution in \
service and attach api.bafo.sa to it as an alternate domain name (do not replace it). Prefer the \
final domain for store builds." ;;
esac

defines=(--dart-define="API_BASE_URL=$api_base_url")
if [ -n "$ws_host" ] || [ -n "$reverb_key" ]; then
  $pin_realtime || die "--ws-host/--reverb-key (or BAFO_WS_HOST/BAFO_REVERB_APP_KEY) compile fixed \
Reverb settings that override GET /app-config for the lifetime of the build: a new ws host or a \
REVERB_APP_KEY rotation would then break realtime until users update. Store builds take them from \
the API (REVERB_PUBLIC_*); pass --pin-realtime only for a test build that really needs them."
fi
if [ -n "$ws_host" ]; then
  ws_host="$(strip_host "$ws_host" --ws-host)"
  [[ "$ws_port" =~ ^[0-9]{1,5}$ ]] || die "--ws-port must be a port number"
  case "$ws_scheme" in https|wss) ;; *) die "--ws-scheme must be https or wss (release builds are TLS-only)" ;; esac
  defines+=(--dart-define="REVERB_HOST=$ws_host" --dart-define="REVERB_PORT=$ws_port" \
    --dart-define="REVERB_SCHEME=$ws_scheme")
fi
if [ -n "$reverb_key" ]; then
  [[ "$reverb_key" =~ ^[A-Za-z0-9_-]{8,128}$ ]] || die "--reverb-key does not look like a Reverb app key"
  defines+=(--dart-define="REVERB_APP_KEY=$reverb_key")
fi
if [ -n "$ws_host" ] || [ -n "$reverb_key" ]; then
  warn "PINNED realtime settings (--pin-realtime): this build ignores the server's \
${ws_host:+REVERB_PUBLIC_HOST/PORT/SCHEME }${reverb_key:+REVERB_APP_KEY }for its lifetime. Not for the stores."
else
  note "realtime: from GET /app-config at run time (REVERB_PUBLIC_* and REVERB_APP_KEY on the API)"
fi

pubspec_version="$(sed -nE 's/^version:[[:space:]]*([^[:space:]#]+).*/\1/p' "$app/pubspec.yaml" | head -n1)"
[ -n "$pubspec_version" ] || die "no version in apps/mobile/pubspec.yaml"
build_name="${build_name:-${pubspec_version%%+*}}"
build_number="${build_number:-${pubspec_version#*+}}"
[[ "$build_name" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || die "--build-name must look like 1.2.3 (got '$build_name')"
[[ "$build_number" =~ ^[1-9][0-9]{0,8}$ ]] || die "--build-number must be a positive integer (got '$build_number')"
version_flags=(--build-name="$build_name" --build-number="$build_number")

out="${out:-$app/build/prod/$build_name+$build_number}"
mkdir -p "$out"
out="$(cd "$out" && pwd)"

# ---- Android signing guard ------------------------------------------------------------------

key_properties="$app/android/key.properties"
property() { [ -f "$key_properties" ] && sed -nE "s/^[[:space:]]*$1[[:space:]]*=[[:space:]]*(.*)$/\1/p" "$key_properties" | tail -n1 || true; }
upload_keystore="${ANDROID_KEYSTORE_PATH:-$(property storeFile)}"
if $want_apk || $want_aab; then
  if [ -z "$upload_keystore" ]; then
    $allow_debug_signing || die "no Android upload key (ANDROID_KEYSTORE_PATH or android/key.properties). \
Pass --allow-debug-signing for a test-only build signed with the debug key."
    warn "signing with the DEBUG key: for testing only, Google Play rejects these artifacts"
  else
    case "$upload_keystore" in /*) keystore_file="$upload_keystore" ;; *) keystore_file="$app/android/$upload_keystore" ;; esac
    [ -f "$keystore_file" ] || die "upload keystore not found: $keystore_file"
  fi
fi

# ---- Tools ----------------------------------------------------------------------------------

command -v flutter >/dev/null || die "flutter is not on PATH"
# Gradle runs on the JDK of `flutter config --jdk-dir` when set (it overrides JAVA_HOME): a stale
# path there (an uninstalled Android Studio) fails the build late with a misleading error.
jdk_dir="$(flutter config --list 2>/dev/null | sed -nE 's/^[[:space:]]*jdk-dir:[[:space:]]*(.*)$/\1/p' | head -n1)"
case "$jdk_dir" in "" | "(Not set)"*) jdk_dir="" ;; esac
if [ -n "$jdk_dir" ]; then
  if ($want_apk || $want_aab) && [ ! -d "$jdk_dir" ]; then
    die "flutter config jdk-dir is '$jdk_dir', which does not exist: run flutter config --jdk-dir=<JDK 17+ home>"
  fi
  if [ -z "${JAVA_HOME:-}" ] && [ -d "$jdk_dir" ]; then
    export JAVA_HOME="$jdk_dir" # also for the signer checks below
  fi
fi
[ -n "${JAVA_HOME:-}" ] && export PATH="$JAVA_HOME/bin:$PATH"
sdk="${ANDROID_HOME:-${ANDROID_SDK_ROOT:-}}"
if [ -z "$sdk" ] && [ -f "$app/android/local.properties" ]; then
  sdk="$(sed -nE 's/^sdk\.dir=(.*)$/\1/p' "$app/android/local.properties")"
fi
build_tools=""
if [ -n "$sdk" ] && [ -d "$sdk/build-tools" ]; then
  build_tools="$sdk/build-tools/$(ls "$sdk/build-tools" | sort -V | tail -n1)"
fi
objdump_bin=""
if [ -n "$sdk" ]; then
  for candidate in "$sdk"/ndk/*/toolchains/llvm/prebuilt/*/bin/llvm-objdump; do
    [ -x "$candidate" ] && objdump_bin="$candidate"
  done
fi
[ -n "$objdump_bin" ] || objdump_bin="$(command -v llvm-objdump || command -v objdump || true)"

# ---- Android checks on the built artifacts -------------------------------------------------

forbidden_permissions=(READ_EXTERNAL_STORAGE WRITE_EXTERNAL_STORAGE MANAGE_EXTERNAL_STORAGE
  READ_MEDIA_IMAGES READ_MEDIA_VIDEO READ_MEDIA_AUDIO READ_MEDIA_VISUAL_USER_SELECTED)

check_manifest() { # $1: APK, binary or proto format; $2: the artifact named in messages.
  # Permissions (Play photo and video policy) and no cleartext traffic.
  local apk="$1" artifact="$2" aapt2="$build_tools/aapt2"
  local permissions
  permissions="$("$aapt2" dump permissions "$apk")"
  for permission in "${forbidden_permissions[@]}"; do
    if grep -qE "name='android\.permission\.$permission'" <<<"$permissions"; then
      die "$artifact requests android.permission.$permission (Google Play photo and video permissions policy)"
    fi
  done
  grep -q "name='android.permission.INTERNET'" <<<"$permissions" \
    || die "could not read the permissions of $artifact"
  note "permissions: $(grep -oE "name='[^']+'" <<<"$permissions" | sed -E "s/name='(.*)'/\1/" | tr '\n' ' ')"

  local manifest
  manifest="$("$aapt2" dump xmltree --file AndroidManifest.xml "$apk")"
  if grep -qE 'usesCleartextTraffic.*=(true|0xffffffff)' <<<"$manifest"; then
    die "$artifact sets android:usesCleartextTraffic=true"
  fi
  local config
  config="$("$aapt2" dump resources "$apk" | awk '$1 == "resource" && $3 == "xml/network_security_config" {found=1; next}
    found && /\(file\)/ {print $3; exit}')"
  [ -n "$config" ] || die "$artifact has no network security config"
  local rules
  rules="$("$aapt2" dump xmltree --file "$config" "$apk")"
  grep -q 'cleartextTrafficPermitted' <<<"$rules" || die "could not read the network security config of $artifact"
  if grep -qE 'cleartextTrafficPermitted.*=(true|0xffffffff)' <<<"$rules"; then
    die "$artifact permits cleartext traffic ($config)"
  fi
  note "network security config: HTTPS only"
}

check_elf_alignment() { # $1: APK or AAB; $2: lib/ prefix inside it ("" or "base/").
  # Google Play: 64-bit native libraries need 16 KB aligned ELF LOAD segments (Android 15+).
  local archive="$1" prefix="$2"
  if [ -z "$objdump_bin" ] || ! command -v unzip >/dev/null; then
    warn "no objdump or unzip: skipped the 16 KB ELF alignment check of $archive"
    return
  fi
  local tmp count=0 bad="" so loads align
  tmp="$(mktemp -d)"
  unzip -q -o "$archive" "${prefix}lib/arm64-v8a/*.so" "${prefix}lib/x86_64/*.so" -d "$tmp" 2>/dev/null || true
  while IFS= read -r so; do
    count=$((count + 1))
    loads="$("$objdump_bin" -p "$so" 2>/dev/null | awk '$1 == "LOAD" { n = $NF; sub(/^2\*\*/, "", n); print n }')"
    [ -n "$loads" ] || { rm -rf "$tmp"; die "could not read the ELF program headers of ${so#"$tmp"/} in $archive"; }
    for align in $loads; do
      if ! [[ "$align" =~ ^[0-9]+$ ]] || [ "$align" -lt 14 ]; then
        bad="$bad ${so#"$tmp"/}(2**$align)"
        break
      fi
    done
  done < <(find "$tmp" -name '*.so' | sort)
  rm -rf "$tmp"
  [ "$count" -gt 0 ] || die "$archive has no 64-bit native libraries under ${prefix}lib/"
  [ -z "$bad" ] || die "$archive has native libraries that are not 16 KB aligned:$bad"
  note "native libraries: ELF segments 16 KB aligned ($count 64-bit libraries)"
}

check_apk() { # Manifest checks, 16 KB pages (ELF and zip), signer.
  local apk="$1"
  if [ ! -x "$build_tools/aapt2" ]; then
    warn "Android build-tools not found: skipped the APK checks"
    return
  fi
  check_manifest "$apk" "$apk"
  check_elf_alignment "$apk" ""
  if "$build_tools/zipalign" -c -P 16 4 "$apk" >/dev/null 2>&1; then
    note "native libraries: 16 KB zip aligned"
  else
    die "$apk is not 16 KB page aligned (Google Play requirement for Android 15+ devices)"
  fi

  if java -version >/dev/null 2>&1; then
    local signer
    signer="$("$build_tools/apksigner" verify --print-certs "$apk" | grep -m1 'certificate DN: ' | sed -E 's/^.*certificate DN: //')"
    [ -n "$signer" ] || die "could not read the signer of $apk"
    note "APK signer: $signer"
    if [ -n "$upload_keystore" ] && [[ "$signer" == *"CN=Android Debug"* ]]; then
      die "$apk is signed with the debug key although an upload key is configured"
    fi
  else
    warn "no Java runtime on PATH (set JAVA_HOME): skipped the APK signature check"
  fi
}

check_aab() { # The same manifest and alignment checks as the APK (this is what Play gets), signer.
  local aab="$1"
  if [ ! -x "$build_tools/aapt2" ] || ! command -v unzip >/dev/null || ! command -v zip >/dev/null; then
    warn "Android build-tools, unzip or zip not found: skipped the AAB manifest checks"
  else
    # aapt2 cannot open a bundle, but it reads proto-format APKs: repackage the base module
    # (manifest/AndroidManifest.xml, resources.pb, res/) with the manifest at the root.
    local tmp
    tmp="$(mktemp -d)"
    unzip -q "$aab" 'base/manifest/AndroidManifest.xml' 'base/resources.pb' 'base/res/*' -d "$tmp/raw" \
      || { rm -rf "$tmp"; die "$aab has no base module manifest and resources"; }
    mkdir "$tmp/apk"
    mv "$tmp/raw/base/manifest/AndroidManifest.xml" "$tmp/raw/base/resources.pb" "$tmp/raw/base/res" "$tmp/apk/"
    (cd "$tmp/apk" && zip -q -r ../base-proto.apk .)
    local modules
    modules="$(unzip -Z1 "$aab" | sed -nE 's#^([^/]+)/manifest/AndroidManifest\.xml$#\1#p' | tr '\n' ' ')"
    [ "$modules" = "base " ] || { rm -rf "$tmp"; die "$aab has modules other than base ($modules): extend check_aab"; }
    check_manifest "$tmp/base-proto.apk" "$aab"
    rm -rf "$tmp"
  fi
  check_elf_alignment "$aab" "base/"

  if java -version >/dev/null 2>&1; then
    local signer
    signer="$(keytool -printcert -jarfile "$aab" | grep -m1 '^Owner: ' | sed -E 's/^Owner: //')"
    [ -n "$signer" ] || die "could not read the signer of $aab"
    note "AAB signer: $signer"
    if [ -n "$upload_keystore" ] && [[ "$signer" == *"CN=Android Debug"* ]]; then
      die "$aab is signed with the debug key although an upload key is configured"
    fi
  else
    warn "no Java runtime on PATH (set JAVA_HOME): skipped the AAB signature check"
  fi
}

# ---- Build ----------------------------------------------------------------------------------

note "BAFO mobile $build_name+$build_number -> $out"
note "API_BASE_URL=$api_base_url"
[ -n "$ws_host" ] && note "REVERB_HOST=$ws_host REVERB_PORT=$ws_port REVERB_SCHEME=$ws_scheme"
[ -n "$reverb_key" ] && note "REVERB_APP_KEY=${reverb_key:0:4}…"

cd "$app"
flutter pub get >/dev/null

release_flags() { # $1: artifact label (symbols and obfuscation map per artifact)
  printf '%s\n' --release --obfuscate --split-debug-info="$out/symbols/$1" \
    --extra-gen-snapshot-options=--save-obfuscation-map="$out/obfuscation-map.$1.json" \
    "${version_flags[@]}" "${defines[@]}"
}

mapping="$app/build/app/outputs/mapping/release/mapping.txt"
artifacts=()

if $want_apk; then
  note "flutter build apk"
  mapfile_flags=(); while IFS= read -r flag; do mapfile_flags+=("$flag"); done < <(release_flags android-apk)
  flutter build apk "${mapfile_flags[@]}"
  apk="$out/bafo-$build_name+$build_number.apk"
  cp "$app/build/app/outputs/flutter-apk/app-release.apk" "$apk"
  [ -f "$mapping" ] && cp "$mapping" "$out/mapping.android-apk.txt"
  check_apk "$apk"
  artifacts+=("$apk")
fi

if $want_aab; then
  note "flutter build appbundle"
  mapfile_flags=(); while IFS= read -r flag; do mapfile_flags+=("$flag"); done < <(release_flags android-aab)
  flutter build appbundle "${mapfile_flags[@]}"
  aab="$out/bafo-$build_name+$build_number.aab"
  cp "$app/build/app/outputs/bundle/release/app-release.aab" "$aab"
  [ -f "$mapping" ] && cp "$mapping" "$out/mapping.android-aab.txt"
  check_aab "$aab"
  artifacts+=("$aab")
fi

ios_command=(flutter build ipa)
while IFS= read -r flag; do ios_command+=("$flag"); done < <(release_flags ios)
[ -n "${BAFO_IOS_EXPORT_OPTIONS_PLIST:-}" ] && ios_command+=(--export-options-plist="$BAFO_IOS_EXPORT_OPTIONS_PLIST")

if $want_ios; then
  [ "$(uname -s)" = Darwin ] || die "--ios needs macOS with Xcode"
  note "flutter build ipa"
  "${ios_command[@]}"
  for ipa in "$app"/build/ios/ipa/*.ipa; do
    [ -f "$ipa" ] || continue
    cp "$ipa" "$out/bafo-$build_name+$build_number.ipa"
    artifacts+=("$out/bafo-$build_name+$build_number.ipa")
  done
fi

if [ ${#artifacts[@]} -gt 0 ]; then
  (cd "$out" && shasum -a 256 "${artifacts[@]##*/}" > SHA256SUMS)
fi

note "done: $out"
ls -1 "$out"
cat <<EOF

iOS (macOS with Xcode, CocoaPods and the Apple team's signing), from apps/mobile:
  $(printf '%q ' "${ios_command[@]}")
Upload: Xcode Organizer, Transporter or \`xcrun altool --upload-app\` with an App Store Connect API key.
Keep $out/symbols and the obfuscation maps with the release (\`flutter symbolize\`).
EOF
