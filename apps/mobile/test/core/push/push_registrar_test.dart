import 'package:bafo/core/api/api_client.dart';
import 'package:bafo/core/api/api_exception.dart';
import 'package:bafo/core/push/push_registrar.dart';
import 'package:bafo/core/push/push_service.dart';
import 'package:bafo/core/storage/preferences_store.dart';
import 'package:bafo/features/notifications/data/notifications_repository.dart';
import 'package:bafo/features/notifications/domain/notification_models.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mocktail/mocktail.dart';

import '../../helpers/fake_push.dart';
import '../../helpers/fakes.dart';

class _MockDevices extends Mock implements DevicesRepository {}

void main() {
  late _MockDevices devices;
  late InMemoryPreferencesStore preferences;
  late FakePushService push;
  const client = ClientInfo(platform: 'android', appVersion: '1.2.3');

  setUp(() {
    devices = _MockDevices();
    preferences = InMemoryPreferencesStore();
    push = FakePushService();
  });
  tearDown(() => push.close());

  PushRegistrar build({PushService? service}) => PushRegistrar(
    push: service ?? push,
    devices: devices,
    preferences: preferences,
    client: client,
    deviceName: 'Pixel 8 · android',
  );

  void answerRegister(String token, String id) => when(
    () => devices.register(
      token: token,
      platform: 'android',
      deviceName: 'Pixel 8 · android',
      appVersion: '1.2.3',
    ),
  ).thenAnswer((_) async => Device(id: id, platform: 'android'));

  group('PushRegistrar', () {
    test('registers the token and keeps the device id', () async {
      answerRegister('fcm-token-1', 'device-1');

      final device = await build().registerCurrentToken();

      expect(device?.id, 'device-1');
      expect(preferences.getString(PreferenceKeys.pushDeviceId), 'device-1');
    });

    test('a new token replaces the previous registration', () async {
      preferences.values[PreferenceKeys.pushDeviceId] = 'device-old';
      answerRegister('fcm-token-2', 'device-new');
      when(() => devices.unregister('device-old')).thenAnswer((_) async {});

      await build().register('fcm-token-2');

      expect(preferences.getString(PreferenceKeys.pushDeviceId), 'device-new');
      verify(() => devices.unregister('device-old')).called(1);
    });

    test('the same token again keeps its registration', () async {
      preferences.values[PreferenceKeys.pushDeviceId] = 'device-1';
      answerRegister('fcm-token-1', 'device-1');

      await build().register('fcm-token-1');

      verifyNever(() => devices.unregister(any()));
    });

    test('syncs silently when the OS already allows notifications', () async {
      answerRegister('fcm-token-1', 'device-1');

      expect(await build().syncIfPermitted(), isTrue);
      expect(push.permissionRequests, 0);
    });

    test('never prompts nor registers without the permission', () async {
      for (final permission in [
        PushPermission.denied,
        PushPermission.notDetermined,
      ]) {
        push.permission = permission;
        expect(await build().syncIfPermitted(), isFalse);
      }
      expect(push.permissionRequests, 0);
      verifyZeroInteractions(devices);
    });

    test('does nothing when push is off (no Firebase)', () async {
      final registrar = build(service: const NoopPushService());

      expect(await registrar.syncIfPermitted(), isFalse);
      registrar.offerAfterSignIn();
      expect(registrar.takeSignInOffer(), isFalse);
      verifyZeroInteractions(devices);
    });

    test('a failed sync is not an error', () async {
      when(
        () => devices.register(
          token: any(named: 'token'),
          platform: any(named: 'platform'),
          deviceName: any(named: 'deviceName'),
          appVersion: any(named: 'appVersion'),
        ),
      ).thenThrow(const ApiException(code: ApiErrorCode.network));

      expect(await build().syncIfPermitted(), isFalse);
      expect(preferences.getString(PreferenceKeys.pushDeviceId), isNull);
    });

    test('sign-out removes the device and forgets its id', () async {
      preferences.values[PreferenceKeys.pushDeviceId] = 'device-1';
      when(() => devices.unregister('device-1')).thenAnswer((_) async {});

      await build().unregister();

      expect(preferences.getString(PreferenceKeys.pushDeviceId), isNull);
      expect(push.deletedTokens, 0);
    });

    test('a device the API already removed (404) is forgotten too', () async {
      preferences.values[PreferenceKeys.pushDeviceId] = 'device-1';
      when(() => devices.unregister('device-1'))
          .thenThrow(const ApiException(code: 'not_found', statusCode: 404));

      await build().unregister();

      expect(preferences.getString(PreferenceKeys.pushDeviceId), isNull);
      expect(push.deletedTokens, 0);
    });

    test('other sign-out failures invalidate the push token, keep the id '
        'and surface', () async {
      preferences.values[PreferenceKeys.pushDeviceId] = 'device-1';
      when(() => devices.unregister('device-1'))
          .thenThrow(const ApiException(code: ApiErrorCode.network));

      await expectLater(build().unregister(), throwsA(isA<ApiException>()));
      expect(preferences.getString(PreferenceKeys.pushDeviceId), 'device-1');
      expect(push.deletedTokens, 1);
      expect(push.token, isNull);
    });

    test(
      'a failure outside the API client invalidates the token too',
      () async {
        preferences.values[PreferenceKeys.pushDeviceId] = 'device-1';
        when(() => devices.unregister('device-1'))
            .thenThrow(StateError('boom'));

        await expectLater(build().unregister(), throwsA(isA<StateError>()));
        expect(push.deletedTokens, 1);
      },
    );

    test('discarding the token is a no-op when push is off', () async {
      await build(service: const NoopPushService()).discardToken();

      expect(push.deletedTokens, 0);
    });

    test('the sign-in offer is taken once', () {
      final registrar = build()..offerAfterSignIn();

      expect(registrar.takeSignInOffer(), isTrue);
      expect(registrar.takeSignInOffer(), isFalse);
    });
  });
}
