import 'package:bafo/core/feedback/live_feedback_service.dart';
import 'package:bafo/core/storage/preferences_store.dart';
import 'package:bafo/features/live/domain/live_models.dart';
import 'package:flutter_test/flutter_test.dart';

import '../../helpers/fakes.dart';

/// FEEDBACK_R1.md §6.2: sounds, haptics, mute and debounce.
void main() {
  test('every signal maps to the table of §6.2', () {
    expect(liveFeedbackOf(LiveSignal.becameLeader), (
      sound: LiveSound.positive,
      haptic: LiveHaptic.medium,
    ));
    expect(liveFeedbackOf(LiveSignal.keptLead), (
      sound: LiveSound.positive,
      haptic: LiveHaptic.light,
    ));
    expect(liveFeedbackOf(LiveSignal.lostLead), (
      sound: LiveSound.negative,
      haptic: LiveHaptic.heavyTwice,
    ));
    expect(liveFeedbackOf(LiveSignal.offerNotLeading), (
      sound: LiveSound.negativeSoft,
      haptic: LiveHaptic.heavy,
    ));
    expect(liveFeedbackOf(LiveSignal.bestImproved), (
      sound: LiveSound.positive,
      haptic: LiveHaptic.medium,
    ));
    expect(liveFeedbackOf(LiveSignal.offerNoImprovement), (
      sound: LiveSound.negativeSoft,
      haptic: LiveHaptic.light,
    ));
    expect(LiveSound.positive.asset, 'sounds/positive.wav');
    expect(LiveSound.negativeSoft.asset, 'sounds/negative_soft.wav');
  });

  test('plays the sound and the haptics of a signal', () async {
    final service = RecordingLiveFeedbackService();
    addTearDown(service.dispose);
    expect(await service.play(LiveSignal.lostLead), isTrue);
    expect(service.sounds, [LiveSound.negative]);
    expect(service.haptics, [LiveHaptic.heavyTwice]);
  });

  test('the mute switch is persisted per device and silences everything', () async {
    final store = InMemoryPreferencesStore();
    final service = RecordingLiveFeedbackService(preferences: store);
    addTearDown(service.dispose);
    expect(service.enabled.value, isTrue);

    await service.setEnabled(false);
    expect(store.values[PreferenceKeys.liveFeedback], 'off');
    expect(await service.play(LiveSignal.becameLeader), isFalse);
    expect(service.sounds, isEmpty);
    expect(service.haptics, isEmpty);

    final restored = RecordingLiveFeedbackService(preferences: store);
    addTearDown(restored.dispose);
    expect(restored.enabled.value, isFalse);
    await restored.setEnabled(true);
    expect(store.values[PreferenceKeys.liveFeedback], 'on');
  });

  test('a store that throws reads as on', () {
    expect(readLiveFeedbackEnabled(_ThrowingStore()), isTrue);
    expect(readLiveFeedbackEnabled(null), isTrue);
  });

  test('debounce: within 1.5 s only a higher priority plays', () async {
    var now = DateTime.utc(2026, 10, 13, 12);
    final service = RecordingLiveFeedbackService(
      debouncer: LiveSignalDebouncer(now: () => now),
    );
    addTearDown(service.dispose);

    expect(await service.play(LiveSignal.keptLead), isTrue);
    now = now.add(const Duration(milliseconds: 300));
    // offer_not_leading > kept_lead: plays.
    expect(await service.play(LiveSignal.offerNotLeading), isTrue);
    now = now.add(const Duration(milliseconds: 300));
    // kept_lead < offer_not_leading inside the window: skipped.
    expect(await service.play(LiveSignal.keptLead), isFalse);
    now = now.add(const Duration(milliseconds: 300));
    // lost_lead is the highest: plays.
    expect(await service.play(LiveSignal.lostLead), isTrue);
    now = now.add(const Duration(milliseconds: 1600));
    // The window has passed: anything plays again.
    expect(await service.play(LiveSignal.keptLead), isTrue);
    expect(service.sounds, [
      LiveSound.positive,
      LiveSound.negativeSoft,
      LiveSound.negative,
      LiveSound.positive,
    ]);
  });

  test('issuer priorities: best_improved beats offer_no_improvement', () {
    var now = DateTime.utc(2026, 10, 13, 12);
    final debouncer = LiveSignalDebouncer(now: () => now);
    expect(debouncer.admit(LiveSignal.offerNoImprovement), isTrue);
    now = now.add(const Duration(milliseconds: 100));
    expect(debouncer.admit(LiveSignal.bestImproved), isTrue);
    now = now.add(const Duration(milliseconds: 100));
    expect(debouncer.admit(LiveSignal.offerNoImprovement), isFalse);
  });

  test('unknown signals are ignored', () async {
    expect(LiveSignal.parse('fireworks'), isNull);
    expect(LiveSignal.parse(null), isNull);
    expect(LiveSignal.parse('became_leader'), LiveSignal.becameLeader);
    final service = RecordingLiveFeedbackService();
    addTearDown(service.dispose);
    expect(await service.play(LiveSignal.unknown), isFalse);
  });
}

class _ThrowingStore implements PreferencesStore {
  @override
  String? getString(String key) => throw StateError('blocked');

  @override
  Future<void> remove(String key) async {}

  @override
  Future<void> setString(String key, String value) async {}
}
