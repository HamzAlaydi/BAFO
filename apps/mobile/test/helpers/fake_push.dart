import 'dart:async';

import 'package:bafo/core/push/push_service.dart';

/// A [PushService] of a build with Firebase configured, driven by the test:
/// set [permission] and [token], add to [messages] (foreground),
/// [opened] (taps) and [tokenRefreshes].
class FakePushService implements PushService {
  FakePushService({
    this.permission = PushPermission.granted,
    this.token = 'fcm-token-1',
    this.grantOnRequest = PushPermission.granted,
  });

  PushPermission permission;
  String? token;

  /// What the OS prompt answers ([requestPermission] also updates
  /// [permission]).
  PushPermission grantOnRequest;
  int permissionRequests = 0;

  /// How many times [deleteToken] ran (it also clears [token]).
  int deletedTokens = 0;

  final StreamController<PushMessage> messages =
      StreamController<PushMessage>.broadcast();
  final StreamController<PushMessage> opened =
      StreamController<PushMessage>.broadcast();
  final StreamController<String> tokenRefreshes =
      StreamController<String>.broadcast();

  @override
  bool get isAvailable => true;

  @override
  Future<void> initialize() async {}

  @override
  Future<PushPermission> requestPermission() async {
    permissionRequests++;
    return permission = grantOnRequest;
  }

  @override
  Future<PushPermission> permissionStatus() async => permission;

  @override
  Future<String?> deviceToken() async => token;

  @override
  Stream<String> get onTokenRefresh => tokenRefreshes.stream;

  @override
  Future<void> deleteToken() async {
    deletedTokens++;
    token = null;
  }

  @override
  Stream<PushMessage> get onMessage => messages.stream;

  @override
  Stream<PushMessage> get onMessageOpenedApp => opened.stream;

  Future<void> close() async {
    await messages.close();
    await opened.close();
    await tokenRefreshes.close();
  }
}
