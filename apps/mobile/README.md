# BAFO mobile (Flutter)

The BAFO / بافو app for Android and iOS. Issuers run competitions (tenders and auctions), and participants submit offers. The app is Arabic-first: Arabic and RTL are the default, and English (LTR) is available.

The binding documents are `docs/build/BRIEF.md`, `ARCHITECTURE.md`, `API.md` and `CONVENTIONS.md` (§5 covers Flutter).

| | |
|---|---|
| Application id / bundle id | `sa.bafo.app` |
| App label | `BAFO`, and `بافو` on Arabic devices (Android `values-ar`, iOS `ar.lproj/InfoPlist.strings`) |
| Flutter / Dart | 3.47 / 3.13 |
| Android | minSdk 24, target/compile SDK 36 (Google Play's level from 31 August 2026), `allowBackup=false`, no storage or media permissions |
| iOS | iOS 15+, `PrivacyInfo.xcprivacy`, `ITSAppUsesNonExemptEncryption=false`. Builds with Xcode 27 (`flutter build ios --no-codesign`); no signing team yet. |

## Run it

```bash
cd apps/mobile
flutter pub get          # also runs gen-l10n
flutter run              # Android emulator: talks to http://10.0.2.2:8000
```

The defaults reach the local API (`apps/api` on :8000) and Reverb (:8085):

- **Android emulator:** through `10.0.2.2`.
- **iOS simulator:** through `localhost`.

Realtime settings (key, host, port, scheme) come from `GET /app-config`; a loopback host there (`localhost`) is replaced by the API host, so the emulator reaches Reverb at `10.0.2.2` with no extra configuration.

### Configuration (`--dart-define`)

Every value is compile-time and optional. Keep local values in a file:

```bash
cp env/dev.example.json env/dev.json     # env/*.json is git-ignored
flutter run --dart-define-from-file=env/dev.json
```

| Key | Default | Notes |
|---|---|---|
| `API_BASE_URL` | `http://10.0.2.2:8000/api/app/v1` (iOS: `http://localhost:8000/api/app/v1`) | First-party API root. **Required in release builds**, as `https://…`: without it a release build stops at start with a `StateError` instead of using the dev default (`lib/core/config/env.dart`) |
| `REVERB_AUTH_URL` | `{API origin}/broadcasting/auth` | Channel auth (API.md §0.1) |
| `REVERB_APP_KEY`, `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME` | empty: the values of `GET /app-config` | Set one only to override the server (a tunnel, a phone on the LAN). `https`/`wss` switches to TLS. |

You can also pass single values, for example `flutter run --dart-define=API_BASE_URL=http://192.168.1.20:8000/api/app/v1` for a physical phone on the LAN. Cleartext HTTP is allowed **only** in Android debug builds and **only** for `10.0.2.2` and `localhost` (`android/app/src/debug/res/xml/network_security_config.xml`). On a real device, use HTTPS or a debug build with an adjusted config. On iOS, `NSAllowsLocalNetworking` permits local HTTP in Debug builds only: the Runner build phase «Release ATS: HTTPS only» removes it from Release and Profile builds.

### Production build

`scripts/build-mobile-prod.sh` (repository root) builds the release APK and the Play app bundle against the AWS API, with `--obfuscate` and `--split-debug-info`, and checks both the APK and the AAB (no storage/media permissions, HTTPS only, 16 KB aligned native libraries, signer). `--help` lists every option.

```bash
ANDROID_KEYSTORE_PATH=/secure/upload.jks ANDROID_KEY_ALIAS=upload ANDROID_KEYSTORE_PASSWORD=… \
  scripts/build-mobile-prod.sh --api-host api.bafo.sa --build-number 2
#   API_BASE_URL=https://api.bafo.sa/api/app/v1
```

- **API host.** It is compiled into the build for the lifetime of every install, so store builds should use the final domain. The script refuses IP addresses and local names, and warns about a `*.cloudfront.net` host: a store build made on it keeps calling that distribution until users update, so keep the distribution and attach the domain to it as an alternate domain name. `--api-base-url` must be exactly `https://<api-host>/api/app/v1`.
- **Realtime.** Store builds pass only the API host: the app takes Reverb from `GET /app-config` (the API's `REVERB_PUBLIC_HOST/PORT/SCHEME` and `REVERB_APP_KEY`), so a new ws host or a key rotation needs no release. `--ws-host`/`--reverb-key` would pin those values over app-config for the life of the build; the script refuses them without `--pin-realtime` (test builds only).
- **Guards outside the script.** A release build signed with the upload key fails in Gradle (`preReleaseBuild`) without an `https` `API_BASE_URL` define, and an iOS archive (`flutter build ipa`, Xcode Archive) fails in the «Release ATS: HTTPS only» build phase. Any other release build stops at start (`StateError`).
- **JDK.** Gradle uses `flutter config --jdk-dir` when it is set (it overrides `JAVA_HOME`); the script stops early if that directory does not exist.
- **Signing.** `android/app/build.gradle.kts` signs release builds with the upload key from `ANDROID_KEYSTORE_PATH`, `ANDROID_KEYSTORE_PASSWORD`, `ANDROID_KEY_ALIAS` and `ANDROID_KEY_PASSWORD`, or from the git-ignored `android/key.properties`. Without them it falls back to the debug key, and the script refuses unless `--allow-debug-signing`.
- **iOS.** `--ios` runs `flutter build ipa` with the same defines on a Mac with the Apple team's signing. The script prints the command.
- **Keep with each release.** The output folder (`build/prod/<name>+<number>/`) holds the R8 `mapping.*.txt`, the Dart `symbols/` and the obfuscation maps. `flutter symbolize` needs them to read crash stack traces.

## Push notifications

The API sends push through Amazon SNS (`PUSH_DRIVER=sns`, `apps/api/app/Modules/Notifications`): FCM HTTP v1 for Android, APNs for iOS. The app uses `firebase_core` + `firebase_messaging` (`lib/core/push/`).

**Off unless configured.** The Firebase files are per project and never committed (`.gitignore`):

| File | Where | From |
|---|---|---|
| `google-services.json` | `android/app/google-services.json` | Firebase console, project `bafo-prod`, Android app `sa.bafo.app` |
| `GoogleService-Info.plist` | `ios/Runner/GoogleService-Info.plist`, copied into the app bundle by a build script, **never added to the Runner target** | the same project's iOS app `sa.bafo.app` (to be created) |

Without them everything builds and runs as before with push simply off: Gradle applies the `com.google.gms.google-services` plugin only when `android/app/google-services.json` exists, `Firebase.initializeApp()` fails at start, and `createPushService()` falls back to `NoopPushService` (no prompt, no token, nothing sent). A store build with push: copy the file in, then build as usual (`scripts/build-mobile-prod.sh`).

**iOS: keep `project.pbxproj` free of the plist.** Adding `GoogleService-Info.plist` to the Runner target (Xcode's "Add Files…", or dragging it in) writes a file reference into the tracked `ios/Runner.xcodeproj/project.pbxproj`, and every build without the git-ignored file then fails with "Build input file cannot be found" (CI, other developers, push-off builds). When iOS push is switched on (paid Apple account, APNs), copy it the way Gradle applies its plugin, only when it exists: a Run Script build phase on Runner, after "Copy Bundle Resources", with no input or output files and "Based on dependency analysis" unchecked:

```sh
plist="${SRCROOT}/Runner/GoogleService-Info.plist"
if [ -f "$plist" ]; then
  cp "$plist" "${TARGET_BUILD_DIR}/${UNLOCALIZED_RESOURCES_FOLDER_PATH}/GoogleService-Info.plist"
fi
```

Then check that `grep GoogleService ios/Runner.xcodeproj/project.pbxproj` finds only that script, and that `flutter build ios --no-codesign` still succeeds without the file.

**Flow.**

- `PushRegistrar` (`lib/core/push/push_registrar.dart`) keeps the registration in step: on every sign-in or restored session it registers the token silently (`POST /devices {token, platform, device_name, app_version}`) when the OS already allows notifications (Android 12 and older, or granted earlier); a token refresh registers the new token and removes the old device; sign-out deletes the device (`DELETE /devices/{id}`, a 404 counts as done).
- A session that ends without that `DELETE` (the API answers 401 because the session expired or was revoked by a password reset or change elsewhere, or the sign-out `DELETE` failed offline) invalidates the FCM token (`PushRegistrar.discardToken`), so the phone shows nothing more of that user; the API also deletes a device together with the session that registered it. An iOS APNs token cannot be retired from the app: there the API's session link does it.
- Right after a sign-in (not a restored session), in release scope `full` only (`MobileSurface.pushPrompts`, RELEASE_SCOPE.md §4.1), the shell offers push once per device: the M50 explainer, then the OS prompt (Android 13+ `POST_NOTIFICATIONS`, the iOS prompt) and the registration (`showPushExplainerAfterSignIn`). The minimal `core` app never prompts; it still registers a device whose OS already allows notifications. The in-context offer after a first join or publish and the settings card are unchanged.
- In the background the system shows the notification (Android: `@drawable/ic_stat_bafo`, channel «إشعارات بافو»). In the foreground the shell shows a snack bar with «فتح». A tap, from either, opens `data.route` through `DeepLinkRouter` (competition, its live room or Q&A, billing, notifications) and marks the notification read; a tap that launched the app is handled once the session is restored.
- iOS registers the **APNs** device token (`getAPNSToken`), since SNS sends to APNs directly; the API's APNs payload carries `gcm.message_id` so firebase_messaging hands it to the app. iOS push also needs a paid Apple Developer account: the Push Notifications capability (`aps-environment` entitlement) on the Runner target, an APNs key, and the SNS APNs platform application (`scripts/aws/setup-push.sh --apns-key …`).

## Verify

```bash
flutter analyze                      # must be clean
flutter test                         # unit, bloc and widget tests (fixtures from the real API)
flutter build apk --debug
dart run tool/generate_tokens.dart --check   # tokens.dart in sync with the brand JSON
python3 tool/generate_live_sounds.py --check # assets/sounds/*.wav match the generator
```

The live-room sounds (`assets/sounds/positive.wav`, `negative.wav`, `negative_soft.wav`, FEEDBACK_R1.md §6.3) are synthesised by `tool/generate_live_sounds.py` (standard library only, deterministic); `assets/sounds/LICENSE.md` explains why no third-party licence applies. They play through `audioplayers` with haptics (`lib/core/feedback/live_feedback_service.dart`), behind the per-device «الأصوات والاهتزاز» switch in the room header.

`test/fixtures/api/` holds payloads captured from the running API on the demo seed (tokens redacted); `test/core/models/api_models_test.dart` parses every one. An opt-in end-to-end check runs against a live API:

```bash
BAFO_LIVE_API=http://localhost:8000/api/app/v1 BAFO_DEMO_EMAIL=… BAFO_DEMO_PASSWORD=… \
  flutter test test/live/live_api_test.dart      # add BAFO_LIVE_OFFER=1 to place one offer
```

`docs/screenshots/` holds screenshots from the Pixel API 34 emulator: the login screen in Arabic and in English, the adaptive launcher icon under a circular mask, and (phase 1, against the live API) the welcome slide, register step 1, the OTP screen and a legal page in Arabic. `phase2_*.png` are phone-size widget renders. `emulator_*.png` come from the mobile review (2026-09-29), with the debug APK against the local API and Reverb:
- `01`–`15`: Supplier A in Arabic: home, participating, an invitation and its join sheet, a live tender, the room, the composer, confirm, the received offer, My offers, Q&A, notifications, account, plan status and settings.
- `20`–`28`: Issuer Co in Arabic: home, My competitions, the detail and its action sheet, the live monitor, the offers log, participants and the creation wizard.
- `30`–`34`: the same app in English.

The `emulator_*.png` set shows the app in release scope `full`. `docs/screenshots/minimal/` shows the minimal `core` app of `docs/build/RELEASE_SCOPE.md` §4.1 (home, My competitions, Account hub, Notifications, Competitions; `full_*` for comparison), from `integration_test/minimal_core_screenshots_test.dart` on the Pixel API 34 emulator against the captured API fixtures (see `integration_test/README.md`).

## Layout

```
lib/
  main.dart                 bootstrap: edge-to-edge, font licences, Western digits, AppDependencies, BafoApp
  app/                      composition root (dependencies.dart: services + Repositories) and the root
                            widget (app.dart: providers, router, lifecycle, deep links, offline frame)
  core/
    api/                    ApiClient (Dio), interceptors, ApiException, AppGate (426/503/account gate),
                            json.dart (typed readers, WireEnum), pagination.dart, idempotency.dart
    config/                 Env (dart-defines, resolveRealtime), AppConfig + repository + cubit
    files/                  FileDownloadService (bearer download to the temp dir, system viewer)
    l10n/                   LocaleCubit, context.l10n, errorMessage()/errorText() (errors.<code>)
    lookups/                LookupsRepository (per language, ETag)
    models/                 shared domain: enums, Rules, lookups, FileRef, OrganizationSummary, Me
    money/                  Money (integer halalas), Vat, MoneyFormat, parseAmountInput
    network/                NetworkStatusCubit + interceptor (offline banner)
    push/                   PushService, FirebasePushService / NoopPushService, PushRegistrar
    realtime/               RealtimeClient + ReverbRealtimeClient, CompetitionChannelHub, UnreadCountCubit
    router/                 go_router (auth/gate redirects, 5-tab shell, root-navigator routes),
                            DeepLinkRouter (S11), gate screens
    session/                SessionCubit (token + Me)
    storage/                TokenStore (Keychain/Keystore), PreferencesStore
    theme/                  tokens, derived colours, semantic ThemeExtension, typography, spacing, ThemeData
    time/                   ServerClock, KsaTime, BafoDateFormat
    utils/                  digits normalisation, validators (S7 rules)
  features/<feature>/{data,domain,presentation}
                            data + domain for every app v1 module (auth, profile, team, home,
                            competitions, invitations, live, billing, notifications);
                            screens: auth (M02, M06–M13), competition overview (/competitions/:id),
                            plan status (M58); placeholders for the phase-2 tabs
  l10n/                     app_ar.arb (template), app_en.arb, generated/
  widgets/                  UI kit (import widgets/widgets.dart)
assets/brand/mark.svg       vector mark (copied from assets/brand/02_logo_files/vector-source)
assets/fonts/               IBM Plex Sans Arabic + Inter (OFL 1.1), bundled
assets/splash/              native splash art (generated)
tool/generate_tokens.dart   brand JSON → lib/core/theme/tokens.dart
tool/brand/generate_brand_assets.py   launcher icons, notification icon, splash art
```

## How the core works

- **HTTP.** `ApiClient` wraps Dio and never leaks a `DioException`. Every call returns `ApiResponse` (`data`, `meta`) or throws `ApiException`, which has these fields:
  - `code`: a server or client code;
  - `message`: already localised by the server;
  - `fieldErrors`: the envelope's `errors`;
  - `details`;
  - `statusCode`.

  Every request sends these headers:
  - `Accept: application/json`;
  - `Accept-Language` (the app language);
  - `Authorization: Bearer` (when signed in);
  - `X-Platform`;
  - `X-App-Version` (from `package_info_plus`);
  - `X-Request-Id`.

  Client-side failures use the codes `network_error`, `timeout`, `cancelled` and `bad_response`. `errorMessage(l10n, error)` picks the server message first, then a local string.
- **Session.** `SessionCubit` owns the Sanctum token and `Me`.
  - Start-up restores a stored token with `GET /me` (a 401 → signed out as expired; offline → signed in without `Me`).
  - Login and OTP verification return `AuthTokenPayload` (`Me` + token); `device_name` is "{model} · {platform}".
  - A 401 on a request that carried a token expires the session. The login screen then says why.
  - Sign-out removes the registered push device, revokes the token (best effort) and always forgets it locally.
  - A language switch is saved with `PATCH /me {locale}` and refreshes server-localised data.
- **Router.** `appRedirect` first applies the app gate: 426 leads to `/update-required`, and 503 `maintenance` leads to `/maintenance`. Then it applies auth: unknown → `/splash`, signed out → `/login?from=…`, signed in → away from login.
  - `from` only accepts in-app paths.
  - Tabs: Home `/home`, Competitions (participant) `/competitions`, My competitions (issuer) `/my-competitions`, Notifications `/notifications`, Account `/account`.
  - Nest feature routes under their tab. Follow the canonical deep links in CONVENTIONS §4.3, for example `/competitions/:id/live`.
- **Time.** `ServerClock` takes `meta.server_time` from every response (`ServerTimeInterceptor`). It uses the midpoint of the round trip, takes the median of the last 3 samples and flags round trips over 2 s.
  - Use `clock.now()` and `remainingUntil()`, never `DateTime.now()`, for anything about bidding.
  - `KsaTime` formats instants in Asia/Riyadh with Western digits.
- **Money.** `Money(amountMinor, currency: 'SAR')` stays in integers.
  - Display: `MoneyFormat.format` gives `1,250.50 ر.س` in Arabic and `SAR 1,250.50` in English, always with two decimals.
  - Input: `Money.tryParse` accepts Arabic-Indic digits and at most two decimals.
  - VAT: `Vat.of` rounds half up, exactly like the API.
- **Realtime.** `RealtimeClient.subscribePrivate(RealtimeChannels.…)` returns a subscription whose `events([name])` stream carries Laravel `broadcastAs` names (`RealtimeEvents.liveUpdated`, …).
  - Settings come from app-config (`configure`); channel auth posts form fields to `/broadcasting/auth` through `ApiClient`.
  - Subscriptions survive reconnects, reconfiguration and `suspend`/`resume` (30 s in the background, then the socket closes; resume reconnects).
  - It disconnects on sign-out.
  - **`CompetitionChannelHub`** shares one subscription per competition (issuer or participant channel; none for invitees). Each `acquire` handle has its own `v` gate: `liveSnapshots` only carries newer snapshots, and REST snapshots go through `acceptSnapshot`. `resyncRequests` fires after a reconnect or an app resume (ARCHITECTURE §9.4).
  - **`UnreadCountCubit`** follows `user.{id}` for the shell badge and republishes `notification.created`.
- **App config and gates.** `AppConfigCubit` loads `GET /app-config` at start and on resume (cached for offline starts): `min_version` → update screen, `maintenance` → maintenance screen (retried every 60 s), realtime settings → the client. 403 `account_inactive`/`organization_suspended` on an authenticated request opens the account gate (support contacts, sign out).
- **Network.** `NetworkStatusCubit` goes offline on transport failures, probes `GET /time` every 10 s, and comes back on any answer or a connected socket; the offline banner sits above every screen.
- **Deep links.** `DeepLinkRouter.map(route)` is the S11 table (unknown → `/notifications`); `open` marks the notification read and pushes the location (signed out, it goes through the login `from`).
- **Files.** `FileDownloadService` downloads `download_path` with the bearer header to the temporary directory and opens it with the system viewer (`AttachmentTile`).
- **Dates.** `BafoDateFormat`: long date, time, date-time, deadline («… بتوقيت الرياض»), relative (< 7 days), machine (`… (KSA)`), Riyadh picker conversions; Western digits always (R-M3).
- **Push.** See [Push notifications](#push-notifications): `FirebasePushService` when the build carries the Firebase configuration, `NoopPushService` otherwise. The permission is asked in context (after a sign-in, a first join or publish, or from settings), never at start-up.

## Design system

- **Tokens.** `core/theme/tokens.dart` is generated from `assets/brand/04_ui_color_tokens/bafo_colors.json`. Never edit it by hand. `derived_colors.dart` holds the roles the package lacks: dark mode and AA text variants. These are PROPOSED in `docs/01_findings/05_brand.md` and still need sign-off.
- **Accessibility.** Filled primary buttons use green-dark `#0B7A55` (5.34:1 with white). Brand green `#0E9F6E` is kept for the mark only (option B, strict AA, §2.3).
- **Semantic colours.** `context.semanticColors` provides `leading` (green), `outbid` (amber, never red), `destructive` (red), `sponsored`, `warning` and `info`. Always pair a colour with an icon and a label.
- **Type.** IBM Plex Sans Arabic for Arabic, Inter for English, each as the other's fallback. Letter spacing is always 0. Numbers that change live (`MoneyText`, `CountdownText`) use tabular figures.
- **Kit (`lib/widgets`).** Phase 1 added: direction/format/status chips (S2, with the closing-soon and extended pills), access/result chips, `FeesCoveredBadge`, `StandingBadge`, `StandingBanner` (throttled live region), `CompetitionCountdown` (targets, extension banner, «جارٍ الإغلاق…», announcements), `MoneyInputField`, `RulesSummaryCard`, `KeyValueList`, `InfoNotice`, `StatTile`, `MeterBar`, `AttachmentTile`, `PhoneField`, `OtpField`, `PasswordField` (rule checklist), `DigitsField`, `SearchField`, `DateTimeField` (Riyadh), `ConsentCheckbox`, `SegmentedFilter`, `StepperHeader`, `CooldownButton`, reason/image/multi-select sheets, `ForbiddenState`, `NotFoundState`, `OfflineBanner`, `MarkdownView`, `LanguageSwitchButton`, `Ltr`/`ltrIsolate`. The scaffold kit:
  - `BafoButton`: filled, tonal, outline, text and destructive variants, plus a loading state.
  - Form and layout: `BafoTextField`, `BafoDropdown`, `BafoCard`, `SectionHeader`, `BafoAppBar` (mark only; the wordmark is never live text).
  - Status and numbers: `StatusPill`, `CountdownText` (ServerClock; turns amber in the last 5 minutes), `MoneyText`.
  - States: `EmptyState`, `ErrorState`, `LoadingSkeleton` / `LoadingSkeletonList`.
  - Overlays: `showBafoBottomSheet`, `showConfirmDialog` (a themed Material dialog on both platforms), `BafoToast`.
  - Brand: `OrgAvatar`, `BrandMark`.

## Localisation

- The template is `lib/l10n/app_ar.arb`. `app_en.arb` must have the same keys; `test/l10n_test.dart` enforces this.
- Keys are the canonical dot path in lowerCamelCase (CONVENTIONS §6.2), for example `auth.login.title` becomes `authLoginTitle`.
- Direction-dependent text uses one key with an ICU `select` on `direction`. Plurals use ICU `plural`; Arabic needs its 6 forms.
- There are no hard-coded UI strings, and product copy has no exclamation marks.
- `flutter pub get` (or `flutter gen-l10n`) regenerates `lib/l10n/generated/`.
- The language is Arabic unless the user picked English. A switch is on the login screen and on the Account tab, and the choice is stored in `PreferencesStore`.

## Brand assets

`python3 tool/brand/generate_brand_assets.py` regenerates the following from the brand package. It needs Pillow and macOS `sips`.

- **Android legacy icons:** the delivered dark icons.
- **Android adaptive icon:**
  - background `#1C1F26` (a colour resource);
  - a **corrected foreground**, re-drawn from `icon_master.svg`. Its farthest point is 31 dp from the centre, inside the 33 dp safe zone. The delivered foreground reached 38 dp and was clipped by circular masks (05_brand.md §2.7).
  - a **monochrome** themed layer: a white silhouette with a knock-out gap between the chevrons.
- **Notification icon:** `@drawable/ic_stat_bafo`, a white silhouette at 24 dp, plus `@color/notification_color`. Firebase will use it once added.
- **iOS AppIcon:** every size in `Contents.json`. It uses the delivered 1024, 180, 152 and 120 files and resizes the rest from 1024 with `sips`. All icons are opaque RGB.
- **Splash art:** under `assets/splash/`. Then run `dart run flutter_native_splash:create` (config in `flutter_native_splash.yaml`): charcoal `#1C1F26` with the colour mark in light and dark mode, including the Android 12+ splash API.

## Not done yet

Every screen of SCREENS.md §3.3 is built (phase 2). `docs/build/handoff/mobile.md` has the routes per feature, the client decisions, the API notes and the review (§8).

- Dead files to delete (unreachable since phase 2; the review could not delete them): `lib/features/competitions/presentation/competition_overview_screen.dart`, `competition_overview_cubit.dart`, `competition_routes.dart`, `issued_competitions_screen.dart`, `participating_competitions_screen.dart`, and `lib/features/profile/presentation/profile_screen.dart`. With them go the `CompetitionOverviewCubit` group of `test/features/overview_and_billing_cubits_test.dart`, `competitionDetailRoute` in the router, the overview fallback of `IssuerCompetitionScreen`, and the ARB keys only they use (handoff §8.3).
- `FirebasePushService` (CONVENTIONS §5.1) waits for a Firebase project. When it lands, also add the FCM meta-data for `ic_stat_bafo`, register the device (`DevicesRepository`) and store its id under `PreferenceKeys.pushDeviceId`.
- **Secure storage.** `flutter_secure_storage` 11 has no `encryptedSharedPreferences` option any more. Its default is Keystore-wrapped AES-GCM, and backups are excluded by the manifest.
- `file_picker` picks the avatar and the logo through the system picker (Android `ACTION_GET_CONTENT`, iOS `PHPicker`), so neither platform asks for a storage permission. `NSPhotoLibraryUsageDescription` is in `ios/Runner/Info.plist` (localised in `ar.lproj`/`en.lproj`). A camera option would need `image_picker` and `NSCameraUsageDescription`.
- **Attachments.** Files are downloaded into the app's cache and opened through `open_filex`'s FileProvider. The storage and media permissions that `open_filex` declares are removed in `AndroidManifest.xml` (`tools:node="remove"`, Google Play photo and video permissions policy); `test/platform_release_config_test.dart` guards this. `open_filex` is the one plugin that still needs CocoaPods (no Swift Package Manager support), and Flutter warns that this will become an error.
- **Privacy manifest.** `ios/Runner/PrivacyInfo.xcprivacy` declares the required-reason APIs that the app and the plugins without their own manifest use: UserDefaults `CA92.1`, file timestamps `C617.1` (`package_info_plus`) and disk space `E174.1` (`device_info_plus`). The Flutter engine ships its own manifest. Re-check the list when a plugin is added, for example with `nm -u` on `Runner.app/Runner`.
- **Release signing.** The client's Android upload keystore (Play App Signing) and the iOS team, certificates and profiles do not exist yet.
