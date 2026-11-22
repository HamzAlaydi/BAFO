import java.util.Base64
import java.util.Properties

plugins {
    id("com.android.application")
    // The Flutter Gradle Plugin must be applied after the Android and Kotlin Gradle plugins.
    id("dev.flutter.flutter-gradle-plugin")
}

// Push notifications (Firebase Cloud Messaging, sent by the API through Amazon SNS). The Firebase
// project's android/app/google-services.json is not in the repository (git-ignored); copy it here
// to build with push. Without it the google-services plugin is not applied, the build is the same
// as before, and the app runs with push off (lib/core/push/firebase_push_service.dart).
if (file("google-services.json").isFile) {
    apply(plugin = "com.google.gms.google-services")
} else {
    logger.lifecycle("google-services.json not found in android/app: building without Firebase (push off)")
}

// Release signing with the Play upload key. Each value comes from an environment variable
// (CI) or from android/key.properties (local, git-ignored); never from the repository.
//
//   ANDROID_KEYSTORE_PATH      storeFile=      (absolute, or relative to android/)
//   ANDROID_KEYSTORE_PASSWORD  storePassword=
//   ANDROID_KEY_ALIAS          keyAlias=
//   ANDROID_KEY_PASSWORD       keyPassword=    (defaults to the store password)
//
// Without a keystore, release builds are signed with the debug key so `flutter run --release`
// (with an https API_BASE_URL) keeps working locally; scripts/build-mobile-prod.sh refuses to
// make a store build that way.
val keyProperties =
    Properties().apply {
        val file = rootProject.file("key.properties")
        if (file.isFile) file.inputStream().use { load(it) }
    }

fun releaseSigningValue(
    env: String,
    property: String,
): String? =
    System.getenv(env)?.takeIf { it.isNotBlank() }
        ?: keyProperties.getProperty(property)?.takeIf { it.isNotBlank() }

val uploadKeystorePath = releaseSigningValue("ANDROID_KEYSTORE_PATH", "storeFile")

// A store build (release signed with the upload key) must carry the production API, or it would
// ship the local development default (http://10.0.2.2:8000), which an HTTPS-only release build
// cannot even reach. The Flutter tool passes the --dart-define values to Gradle as the
// `dart-defines` property (base64, comma separated); a plain `flutter build appbundle` or an
// Android Studio "Generate Signed Bundle" without API_BASE_URL fails here instead of uploading.
// lib/core/config/env.dart refuses the same at start for any release build.
val dartDefines: Map<String, String> =
    (findProperty("dart-defines") as String?)
        .orEmpty()
        .split(',')
        .filter { it.isNotBlank() }
        .map { String(Base64.getDecoder().decode(it), Charsets.UTF_8) }
        .associate { it.substringBefore('=') to it.substringAfter('=', "") }

val storeBuildProblem: String? =
    dartDefines["API_BASE_URL"].orEmpty().let { apiBaseUrl ->
        when {
            uploadKeystorePath == null -> null
            apiBaseUrl.isEmpty() ->
                "API_BASE_URL is not set for a release build signed with the upload key. " +
                    "Build store releases with scripts/build-mobile-prod.sh, or pass " +
                    "--dart-define=API_BASE_URL=https://<api-host>/api/app/v1."
            !Regex("^https://[^/?#:@]+(:[0-9]+)?/.*$").matches(apiBaseUrl) ->
                "API_BASE_URL must be an https URL for a release build signed with the upload " +
                    "key (got '$apiBaseUrl')."
            else -> null
        }
    }

android {
    namespace = "sa.bafo.app"
    compileSdk = 36
    ndkVersion = flutter.ndkVersion

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    defaultConfig {
        applicationId = "sa.bafo.app"
        // Android 7.0+. Keystore-backed secure storage and TLS 1.2 defaults are reliable from here.
        minSdk = 24
        // Android 16, the level Google Play requires for new apps and updates from
        // 31 August 2026, and the latest stable level this Flutter release supports.
        targetSdk = 36
        versionCode = flutter.versionCode
        versionName = flutter.versionName
    }

    signingConfigs {
        if (uploadKeystorePath != null) {
            create("upload") {
                val storePass =
                    releaseSigningValue("ANDROID_KEYSTORE_PASSWORD", "storePassword")
                        ?: error("ANDROID_KEYSTORE_PASSWORD (or storePassword in key.properties) is not set")
                storeFile = rootProject.file(uploadKeystorePath)
                storePassword = storePass
                keyAlias = releaseSigningValue("ANDROID_KEY_ALIAS", "keyAlias")
                    ?: error("ANDROID_KEY_ALIAS (or keyAlias in key.properties) is not set")
                keyPassword = releaseSigningValue("ANDROID_KEY_PASSWORD", "keyPassword") ?: storePass
            }
        }
    }

    buildTypes {
        release {
            // The upload key when configured (see above), else the debug key (local only;
            // Google Play rejects debug-signed bundles).
            signingConfig = signingConfigs.findByName("upload") ?: signingConfigs.getByName("debug")
        }
    }
}

// Checked when a release variant actually builds (assembleRelease, bundleRelease), so debug
// builds and Gradle syncs are never blocked.
tasks.named { it == "preReleaseBuild" }.configureEach {
    val problem = storeBuildProblem
    doFirst {
        if (problem != null) throw GradleException(problem)
    }
}

kotlin {
    compilerOptions {
        jvmTarget = org.jetbrains.kotlin.gradle.dsl.JvmTarget.JVM_17
    }
}

flutter {
    source = "../.."
}
