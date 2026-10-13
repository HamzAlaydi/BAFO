import 'dart:async';

import 'package:bafo/core/l10n/l10n.dart';
import 'package:bafo/core/theme/spacing.dart';
import 'package:bafo/core/theme/theme_cubit.dart';
import 'package:bafo/features/account/presentation/account_widgets.dart';
import 'package:bafo/widgets/widgets.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:material_ui/material_ui.dart';

/// The label of an appearance choice (M62).
String appearanceLabel(AppLocalizations l10n, AppThemeMode mode) =>
    switch (mode) {
      AppThemeMode.system => l10n.appearanceSystem,
      AppThemeMode.light => l10n.appearanceLight,
      AppThemeMode.dark => l10n.appearanceDark,
    };

/// The app's [ThemeCubit], or null outside the app (isolated widgets).
ThemeCubit? maybeThemeCubit(BuildContext context) {
  try {
    return context.read<ThemeCubit>();
  } on ProviderNotFoundException {
    return null;
  }
}

/// M62 (FEEDBACK_R1.md §13.4): light / dark / system, applied at once and
/// kept on this device.
Future<void> showAppearanceSheet(BuildContext context) {
  final cubit = context.read<ThemeCubit>();
  return showBafoBottomSheet<void>(
    context,
    title: context.l10n.accountAppearanceTitle,
    builder: (_) => BlocProvider.value(
      value: cubit,
      child: const AppearanceSheet(),
    ),
  );
}

class AppearanceSheet extends StatelessWidget {
  const AppearanceSheet({super.key});

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final cubit = context.read<ThemeCubit>();
    return BlocBuilder<ThemeCubit, AppThemeMode>(
      builder: (context, mode) => Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          RadioGroup<AppThemeMode>(
            groupValue: mode,
            onChanged: (value) {
              if (value != null) unawaited(cubit.select(value));
            },
            child: Column(
              children: [
                for (final (value, icon) in const [
                  (AppThemeMode.system, Icons.brightness_auto_outlined),
                  (AppThemeMode.light, Icons.light_mode_outlined),
                  (AppThemeMode.dark, Icons.dark_mode_outlined),
                ])
                  RadioListTile<AppThemeMode>(
                    key: ValueKey('appearance.${value.wire}'),
                    value: value,
                    contentPadding: EdgeInsetsDirectional.zero,
                    secondary: Icon(icon),
                    title: Text(appearanceLabel(l10n, value)),
                  ),
              ],
            ),
          ),
          const SizedBox(height: BafoSpacing.sm),
          Text(
            l10n.appearanceHint,
            style: theme.textTheme.bodySmall?.copyWith(
              color: theme.colorScheme.onSurfaceVariant,
            ),
          ),
        ],
      ),
    );
  }
}

/// The «المظهر» row of the Account hub (section «التطبيق»), showing the
/// current choice.
class AppearanceTile extends StatelessWidget {
  const AppearanceTile({super.key});

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final mode = context.watch<ThemeCubit>().state;
    return AccountLinkTile(
      key: const Key('account.appearance'),
      icon: Icons.contrast_rounded,
      title: l10n.accountAppearanceTitle,
      subtitle: appearanceLabel(l10n, mode),
      onTap: () => unawaited(showAppearanceSheet(context)),
    );
  }
}
