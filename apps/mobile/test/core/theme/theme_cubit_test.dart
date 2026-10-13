import 'package:bafo/core/storage/preferences_store.dart';
import 'package:bafo/core/theme/theme_cubit.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/fakes.dart';

/// FEEDBACK_R1.md §13.4 (M62): light / dark / system, per device.
void main() {
  test('defaults to system and maps to ThemeMode', () {
    final cubit = ThemeCubit(InMemoryPreferencesStore());
    addTearDown(cubit.close);
    expect(cubit.state, AppThemeMode.system);
    expect(AppThemeMode.system.themeMode, ThemeMode.system);
    expect(AppThemeMode.light.themeMode, ThemeMode.light);
    expect(AppThemeMode.dark.themeMode, ThemeMode.dark);
  });

  test('the choice is persisted and restored', () async {
    final store = InMemoryPreferencesStore();
    final cubit = ThemeCubit(store);
    await cubit.select(AppThemeMode.dark);
    expect(cubit.state, AppThemeMode.dark);
    expect(store.values[PreferenceKeys.themeMode], 'dark');
    await cubit.close();

    final restored = ThemeCubit(store);
    addTearDown(restored.close);
    expect(restored.state, AppThemeMode.dark);
  });

  test('an unknown stored value falls back to system', () {
    final cubit = ThemeCubit(
      InMemoryPreferencesStore({PreferenceKeys.themeMode: 'sepia'}),
    );
    addTearDown(cubit.close);
    expect(cubit.state, AppThemeMode.system);
  });

  test('a failing store keeps the choice for the session', () async {
    final cubit = ThemeCubit(_ThrowingStore());
    addTearDown(cubit.close);
    expect(cubit.state, AppThemeMode.system);
    await cubit.select(AppThemeMode.light);
    expect(cubit.state, AppThemeMode.light);
  });

  test('the key is in the allow-list of the preferences store', () {
    expect(PreferenceKeys.all, contains(PreferenceKeys.themeMode));
    expect(PreferenceKeys.all, contains(PreferenceKeys.liveFeedback));
  });
}

class _ThrowingStore implements PreferencesStore {
  @override
  String? getString(String key) => throw StateError('blocked');

  @override
  Future<void> remove(String key) async => throw StateError('blocked');

  @override
  Future<void> setString(String key, String value) async =>
      throw StateError('blocked');
}
