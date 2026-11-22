import 'package:bafo/core/config/app_config.dart';
import 'package:equatable/equatable.dart';
import 'package:flutter/foundation.dart';

/// Build-time configuration, passed with `--dart-define` or
/// `--dart-define-from-file=env/dev.json` (see env/dev.example.json).
///
/// | Key              | Default                                          |
/// |------------------|--------------------------------------------------|
/// | API_BASE_URL     | http://10.0.2.2:8000/api/app/v1 (iOS: localhost) |
/// |                  | (required, https, in release builds)             |
/// | REVERB_AUTH_URL  | {API origin}/broadcasting/auth                   |
/// | REVERB_APP_KEY   | empty: realtime off until app-config provides it |
/// | REVERB_HOST      | 10.0.2.2 (iOS simulator: localhost)              |
/// | REVERB_PORT      | 8085                                             |
/// | REVERB_SCHEME    | http (http or https)                             |
///
/// 10.0.2.2 is the host machine as seen from the Android emulator.
///
/// Realtime settings normally come from `GET /app-config` (ARCHITECTURE.md
/// §9.1); see [resolveRealtime]. The REVERB_* defines above are the fallback
/// before app-config loads, and explicit defines override the server values.
///
/// The defaults are for local development only. A release build needs
/// `API_BASE_URL=https://…` (scripts/build-mobile-prod.sh passes it) and
/// refuses to start without it: release builds are HTTPS-only, so the dev
/// default could never connect (PRODUCTION_READINESS.json).
@immutable
final class Env {
  const Env({
    required this.apiBaseUrl,
    required this.broadcastingAuthUrl,
    required this.realtime,
    this.realtimeOverrides = const RealtimeOverrides(),
  });

  /// Reads the compile-time defines. [platform] picks the local dev host.
  ///
  /// Throws a [StateError] in a release build whose defines point anywhere
  /// but an HTTPS server (see [Env.fromDefines]).
  factory Env.fromEnvironment({TargetPlatform? platform}) => Env.fromDefines(
    apiBaseUrl: _apiBaseUrl,
    reverbAuthUrl: _reverbAuthUrl,
    reverbAppKey: _reverbAppKey,
    reverbHost: _reverbHost,
    reverbPort: _reverbPort,
    reverbScheme: _reverbScheme,
    platform: platform,
  );

  /// Builds the configuration from raw define values (empty means unset).
  ///
  /// With [release] (`kReleaseMode` in the app) it fails fast instead of
  /// falling back to the local dev host: API_BASE_URL must be an `https` URL
  /// to a real host, and REVERB_AUTH_URL / REVERB_SCHEME, when set, must be
  /// TLS too. A build made without scripts/build-mobile-prod.sh (a plain
  /// `flutter build appbundle`, an Xcode archive) then breaks at first start
  /// with a clear message, not on users' phones with a silent dead network.
  @visibleForTesting
  factory Env.fromDefines({
    String apiBaseUrl = '',
    String reverbAuthUrl = '',
    String reverbAppKey = '',
    String reverbHost = '',
    String reverbPort = '',
    String reverbScheme = '',
    TargetPlatform? platform,
    bool release = kReleaseMode,
  }) {
    if (release) {
      _checkReleaseDefines(
        apiBaseUrl: apiBaseUrl,
        reverbAuthUrl: reverbAuthUrl,
        reverbScheme: reverbScheme,
      );
    }
    final devHost = (platform ?? defaultTargetPlatform) == TargetPlatform.iOS
        ? 'localhost'
        : '10.0.2.2';
    final apiBase = Uri.parse(
      _nonEmpty(apiBaseUrl) ?? 'http://$devHost:8000/api/app/v1',
    );
    final scheme = (_nonEmpty(reverbScheme) ?? 'http').toLowerCase();

    return Env(
      apiBaseUrl: apiBase,
      broadcastingAuthUrl: Uri.parse(
        _nonEmpty(reverbAuthUrl) ??
            apiBase.replace(path: '/broadcasting/auth').toString(),
      ),
      realtime: RealtimeConfig(
        appKey: reverbAppKey,
        host: _nonEmpty(reverbHost) ?? devHost,
        port: int.tryParse(reverbPort) ?? 8085,
        useTls: scheme == 'https' || scheme == 'wss',
      ),
      realtimeOverrides: RealtimeOverrides(
        appKey: _nonEmpty(reverbAppKey),
        host: _nonEmpty(reverbHost),
        port: int.tryParse(reverbPort),
        scheme: _nonEmpty(reverbScheme)?.toLowerCase(),
      ),
    );
  }

  static void _checkReleaseDefines({
    required String apiBaseUrl,
    required String reverbAuthUrl,
    required String reverbScheme,
  }) {
    const hint =
        'Build store releases with scripts/build-mobile-prod.sh, or pass '
        '--dart-define=API_BASE_URL=https://<api-host>/api/app/v1.';
    if (apiBaseUrl.isEmpty) {
      throw StateError(
        'API_BASE_URL is not set: this release build would use the local '
        'development API. $hint',
      );
    }
    if (!_isTlsUrlToRealHost(apiBaseUrl)) {
      throw StateError(
        'API_BASE_URL must be an https URL to a real host in a release build '
        '(got "$apiBaseUrl"). $hint',
      );
    }
    if (reverbAuthUrl.isNotEmpty && !_isTlsUrlToRealHost(reverbAuthUrl)) {
      throw StateError(
        'REVERB_AUTH_URL must be an https URL to a real host in a release '
        'build (got "$reverbAuthUrl").',
      );
    }
    final scheme = reverbScheme.toLowerCase();
    if (scheme.isNotEmpty && scheme != 'https' && scheme != 'wss') {
      throw StateError(
        'REVERB_SCHEME must be https or wss in a release build '
        '(got "$reverbScheme").',
      );
    }
  }

  /// `https://host/...` where host is not loopback or the emulator's alias
  /// for the dev machine.
  static bool _isTlsUrlToRealHost(String value) {
    final uri = Uri.tryParse(value);
    if (uri == null || uri.scheme != 'https' || uri.host.isEmpty) {
      return false;
    }
    final host = uri.host.toLowerCase();
    return !_isLoopback(host) &&
        host != '10.0.2.2' &&
        host != '0.0.0.0' &&
        !host.endsWith('.localhost');
  }

  static const String _apiBaseUrl = String.fromEnvironment('API_BASE_URL');
  static const String _reverbAuthUrl = String.fromEnvironment(
    'REVERB_AUTH_URL',
  );
  static const String _reverbAppKey = String.fromEnvironment('REVERB_APP_KEY');
  static const String _reverbHost = String.fromEnvironment('REVERB_HOST');
  static const String _reverbPort = String.fromEnvironment('REVERB_PORT');
  static const String _reverbScheme = String.fromEnvironment('REVERB_SCHEME');

  /// First-party API root, e.g. `http://10.0.2.2:8000/api/app/v1`.
  final Uri apiBaseUrl;

  /// Laravel channel-auth endpoint for private Reverb channels
  /// (ARCHITECTURE.md §9.1: `POST /broadcasting/auth`).
  final Uri broadcastingAuthUrl;

  /// Realtime settings from the build: used until app-config arrives.
  final RealtimeConfig realtime;

  /// REVERB_* values that were set explicitly at build time.
  final RealtimeOverrides realtimeOverrides;

  /// The Reverb settings to use, from the server's app-config:
  /// * explicit build defines win (a phone on the LAN, a tunnel);
  /// * a loopback host (`localhost`, `127.0.0.1`) from the server is replaced
  ///   by the API host, because the device reaches the dev machine the same
  ///   way for both (the Android emulator's `10.0.2.2`, ARCHITECTURE.md §9.1);
  /// * an empty server key keeps the build key (realtime off when both are
  ///   empty).
  RealtimeConfig resolveRealtime(ServerRealtime server) {
    final overrides = realtimeOverrides;
    final serverHost = server.host.isEmpty ? apiBaseUrl.host : server.host;
    final scheme = overrides.scheme ?? server.scheme.toLowerCase();
    return RealtimeConfig(
      appKey: overrides.appKey ?? (server.key.isEmpty ? realtime.appKey : server.key),
      host: overrides.host ??
          (_isLoopback(serverHost) ? apiBaseUrl.host : serverHost),
      port: overrides.port ?? server.port,
      useTls: scheme == 'https' || scheme == 'wss',
    );
  }

  static bool _isLoopback(String host) =>
      host == 'localhost' || host == '127.0.0.1' || host == '::1';

  static String? _nonEmpty(String value) => value.isEmpty ? null : value;
}

/// Build-time REVERB_* defines that override the server's realtime settings.
@immutable
final class RealtimeOverrides {
  const RealtimeOverrides({this.appKey, this.host, this.port, this.scheme});

  final String? appKey;
  final String? host;
  final int? port;
  final String? scheme;
}

/// Where the Reverb WebSocket lives.
@immutable
final class RealtimeConfig extends Equatable {
  const RealtimeConfig({
    required this.appKey,
    required this.host,
    required this.port,
    required this.useTls,
  });

  /// Public Pusher/Reverb app key (`REVERB_APP_KEY`). Not a secret.
  final String appKey;
  final String host;
  final int port;
  final bool useTls;

  /// Realtime stays off until an app key is known.
  bool get enabled => appKey.isNotEmpty;

  @override
  List<Object?> get props => [appKey, host, port, useTls];
}
