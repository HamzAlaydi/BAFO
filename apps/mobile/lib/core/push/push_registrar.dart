import 'package:bafo/core/api/api_client.dart';
import 'package:bafo/core/api/api_exception.dart';
import 'package:bafo/core/push/push_service.dart';
import 'package:bafo/core/storage/preferences_store.dart';
import 'package:bafo/features/notifications/data/notifications_repository.dart';
import 'package:bafo/features/notifications/domain/notification_models.dart';
import 'package:flutter/foundation.dart';

/// Keeps this device's push registration on the API (`POST /devices`,
/// `DELETE /devices/{id}`, API.md §1.8) in step with the platform token.
///
/// * [syncIfPermitted] on every sign-in or restored session: registers the
///   current token when the OS permission is already granted (Android 12 and
///   older, or granted earlier). It never prompts.
/// * [register] on a token refresh, and after the permission prompt.
/// * [unregister] before sign-out, while the session token still works.
/// * [discardToken] when the session ended without that: the API rejected
///   the session (expired, or revoked by a password reset or change
///   elsewhere), or the sign-out `DELETE /devices` failed (offline). The
///   platform token is invalidated so this phone gets no more pushes for the
///   previous user (the API also drops a device with its revoked session).
///
/// The device id (not the push token) is kept in [PreferencesStore]; a new
/// registration that the API gives another id (a new token) removes the
/// previous one.
class PushRegistrar {
  PushRegistrar({
    required this.push,
    required this._devices,
    required this._preferences,
    required this._client,
    this._deviceName,
  });

  final PushService push;
  final DevicesRepository _devices;
  final PreferencesStore _preferences;
  final ClientInfo _client;
  final String? _deviceName;

  bool _promptAfterSignIn = false;

  /// `device_name` sent with the token ("Pixel 8 · android").
  String? get deviceName => _deviceName;

  /// The registered device id on this phone, if any.
  String? get deviceId {
    final id = _preferences.getString(PreferenceKeys.pushDeviceId);
    return id == null || id.isEmpty ? null : id;
  }

  /// Registers the current token. Null when there is no token (push not
  /// configured, no permission yet, APNs not ready). Throws [ApiException].
  Future<Device?> registerCurrentToken() async {
    final token = await push.deviceToken();
    if (token == null || token.isEmpty) return null;
    return register(token);
  }

  /// `POST /devices` with [token]; keeps the returned id.
  Future<Device> register(String token) async {
    final device = await _devices.register(
      token: token,
      platform: _client.platform,
      deviceName: _deviceName,
      appVersion: _client.appVersion,
    );
    final previous = deviceId;
    await _preferences.setString(PreferenceKeys.pushDeviceId, device.id);
    if (previous != null && previous != device.id) {
      // The old token is dead: drop its registration (best effort).
      try {
        await _devices.unregister(previous);
      } on ApiException catch (error) {
        debugPrint('Removing the previous push device failed: ${error.code}');
      }
    }
    return device;
  }

  /// Registers the token when the permission is already granted. Returns
  /// whether the device is registered. Never throws.
  Future<bool> syncIfPermitted() async {
    if (!push.isAvailable) return false;
    try {
      final permission = await push.permissionStatus();
      if (permission != PushPermission.granted &&
          permission != PushPermission.provisional) {
        return false;
      }
      return await registerCurrentToken() != null;
    } on ApiException catch (error) {
      debugPrint('Push registration failed: ${error.code}');
      return false;
    }
  }

  /// Sign-out step: `DELETE /devices/{id}`. The id is forgotten once the API
  /// confirms, or answers 404 (the device was already removed, e.g. its
  /// token was reported invalid). Any other failure invalidates the platform
  /// token instead ([discardToken]) and is rethrown; the id is kept, so the
  /// next sign-in of the same user removes that registration.
  Future<void> unregister() async {
    final id = deviceId;
    if (id == null) return;
    try {
      await _devices.unregister(id);
    } on ApiException catch (error) {
      if (error.statusCode != 404) {
        await discardToken();
        rethrow;
      }
    } on Object {
      await discardToken();
      rethrow;
    }
    await _preferences.remove(PreferenceKeys.pushDeviceId);
  }

  /// Invalidates this device's platform token ([PushService.deleteToken]),
  /// so the registration the API may still hold receives nothing. Never
  /// throws.
  Future<void> discardToken() async {
    if (!push.isAvailable) return;
    try {
      await push.deleteToken();
    } on Object catch (error) {
      debugPrint('Discarding the push token failed: $error');
    }
  }

  /// Marks that the user just signed in: the app offers push once, after the
  /// home screen appears (`showPushExplainerAfterSignIn`).
  void offerAfterSignIn() {
    if (push.isAvailable) _promptAfterSignIn = true;
  }

  /// Whether a post-sign-in offer is due; consumes it.
  bool takeSignInOffer() {
    final due = _promptAfterSignIn;
    _promptAfterSignIn = false;
    return due;
  }
}
