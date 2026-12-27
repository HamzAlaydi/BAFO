import 'package:equatable/equatable.dart';

/// Result of asking the user for notification permission.
enum PushPermission { granted, provisional, denied, notDetermined }

/// A received push notification.
final class PushMessage extends Equatable {
  const PushMessage({this.title, this.body, this.data = const {}});

  final String? title;
  final String? body;

  /// Deep-link payload of the API (ARCHITECTURE.md §11.1), all strings:
  /// `{type, notification_id, subject_type, subject_id, route}`.
  final Map<String, String> data;

  @override
  List<Object?> get props => [title, body, data];
}

/// Push notifications, behind an interface so the app runs without Firebase.
///
/// [NoopPushService] is used when the build has no Firebase configuration
/// (no `android/app/google-services.json`, no
/// `ios/Runner/GoogleService-Info.plist`); `FirebasePushService`
/// (firebase_messaging) otherwise. The API sends through Amazon SNS: FCM on
/// Android, APNs on iOS, so the iOS device token is the APNs token.
abstract interface class PushService {
  /// Whether this build can receive push at all (Firebase configured).
  bool get isAvailable;

  Future<void> initialize();

  /// Asks the OS for permission (Android 13+ `POST_NOTIFICATIONS`, the iOS
  /// prompt). Call it in context (after an explanation), never at app start.
  Future<PushPermission> requestPermission();

  /// The current permission, without prompting.
  Future<PushPermission> permissionStatus();

  /// Device token to register with the API, or null if unavailable.
  Future<String?> deviceToken();

  /// New device tokens issued by the platform (register them again).
  Stream<String> get onTokenRefresh;

  /// Invalidates this device's token, so pushes sent to it fail and the API
  /// drops the registration on its next send (SNS disables the endpoint).
  /// For a session that ended without `DELETE /devices` succeeding. Android
  /// (FCM token) only: an iOS APNs token cannot be retired from the app, so
  /// there the API's session link removes the device. Never throws; the next
  /// [deviceToken] is a new token.
  Future<void> deleteToken();

  /// Messages received while the app is in the foreground (the system shows
  /// nothing then; the app does).
  Stream<PushMessage> get onMessage;

  /// Notifications the user tapped to open the app, starting with the one
  /// that launched it, if any.
  Stream<PushMessage> get onMessageOpenedApp;
}

/// [PushService] that does nothing. Used when Firebase is not configured.
final class NoopPushService implements PushService {
  const NoopPushService();

  @override
  bool get isAvailable => false;

  @override
  Future<void> initialize() async {}

  @override
  Future<PushPermission> requestPermission() async =>
      PushPermission.notDetermined;

  @override
  Future<PushPermission> permissionStatus() async =>
      PushPermission.notDetermined;

  @override
  Future<String?> deviceToken() async => null;

  @override
  Stream<String> get onTokenRefresh => const Stream.empty();

  @override
  Future<void> deleteToken() async {}

  @override
  Stream<PushMessage> get onMessage => const Stream.empty();

  @override
  Stream<PushMessage> get onMessageOpenedApp => const Stream.empty();
}
