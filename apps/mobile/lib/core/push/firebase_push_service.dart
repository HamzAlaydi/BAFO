import 'dart:async';

import 'package:bafo/core/push/push_service.dart';
import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/foundation.dart';

/// The push service of this build: [FirebasePushService] when the Firebase
/// configuration was bundled, [NoopPushService] otherwise.
///
/// The configuration is the platform's own file, never committed:
/// `android/app/google-services.json` (the Gradle build applies the
/// google-services plugin only when it exists) and
/// `ios/Runner/GoogleService-Info.plist` (copied into the app bundle only
/// when it exists; the Xcode project never references it, README.md "Push").
/// Without it `Firebase.initializeApp()` fails, and push is simply off: no
/// prompt, no token, nothing sent to the API.
Future<PushService> createPushService({required String platform}) async {
  try {
    await Firebase.initializeApp();
  } on Object catch (error) {
    final reason = '$error'.split('\n').first;
    debugPrint('Push notifications off (Firebase not configured): $reason');
    return const NoopPushService();
  }
  return FirebasePushService(FirebaseMessaging.instance, platform: platform);
}

/// [PushService] over firebase_messaging.
///
/// The API publishes through Amazon SNS: FCM HTTP v1 for Android (the FCM
/// registration token), APNs directly for iOS (the APNs device token, not
/// the FCM one). Notifications the system shows in the background open the
/// app through [onMessageOpenedApp]; in the foreground the system shows
/// nothing and [onMessage] lets the app show them.
final class FirebasePushService implements PushService {
  FirebasePushService(this._messaging, {required this.platform});

  final FirebaseMessaging _messaging;

  /// `ios` or `android` (`ClientInfo.platform`).
  final String platform;

  bool get _ios => platform == 'ios';

  /// How long [deviceToken] waits for APNs after the permission on iOS.
  static const Duration apnsTokenWait = Duration(seconds: 5);

  @override
  bool get isAvailable => true;

  @override
  Future<void> initialize() async {
    // iOS: no system banner while the app is open; the app shows its own
    // (Android never shows one in the foreground).
    if (_ios) {
      await _messaging.setForegroundNotificationPresentationOptions();
    }
  }

  @override
  Future<PushPermission> requestPermission() async {
    try {
      return _permission(
        (await _messaging.requestPermission()).authorizationStatus,
      );
    } on Object catch (error) {
      debugPrint('Push permission request failed: $error');
      return PushPermission.notDetermined;
    }
  }

  @override
  Future<PushPermission> permissionStatus() async {
    try {
      return _permission(
        (await _messaging.getNotificationSettings()).authorizationStatus,
      );
    } on Object catch (error) {
      debugPrint('Push permission status failed: $error');
      return PushPermission.notDetermined;
    }
  }

  @override
  Future<String?> deviceToken() async {
    try {
      if (_ios) return await _apnsToken();
      // SNS sends FCM HTTP v1 messages to the registration token (the
      // `message.token` field), which getToken() returns; register() gives a
      // Firebase Installation ID, a different, direct-send target.
      // ignore: deprecated_member_use
      final token = await _messaging.getToken();
      return token == null || token.isEmpty ? null : token;
    } on Object catch (error) {
      debugPrint('Push token unavailable: $error');
      return null;
    }
  }

  /// The APNs token arrives shortly after the permission is granted.
  Future<String?> _apnsToken() async {
    final deadline = DateTime.now().add(apnsTokenWait);
    while (true) {
      final token = await _messaging.getAPNSToken();
      if (token != null && token.isNotEmpty) return token;
      if (DateTime.now().isAfter(deadline)) return null;
      await Future<void>.delayed(const Duration(milliseconds: 500));
    }
  }

  @override
  Stream<String> get onTokenRefresh => _ios
      // APNs tokens are registered on every sign-in; FCM tokens do not apply.
      ? const Stream.empty()
      // ignore: deprecated_member_use
      : _messaging.onTokenRefresh.where((token) => token.isNotEmpty);

  @override
  Future<void> deleteToken() async {
    // iOS registers the APNs device token, which only the OS retires.
    if (_ios) return;
    try {
      // The registration token of getToken() (not the installation id that
      // unregister() retires): FCM then answers UNREGISTERED to SNS.
      // ignore: deprecated_member_use
      await _messaging.deleteToken();
    } on Object catch (error) {
      debugPrint('Push token not deleted: $error');
    }
  }

  @override
  Stream<PushMessage> get onMessage =>
      FirebaseMessaging.onMessage.map(_message);

  @override
  Stream<PushMessage> get onMessageOpenedApp async* {
    try {
      final initial = await _messaging.getInitialMessage();
      if (initial != null) yield _message(initial);
    } on Object catch (error) {
      debugPrint('Initial push message unavailable: $error');
    }
    yield* FirebaseMessaging.onMessageOpenedApp.map(_message);
  }

  static PushMessage _message(RemoteMessage message) => PushMessage(
    title: message.notification?.title,
    body: message.notification?.body,
    data: {
      for (final MapEntry(:key, :value) in message.data.entries)
        if (value != null) key: '$value',
    },
  );

  static PushPermission _permission(AuthorizationStatus status) =>
      switch (status) {
        AuthorizationStatus.authorized => PushPermission.granted,
        AuthorizationStatus.provisional => PushPermission.provisional,
        AuthorizationStatus.denied ||
        AuthorizationStatus.deniedPermanently => PushPermission.denied,
        AuthorizationStatus.notDetermined => PushPermission.notDetermined,
      };
}
