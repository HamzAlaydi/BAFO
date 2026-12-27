import 'dart:async';

import 'package:bafo/core/l10n/l10n.dart';
import 'package:bafo/core/push/push_registrar.dart';
import 'package:bafo/core/push/push_service.dart';
import 'package:bafo/core/realtime/unread_count_cubit.dart';
import 'package:bafo/core/router/deep_link_router.dart';
import 'package:bafo/features/notifications/presentation/push_explainer_sheet.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

/// The signed-in frame: the current tab plus the bottom navigation.
///
/// Tabs (SCREENS.md §3.1): Home, Participating («مشاركاتي»), My
/// competitions («منافساتي»), Notifications (unread badge), Account. Each
/// tab keeps its own navigation stack.
///
/// It also owns push while signed in: a notification received in the
/// foreground shows as a snack bar with «فتح» (the system shows nothing
/// then), and right after a sign-in the push offer runs once
/// (`showPushExplainerAfterSignIn`, `full` scope only).
class AppShell extends StatefulWidget {
  const AppShell({required this.navigationShell, super.key});

  final StatefulNavigationShell navigationShell;

  /// The home screen shows first; then the post-sign-in push offer.
  static const Duration pushOfferDelay = Duration(milliseconds: 800);

  /// How long a foreground notification stays on screen.
  static const Duration foregroundPushDuration = Duration(seconds: 6);

  @override
  State<AppShell> createState() => _AppShellState();
}

class _AppShellState extends State<AppShell> {
  StreamSubscription<PushMessage>? _foreground;
  Timer? _offer;

  StatefulNavigationShell get navigationShell => widget.navigationShell;

  @override
  void initState() {
    super.initState();
    _foreground = context.read<PushService>().onMessage.listen(_showForeground);
    _offer = Timer(AppShell.pushOfferDelay, _offerPush);
  }

  @override
  void dispose() {
    _offer?.cancel();
    unawaited(_foreground?.cancel());
    super.dispose();
  }

  void _offerPush() {
    if (!mounted || !context.read<PushRegistrar>().takeSignInOffer()) return;
    unawaited(showPushExplainerAfterSignIn(context));
  }

  void _showForeground(PushMessage message) {
    if (!mounted) return;
    unawaited(context.read<UnreadCountCubit>().refresh());
    final title = message.title?.trim() ?? '';
    final body = message.body?.trim() ?? '';
    final messenger = ScaffoldMessenger.maybeOf(context);
    if (messenger == null || (title.isEmpty && body.isEmpty)) return;
    final l10n = context.l10n;
    final deepLinks = context.read<DeepLinkRouter>();
    messenger
      ..hideCurrentSnackBar()
      ..showSnackBar(
        SnackBar(
          key: const Key('push.foreground'),
          duration: AppShell.foregroundPushDuration,
          content: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              if (title.isNotEmpty)
                Text(
                  title,
                  style: const TextStyle(fontWeight: FontWeight.w600),
                ),
              if (body.isNotEmpty) Text(body),
            ],
          ),
          action: SnackBarAction(
            label: l10n.commonActionsOpen,
            onPressed: () => unawaited(deepLinks.openPush(message)),
          ),
        ),
      );
  }

  void _select(int index) => navigationShell.goBranch(
    index,
    // Tapping the active tab returns to its root.
    initialLocation: index == navigationShell.currentIndex,
  );

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final unread = context.watch<UnreadCountCubit>().state;
    final scheme = Theme.of(context).colorScheme;
    // Red is for destructive actions and errors only (brand rules): the
    // count uses the primary colour, and is announced once.
    Widget badged(IconData icon) => Semantics(
      label: unread > 0 ? l10n.navNotificationsUnread(unread) : null,
      child: ExcludeSemantics(
        child: Badge(
          isLabelVisible: unread > 0,
          backgroundColor: scheme.primary,
          textColor: scheme.onPrimary,
          label: Text(unread > 99 ? '99+' : '$unread'),
          child: Icon(icon),
        ),
      ),
    );

    return Scaffold(
      body: navigationShell,
      bottomNavigationBar: DecoratedBox(
        decoration: BoxDecoration(
          border: BorderDirectional(
            top: BorderSide(
              color: Theme.of(context).colorScheme.outlineVariant,
            ),
          ),
        ),
        child: NavigationBar(
          selectedIndex: navigationShell.currentIndex,
          onDestinationSelected: _select,
          destinations: [
            NavigationDestination(
              icon: const Icon(Icons.home_outlined),
              selectedIcon: const Icon(Icons.home_rounded),
              label: l10n.navHome,
            ),
            NavigationDestination(
              icon: const Icon(Icons.local_offer_outlined),
              selectedIcon: const Icon(Icons.local_offer_rounded),
              label: l10n.navCompetitions,
            ),
            NavigationDestination(
              icon: const Icon(Icons.campaign_outlined),
              selectedIcon: const Icon(Icons.campaign_rounded),
              label: l10n.navMyCompetitionsTab,
            ),
            NavigationDestination(
              icon: badged(Icons.notifications_none_rounded),
              selectedIcon: badged(Icons.notifications_rounded),
              label: l10n.navNotifications,
            ),
            NavigationDestination(
              icon: const Icon(Icons.person_outline_rounded),
              selectedIcon: const Icon(Icons.person_rounded),
              label: l10n.navAccount,
            ),
          ],
        ),
      ),
    );
  }
}
