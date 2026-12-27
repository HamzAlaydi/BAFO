// Store-release guards on the native project files (PRODUCTION_READINESS.json: Google Play
// photo and video permissions, iOS privacy manifest, HTTPS-only release builds).
// scripts/build-mobile-prod.sh checks the built APK and AAB themselves (merged manifest,
// cleartext, 16 KB alignment, signer); these tests catch a regression before anyone builds.
// The Gradle and Xcode guards below stop a store build without the production API
// (lib/core/config/env.dart refuses the same at start; test/core/config/env_test.dart).
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

String _read(String path) => File(path).readAsStringSync();

void main() {
  group('Android', () {
    final manifest = _read('android/app/src/main/AndroidManifest.xml');

    test('plugin storage and media permissions are removed from the merged manifest', () {
      const removed = [
        'READ_EXTERNAL_STORAGE',
        'WRITE_EXTERNAL_STORAGE',
        'MANAGE_EXTERNAL_STORAGE',
        'READ_MEDIA_IMAGES',
        'READ_MEDIA_VIDEO',
        'READ_MEDIA_AUDIO',
        'READ_MEDIA_VISUAL_USER_SELECTED',
      ];
      expect(
        manifest,
        contains('xmlns:tools="http://schemas.android.com/tools"'),
      );
      for (final permission in removed) {
        expect(
          manifest,
          matches(
            RegExp(
              r'<uses-permission\s+android:name="android\.permission\.' +
                  permission +
                  r'"\s+tools:node="remove"\s*/>',
            ),
          ),
          reason: '$permission must carry tools:node="remove"',
        );
      }
    });

    test('release builds are HTTPS-only', () {
      expect(manifest, isNot(contains('usesCleartextTraffic')));
      expect(
        manifest,
        contains(
          'android:networkSecurityConfig="@xml/network_security_config"',
        ),
      );
      final config = _read(
        'android/app/src/main/res/xml/network_security_config.xml',
      );
      expect(config, contains('cleartextTrafficPermitted="false"'));
      expect(config, isNot(contains('cleartextTrafficPermitted="true"')));
    });

    test('targets the API level Google Play requires', () {
      final gradle = _read('android/app/build.gradle.kts');
      final target = RegExp(r'targetSdk = (\d+)').firstMatch(gradle)?.group(1);
      expect(int.parse(target!), greaterThanOrEqualTo(36));
      expect(gradle, contains('signingConfigs.findByName("upload")'));
    });

    test('an upload-signed release build needs an https API_BASE_URL', () {
      final gradle = _read('android/app/build.gradle.kts');
      expect(gradle, contains('findProperty("dart-defines")'));
      expect(gradle, contains('dartDefines["API_BASE_URL"]'));
      expect(gradle, contains('uploadKeystorePath == null -> null'));
      expect(
        gradle,
        matches(
          RegExp(
            r'tasks\.named \{ it == "preReleaseBuild" \}\.configureEach \{'
            r'[^}]*doFirst \{\s*if \(problem != null\) throw GradleException\(problem\)',
          ),
        ),
      );
    });
  });

  group('iOS', () {
    test('the privacy manifest declares the required-reason APIs in use', () {
      final manifest = _read('ios/Runner/PrivacyInfo.xcprivacy');
      for (final entry in const {
        'NSPrivacyAccessedAPICategoryUserDefaults': 'CA92.1',
        'NSPrivacyAccessedAPICategoryFileTimestamp': 'C617.1',
        'NSPrivacyAccessedAPICategoryDiskSpace': 'E174.1',
      }.entries) {
        expect(
          manifest,
          matches(
            RegExp(
              '${entry.key}</string>\\s*<key>NSPrivacyAccessedAPITypeReasons</key>'
              '\\s*<array>\\s*<string>${entry.value}</string>',
            ),
          ),
          reason: entry.key,
        );
      }
      expect(
        manifest,
        matches(RegExp(r'<key>NSPrivacyTracking</key>\s*<false/>')),
      );
    });

    test('the privacy manifest is copied into the app bundle', () {
      final project = _read('ios/Runner.xcodeproj/project.pbxproj');
      expect(
        project,
        contains(
          '/* PrivacyInfo.xcprivacy in Resources */ = {isa = PBXBuildFile;',
        ),
      );
      final resources = RegExp(
        r'97C146EC1CF9000F007C117D /\* Resources \*/ = \{[^}]*PrivacyInfo\.xcprivacy in Resources',
      );
      expect(project, matches(resources));
    });

    test(
      'Info.plist: export compliance and a purpose string for each permission',
      () {
        final plist = _read('ios/Runner/Info.plist');
        expect(
          plist,
          matches(
            RegExp(r'<key>ITSAppUsesNonExemptEncryption</key>\s*<false/>'),
          ),
        );
        final usageKeys = RegExp(r'<key>(NS\w+UsageDescription)</key>')
            .allMatches(plist)
            .map((match) => match.group(1)!)
            .toSet();
        // file_picker (avatar and logo from the photo library).
        expect(usageKeys, contains('NSPhotoLibraryUsageDescription'));
        for (final language in const ['ar', 'en']) {
          final strings = _read('ios/Runner/$language.lproj/InfoPlist.strings');
          for (final key in usageKeys) {
            expect(strings, contains('"$key" = "'), reason: '$language: $key');
          }
        }
      },
    );

    test('Release and Profile drop NSAllowsLocalNetworking (HTTPS only)', () {
      final project = _read('ios/Runner.xcodeproj/project.pbxproj');
      expect(
        project,
        contains('Delete :NSAppTransportSecurity:NSAllowsLocalNetworking'),
      );
      expect(
        project,
        matches(
          RegExp(
            r'Thin Binary \*/,\s*B4F0A0072F00000100BAF001 /\* Release ATS: HTTPS only \*/,',
          ),
        ),
      );
    });

    test('an archive without an https API_BASE_URL fails', () {
      final project = _read('ios/Runner.xcodeproj/project.pbxproj');
      final phase = RegExp(
        r'B4F0A0072F00000100BAF001 /\* Release ATS: HTTPS only \*/ = \{.*?shellScript = "(.*?)";\n',
        dotAll: true,
      ).firstMatch(project)?.group(1);
      expect(phase, isNotNull);
      expect(phase, contains(r'if [ \"${ACTION}\" = \"install\" ]; then'));
      expect(phase, contains(r'${DART_DEFINES}'));
      expect(phase, contains('API_BASE_URL=*)'));
      expect(phase, contains(r'https://?*) ;;'));
      expect(phase, contains('exit 1'));
    });
  });
}
