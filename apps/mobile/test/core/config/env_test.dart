import 'package:bafo/core/config/env.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  group('Env.fromDefines in debug builds', () {
    test('without defines: the local dev API (emulator alias on Android)', () {
      final env = Env.fromDefines(
        platform: TargetPlatform.android,
        release: false,
      );
      expect(env.apiBaseUrl, Uri.parse('http://10.0.2.2:8000/api/app/v1'));
      expect(
        env.broadcastingAuthUrl,
        Uri.parse('http://10.0.2.2:8000/broadcasting/auth'),
      );
      expect(env.realtime.host, '10.0.2.2');
      expect(env.realtime.enabled, isFalse);
    });

    test('iOS simulator uses localhost', () {
      final env = Env.fromDefines(platform: TargetPlatform.iOS, release: false);
      expect(env.apiBaseUrl.host, 'localhost');
    });

    test('this test run is not a release build', () {
      expect(kReleaseMode, isFalse);
      expect(Env.fromEnvironment, returnsNormally);
    });
  });

  group('Env.fromDefines in release builds', () {
    test('API_BASE_URL is required: no silent fallback to the dev host', () {
      expect(
        () => Env.fromDefines(release: true),
        throwsA(
          isA<StateError>().having(
            (error) => error.message,
            'message',
            allOf(
              contains('API_BASE_URL is not set'),
              contains('scripts/build-mobile-prod.sh'),
            ),
          ),
        ),
      );
    });

    for (final url in const [
      'http://api.bafo.sa/api/app/v1',
      'https://10.0.2.2:8000/api/app/v1',
      'https://localhost/api/app/v1',
      'https://127.0.0.1/api/app/v1',
      'https://[::1]/api/app/v1',
      'https://app.localhost/api/app/v1',
      'api.bafo.sa/api/app/v1',
      'https:///api/app/v1',
    ]) {
      test('API_BASE_URL $url is refused', () {
        expect(
          () => Env.fromDefines(apiBaseUrl: url, release: true),
          throwsA(isA<StateError>()),
        );
      });
    }

    test(
      'an https API_BASE_URL is accepted; realtime waits for app-config',
      () {
        final env = Env.fromDefines(
          apiBaseUrl: 'https://d222222abcdef8.cloudfront.net/api/app/v1',
          release: true,
        );
        expect(
          env.apiBaseUrl,
          Uri.parse('https://d222222abcdef8.cloudfront.net/api/app/v1'),
        );
        expect(
          env.broadcastingAuthUrl,
          Uri.parse('https://d222222abcdef8.cloudfront.net/broadcasting/auth'),
        );
        expect(env.realtime.enabled, isFalse);
        expect(env.realtimeOverrides.host, isNull);
        expect(env.realtimeOverrides.appKey, isNull);
      },
    );

    test('REVERB_AUTH_URL and REVERB_SCHEME must be TLS when set', () {
      expect(
        () => Env.fromDefines(
          apiBaseUrl: 'https://api.bafo.sa/api/app/v1',
          reverbAuthUrl: 'http://api.bafo.sa/broadcasting/auth',
          release: true,
        ),
        throwsA(isA<StateError>()),
      );
      expect(
        () => Env.fromDefines(
          apiBaseUrl: 'https://api.bafo.sa/api/app/v1',
          reverbScheme: 'http',
          release: true,
        ),
        throwsA(isA<StateError>()),
      );
      final env = Env.fromDefines(
        apiBaseUrl: 'https://api.bafo.sa/api/app/v1',
        reverbAuthUrl: 'https://api.bafo.sa/broadcasting/auth',
        reverbHost: 'ws.bafo.sa',
        reverbPort: '443',
        reverbScheme: 'WSS',
        release: true,
      );
      expect(env.realtime.useTls, isTrue);
      expect(env.realtimeOverrides.scheme, 'wss');
    });
  });
}
