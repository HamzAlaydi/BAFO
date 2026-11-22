import 'dart:convert';

import 'package:bafo/app/app.dart';
import 'package:bafo/app/dependencies.dart';
import 'package:bafo/core/push/push_service.dart';
import 'package:bafo/core/router/app_shell.dart';
import 'package:bafo/core/session/session_cubit.dart';
import 'package:bafo/core/storage/preferences_store.dart';
import 'package:bafo/features/participant/presentation/participant_competition_screen.dart';
import 'package:flutter/widgets.dart';
import 'package:flutter_test/flutter_test.dart';

import '../../helpers/fake_push.dart';
import '../../helpers/fakes.dart';
import '../../helpers/scope.dart';

/// Push in the running app with Firebase configured (a [FakePushService]):
/// registration on sign-in, restore, token refresh and sign-out; the offer
/// after a sign-in; foreground messages; taps that open the right screen.
void main() {
  late AppDependencies deps;
  late FakePushService push;
  late StubAdapter http;
  late InMemoryPreferencesStore preferences;

  final competitionId =
      fixtureData('competition_supplier_a_live_final_window')['id'] as String;

  Future<void> pumpApp(
    WidgetTester tester, {
    String? token,
    Map<String, String> stored = const {},
    String scope = 'core',
    (int, Object?)? Function(String method, String path)? answer,
  }) async {
    final fixtures = fixtureAdapter({
      'GET /app-config': 'app_config',
      'GET /time': 'time',
      'GET /me': 'me_issuer',
      'POST /auth/login': 'auth_login_supplier_a',
      'GET /notifications/unread-count': 'notifications_unread_count',
      'GET /competitions/$competitionId':
          'competition_supplier_a_live_final_window',
      'GET /competitions/$competitionId/attachments':
          'attachments_supplier_a_live_initial',
    });
    http = StubAdapter((options) {
      final path = options.uri.path.replaceFirst('/api/app/v1', '');
      final answered = answer?.call(options.method, path);
      if (answered != null) return answered;
      if (options.method == 'GET' && path == '/app-config') {
        final flags = scope == 'full' ? ScopeFlags.full : ScopeFlags.core;
        return (
          200,
          {
            'data': ScopeFlags.appConfigJson(flags, scope: scope),
            'meta': <String, Object>{},
          },
        );
      }
      if (options.method == 'POST' && path == '/devices') {
        final body = options.data as Map<String, dynamic>;
        return (
          201,
          {
            'data': {
              'id': 'device-${body['token']}',
              'platform': body['platform'],
              'device_name': body['device_name'],
              'app_version': body['app_version'],
              'last_seen_at': '2026-11-22T10:00:00Z',
            },
            'meta': <String, Object>{},
          },
        );
      }
      if (options.method == 'DELETE' && path.startsWith('/devices/')) {
        return (204, null);
      }
      return fixtures.handler(options);
    });
    preferences = InMemoryPreferencesStore({
      PreferenceKeys.onboardingSeen: '1',
      ...stored,
    });
    deps = AppDependencies.wire(
      env: testEnv(),
      tokens: InMemoryTokenStore(token),
      preferences: preferences,
      realtime: FakeRealtimeClient(),
      httpClientAdapter: http,
      push: push,
    );
    addTearDown(deps.dispose);
    await tester.pumpWidget(BafoApp(dependencies: deps));
    await tester.pumpAndSettle();
  }

  List<String> calls(String method, String prefix) => [
    for (final request in http.requests)
      if (request.options.method == method &&
          request.options.uri.path.contains('/api/app/v1$prefix'))
        request.options.uri.path.replaceFirst('/api/app/v1', ''),
  ];

  Map<String, dynamic> lastDeviceBody() => jsonDecode(
    http.requests
        .lastWhere(
          (r) => r.options.method == 'POST' && r.options.path == 'devices',
        )
        .body!,
  ) as Map<String, dynamic>;

  Future<void> signIn(WidgetTester tester) async {
    Future<void> enter(String key, String text) => tester.enterText(
      find.descendant(
        of: find.byKey(Key(key)),
        matching: find.byType(EditableText),
      ),
      text,
    );
    await enter('login.email', 'supplier-a.owner@demo.bafo.test');
    await enter('login.password', 'secret');
    await tester.tap(find.byKey(const Key('login.submit')));
    await tester.pumpAndSettle();
  }

  // The live competition screen ticks a countdown: it never settles.
  Future<void> openScreen(WidgetTester tester) async {
    for (var i = 0; i < 10; i++) {
      await tester.pump(const Duration(milliseconds: 200));
    }
  }

  setUp(() => push = FakePushService());
  tearDown(() => push.close());

  testWidgets(
    'a restored session registers the device silently when the OS allows it',
    (tester) async {
      await pumpApp(tester, token: 'stored');

      expect(find.byType(AppShell), findsOneWidget);
      expect(calls('POST', '/devices'), ['/devices']);
      expect(lastDeviceBody(), {
        'token': 'fcm-token-1',
        'platform': 'android',
        'device_name': 'BAFO',
        'app_version': '1.0.0',
      });
      expect(
        preferences.getString(PreferenceKeys.pushDeviceId),
        'device-fcm-token-1',
      );
      // No offer on a restored session.
      await tester.pump(AppShell.pushOfferDelay);
      await tester.pumpAndSettle();
      expect(find.text('فعّلوا التنبيهات الفورية'), findsNothing);
      expect(push.permissionRequests, 0);
    },
  );

  testWidgets(
    'after a sign-in the app explains push, asks the OS (Android 13+), '
    'then registers the device (scope full)',
    (tester) async {
      push.permission = PushPermission.denied; // Android 13+ before asking
      await pumpApp(tester, scope: 'full');

      await signIn(tester);
      expect(find.byType(AppShell), findsOneWidget);
      expect(calls('POST', '/devices'), isEmpty);

      await tester.pump(AppShell.pushOfferDelay);
      await tester.pumpAndSettle();
      expect(find.text('فعّلوا التنبيهات الفورية'), findsOneWidget);

      await tester.tap(find.byKey(const Key('push.allow')));
      await tester.pumpAndSettle();

      expect(push.permissionRequests, 1);
      expect(calls('POST', '/devices'), ['/devices']);
      expect(lastDeviceBody()['device_name'], 'BAFO');
      expect(
        find.text('فُعِّلت التنبيهات الفورية على هذا الجهاز.'),
        findsOneWidget,
      );
      expect(preferences.getString(PreferenceKeys.pushExplainerShown), '1');
    },
  );

  testWidgets(
    'the minimal core app never prompts after a sign-in, and keeps the '
    'explainer for a later full release',
    (tester) async {
      push.permission = PushPermission.denied;
      await pumpApp(tester);

      await signIn(tester);
      await tester.pump(AppShell.pushOfferDelay);
      await tester.pumpAndSettle();

      expect(find.text('فعّلوا التنبيهات الفورية'), findsNothing);
      expect(push.permissionRequests, 0);
      expect(calls('POST', '/devices'), isEmpty);
      expect(preferences.getString(PreferenceKeys.pushExplainerShown), isNull);
    },
  );

  testWidgets('core still registers a device the OS already allows', (
    tester,
  ) async {
    await pumpApp(tester);

    await signIn(tester);

    expect(calls('POST', '/devices'), ['/devices']);
    expect(push.permissionRequests, 0);
  });

  testWidgets('a session the API rejects invalidates the push token (no DELETE '
      'possible)', (tester) async {
    await pumpApp(
      tester,
      token: 'revoked',
      answer: (method, path) => method == 'GET' && path == '/me'
          ? (
              401,
              {
                'message': 'Unauthenticated.',
                'code': 'unauthenticated',
                'errors': <String, Object>{},
              },
            )
          : null,
    );

    expect(deps.session.state, const SessionUnauthenticated(expired: true));
    expect(push.deletedTokens, 1);
    expect(calls('POST', '/devices'), isEmpty);
    expect(calls('DELETE', '/devices/'), isEmpty);
  });

  testWidgets(
    'a sign-out whose DELETE /devices fails (offline) invalidates the push '
    'token and still signs out',
    (tester) async {
      var offline = false;
      await pumpApp(
        tester,
        token: 'stored',
        answer: (method, path) =>
            offline && method == 'DELETE' && path.startsWith('/devices/')
            ? (503, {'message': 'Unavailable', 'code': 'server_error'})
            : null,
      );
      expect(push.deletedTokens, 0);

      offline = true;
      final signedOut = deps.session.signOut();
      await tester.pumpAndSettle();
      await signedOut;

      expect(deps.session.state.isAuthenticated, isFalse);
      expect(push.deletedTokens, 1);
      expect(
        preferences.getString(PreferenceKeys.pushDeviceId),
        'device-fcm-token-1',
      );
    },
  );

  testWidgets('no offer after a sign-in when the OS already allows push', (
    tester,
  ) async {
    await pumpApp(tester);

    await signIn(tester);
    await tester.pump(AppShell.pushOfferDelay);
    await tester.pumpAndSettle();

    expect(find.text('فعّلوا التنبيهات الفورية'), findsNothing);
    expect(calls('POST', '/devices'), ['/devices']);
    expect(push.permissionRequests, 0);
  });

  testWidgets('a foreground notification shows with «فتح», which opens it', (
    tester,
  ) async {
    await pumpApp(tester, token: 'stored');

    push.messages.add(
      PushMessage(
        title: 'دعوة إلى منافسة',
        body: 'دعتكم «شركة المصدر» إلى منافسة',
        data: {
          'type': 'competition.invited',
          'notification_id': '01jbzq4m1x2a3b4c5d6e7f8g9h',
          'subject_type': 'competition',
          'subject_id': competitionId,
          'route': '/competitions/$competitionId',
        },
      ),
    );
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('push.foreground')), findsOneWidget);
    expect(find.text('دعوة إلى منافسة'), findsOneWidget);
    expect(find.text('دعتكم «شركة المصدر» إلى منافسة'), findsOneWidget);

    await tester.tap(find.text('فتح'));
    await openScreen(tester);

    expect(find.byType(ParticipantCompetitionScreen), findsOneWidget);
    expect(calls('POST', '/notifications/'), [
      '/notifications/01jbzq4m1x2a3b4c5d6e7f8g9h/read',
    ]);
  });

  testWidgets('tapping a system notification opens its competition', (
    tester,
  ) async {
    await pumpApp(tester, token: 'stored');

    push.opened.add(
      PushMessage(
        title: 't',
        body: 'b',
        data: {'route': '/competitions/$competitionId'},
      ),
    );
    await openScreen(tester);

    expect(find.byType(ParticipantCompetitionScreen), findsOneWidget);
  });

  testWidgets(
    'a refreshed token replaces the registration; sign-out removes it',
    (tester) async {
      await pumpApp(tester, token: 'stored');
      expect(
        preferences.getString(PreferenceKeys.pushDeviceId),
        'device-fcm-token-1',
      );

      push.tokenRefreshes.add('fcm-token-2');
      await tester.pumpAndSettle();

      expect(lastDeviceBody()['token'], 'fcm-token-2');
      expect(calls('DELETE', '/devices/'), ['/devices/device-fcm-token-1']);
      expect(
        preferences.getString(PreferenceKeys.pushDeviceId),
        'device-fcm-token-2',
      );

      final signedOut = deps.session.signOut();
      await tester.pumpAndSettle();
      await signedOut;

      expect(calls('DELETE', '/devices/'), [
        '/devices/device-fcm-token-1',
        '/devices/device-fcm-token-2',
      ]);
      expect(preferences.getString(PreferenceKeys.pushDeviceId), isNull);
      // The API removed the device: the token stays valid for the next user.
      expect(push.deletedTokens, 0);

      // Signed out: a refresh is not registered for nobody.
      push.tokenRefreshes.add('fcm-token-3');
      await tester.pumpAndSettle();
      expect(lastDeviceBody()['token'], 'fcm-token-2');
    },
  );
}
