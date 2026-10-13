import 'dart:async';

import 'package:audioplayers/audioplayers.dart';
import 'package:bafo/core/storage/preferences_store.dart';
import 'package:bafo/features/live/domain/live_models.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:material_ui/material_ui.dart';

/// One of the three bundled tones (FEEDBACK_R1.md §6.3).
enum LiveSound {
  positive('sounds/positive.wav'),
  negative('sounds/negative.wav'),
  negativeSoft('sounds/negative_soft.wav');

  const LiveSound(this.asset);

  /// Path under `assets/` (the audioplayers `AssetSource` prefix).
  final String asset;
}

/// A vibration pattern (§6.2 table).
enum LiveHaptic { light, medium, heavy, heavyTwice }

/// What a [LiveSignal] does on mobile (§6.2): one sound and one haptic
/// pattern. The toast text is chosen by the screen (ARB).
({LiveSound sound, LiveHaptic haptic}) liveFeedbackOf(LiveSignal signal) =>
    switch (signal) {
      LiveSignal.becameLeader => (
        sound: LiveSound.positive,
        haptic: LiveHaptic.medium,
      ),
      LiveSignal.keptLead => (
        sound: LiveSound.positive,
        haptic: LiveHaptic.light,
      ),
      LiveSignal.lostLead => (
        sound: LiveSound.negative,
        haptic: LiveHaptic.heavyTwice,
      ),
      LiveSignal.offerNotLeading => (
        sound: LiveSound.negativeSoft,
        haptic: LiveHaptic.heavy,
      ),
      LiveSignal.bestImproved => (
        sound: LiveSound.positive,
        haptic: LiveHaptic.medium,
      ),
      LiveSignal.offerNoImprovement || LiveSignal.unknown => (
        sound: LiveSound.negativeSoft,
        haptic: LiveHaptic.light,
      ),
    };

/// Keeps one signal per [window] (§6.2 debounce): a new signal inside the
/// window plays only when its priority is higher than the last one played
/// (`lost_lead > became_leader > offer_not_leading > kept_lead`; for the
/// issuer `best_improved > offer_no_improvement`).
final class LiveSignalDebouncer {
  LiveSignalDebouncer({
    this.window = const Duration(milliseconds: 1500),
    DateTime Function()? now,
  }) : _now = now ?? DateTime.now;

  final Duration window;
  final DateTime Function() _now;

  LiveSignal? _last;
  DateTime? _lastAt;

  /// True when [signal] should play now.
  bool admit(LiveSignal signal) {
    final now = _now();
    final last = _last;
    final lastAt = _lastAt;
    if (last != null &&
        lastAt != null &&
        now.difference(lastAt) < window &&
        signal.priority <= last.priority) {
      return false;
    }
    _last = signal;
    _lastAt = now;
    return true;
  }

  void reset() {
    _last = null;
    _lastAt = null;
  }
}

/// Sounds and vibration of the live rooms (FEEDBACK_R1.md §6). One mute
/// switch per device («الأصوات والاهتزاز», [PreferenceKeys.liveFeedback]),
/// on by default. Screens call [play] only for snapshots they applied
/// (`v` newer than the last one) and never for REST resyncs; nothing plays
/// while the app is in the background.
abstract interface class LiveFeedbackService {
  /// The mute switch, as a listenable for the room header icon.
  ValueListenable<bool> get enabled;

  Future<void> setEnabled(bool value);

  /// Plays [signal] (sound, then haptics) unless muted or debounced.
  /// Returns whether it played.
  Future<bool> play(LiveSignal signal);

  Future<void> dispose();
}

/// Reads the mute switch from [PreferencesStore]; storage errors leave the
/// default (on).
bool readLiveFeedbackEnabled(PreferencesStore? preferences) {
  if (preferences == null) return true;
  try {
    return preferences.getString(PreferenceKeys.liveFeedback) != 'off';
  } on Object catch (error) {
    debugPrint('Reading the live feedback switch failed: $error');
    return true;
  }
}

/// Shared mute and debounce logic; subclasses make the sound and the
/// vibration.
abstract class BaseLiveFeedbackService implements LiveFeedbackService {
  BaseLiveFeedbackService({
    PreferencesStore? preferences,
    LiveSignalDebouncer? debouncer,
  }) : _preferences = preferences,
       _debouncer = debouncer ?? LiveSignalDebouncer(),
       _enabled = ValueNotifier(readLiveFeedbackEnabled(preferences));

  final PreferencesStore? _preferences;
  final LiveSignalDebouncer _debouncer;
  final ValueNotifier<bool> _enabled;

  @override
  ValueListenable<bool> get enabled => _enabled;

  @override
  Future<void> setEnabled(bool value) async {
    _enabled.value = value;
    final preferences = _preferences;
    if (preferences == null) return;
    try {
      await preferences.setString(
        PreferenceKeys.liveFeedback,
        value ? 'on' : 'off',
      );
    } on Object catch (error) {
      debugPrint('Saving the live feedback switch failed: $error');
    }
  }

  @override
  Future<bool> play(LiveSignal signal) async {
    if (!_enabled.value || signal == LiveSignal.unknown) return false;
    if (!_debouncer.admit(signal)) return false;
    final feedback = liveFeedbackOf(signal);
    await Future.wait([
      playSound(feedback.sound),
      vibrate(feedback.haptic),
    ]);
    return true;
  }

  @protected
  Future<void> playSound(LiveSound sound);

  @protected
  Future<void> vibrate(LiveHaptic haptic);

  @override
  Future<void> dispose() async => _enabled.dispose();
}

/// The production service: `audioplayers` for the bundled WAVs (the iOS
/// silent switch is respected) and [HapticFeedback] for vibration.
class AudioLiveFeedbackService extends BaseLiveFeedbackService {
  AudioLiveFeedbackService({super.preferences, super.debouncer});

  AudioPlayer? _player;

  AudioPlayer _ensurePlayer() {
    final existing = _player;
    if (existing != null) return existing;
    final player = AudioPlayer(playerId: 'bafo-live-feedback')
      ..setReleaseMode(ReleaseMode.stop).ignore();
    unawaited(
      player
          .setAudioContext(
            AudioContextConfig(
              // §6.2: the ring/silent switch mutes the sounds (iOS ambient
              // category, Android ringtone usage). iOS ambient already mixes
              // with other audio; Android requests no focus.
              respectSilence: true,
              focus: defaultTargetPlatform == TargetPlatform.iOS
                  ? AudioContextConfigFocus.gain
                  : AudioContextConfigFocus.mixWithOthers,
            ).build(),
          )
          .catchError((Object error) {
            debugPrint('Audio context unavailable: $error');
          }),
    );
    return _player = player;
  }

  @override
  Future<void> playSound(LiveSound sound) async {
    try {
      final player = _ensurePlayer();
      await player.stop();
      await player.play(AssetSource(sound.asset), mode: PlayerMode.lowLatency);
    } on Object catch (error) {
      // Sound is a bonus: the toast and the haptics still happen.
      debugPrint('Live sound failed: $error');
    }
  }

  @override
  Future<void> vibrate(LiveHaptic haptic) async {
    try {
      switch (haptic) {
        case LiveHaptic.light:
          await HapticFeedback.lightImpact();
        case LiveHaptic.medium:
          await HapticFeedback.mediumImpact();
        case LiveHaptic.heavy:
          await HapticFeedback.heavyImpact();
        case LiveHaptic.heavyTwice:
          await HapticFeedback.heavyImpact();
          await Future<void>.delayed(const Duration(milliseconds: 150));
          await HapticFeedback.heavyImpact();
      }
    } on Object catch (error) {
      debugPrint('Haptics failed: $error');
    }
  }

  @override
  Future<void> dispose() async {
    final player = _player;
    _player = null;
    if (player != null) {
      try {
        await player.dispose();
      } on Object catch (error) {
        debugPrint('Disposing the live player failed: $error');
      }
    }
    await super.dispose();
  }
}

/// Records what would play (tests, previews). [NoopLiveFeedbackService] is
/// this with nothing observed.
class RecordingLiveFeedbackService extends BaseLiveFeedbackService {
  RecordingLiveFeedbackService({super.preferences, super.debouncer});

  final List<LiveSound> sounds = [];
  final List<LiveHaptic> haptics = [];

  @override
  Future<void> playSound(LiveSound sound) async => sounds.add(sound);

  @override
  Future<void> vibrate(LiveHaptic haptic) async => haptics.add(haptic);
}

/// Plays nothing; used where no service is provided (isolated widgets).
class NoopLiveFeedbackService extends RecordingLiveFeedbackService {
  NoopLiveFeedbackService();
}

extension LiveFeedbackContext on BuildContext {
  /// The app's service, or a silent one without a provider (widget tests).
  LiveFeedbackService get liveFeedback {
    try {
      return read<LiveFeedbackService>();
    } on ProviderNotFoundException {
      return _silent;
    }
  }
}

final LiveFeedbackService _silent = NoopLiveFeedbackService();
