import 'dart:async';

import 'package:bafo/core/api/json.dart';
import 'package:bafo/core/storage/preferences_store.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:material_ui/material_ui.dart';

/// The appearance choice of M62 (FEEDBACK_R1.md §13.4): follow the system,
/// always light (white background) or always dark (brand charcoal).
enum AppThemeMode implements WireEnum {
  system('system'),
  light('light'),
  dark('dark');

  const AppThemeMode(this.wire);

  @override
  final String wire;

  /// Unknown or missing values fall back to [system].
  static AppThemeMode parse(Object? raw) => parseWire(values, raw, system);

  ThemeMode get themeMode => switch (this) {
    system => ThemeMode.system,
    light => ThemeMode.light,
    dark => ThemeMode.dark,
  };
}

/// The per-device appearance (D-R1-12): kept in [PreferencesStore] under
/// [PreferenceKeys.themeMode], `system` by default. Nothing syncs with the
/// server. The app applies it only while `features.flags.dark_mode` is on
/// (otherwise the light theme, as before).
class ThemeCubit extends Cubit<AppThemeMode> {
  ThemeCubit(this._preferences)
    : super(AppThemeMode.parse(_read(_preferences)));

  final PreferencesStore _preferences;

  static String? _read(PreferencesStore preferences) {
    try {
      return preferences.getString(PreferenceKeys.themeMode);
    } on Object catch (error) {
      debugPrint('Reading the theme failed: $error');
      return null;
    }
  }

  Future<void> select(AppThemeMode mode) async {
    if (mode == state) return;
    emit(mode);
    try {
      await _preferences.setString(PreferenceKeys.themeMode, mode.wire);
    } on Object catch (error) {
      // The choice still applies for this session.
      debugPrint('Saving the theme failed: $error');
    }
  }
}
