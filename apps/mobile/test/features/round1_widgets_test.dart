import 'package:bafo/core/feedback/live_feedback_service.dart';
import 'package:bafo/core/theme/theme_cubit.dart';
import 'package:bafo/features/account/presentation/appearance_sheet.dart';
import 'package:bafo/features/billing/presentation/plan_status_screen.dart';
import 'package:bafo/features/home/domain/home_models.dart';
import 'package:bafo/features/home/presentation/home_sections.dart';
import 'package:bafo/features/live/domain/live_models.dart';
import 'package:bafo/features/live/presentation/widgets/live_widgets.dart';
import 'package:bafo/widgets/widgets.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';

import '../helpers/fakes.dart';
import '../helpers/pump.dart';
import 'participant/harness.dart' show l10nOf;

/// Round-1 widgets outside the competition screens (FEEDBACK_R1.md §7.1,
/// §11.1, §13.4).
void main() {
  final ar = l10nOf('ar');
  final en = l10nOf('en');

  testWidgets('home: invitations waiting for a plan, information only', (
    tester,
  ) async {
    await pumpLocalized(
      tester,
      const HomeAlertCard(
        alert: HomeAlert(
          code: HomeAlertCode.invitationsWaitingPlan,
          params: {'count': 2},
        ),
      ),
    );
    expect(find.text(ar.homeAlertInvitationsWaitingPlan(2)), findsOneWidget);
    expect(find.text(ar.invitationsPlanRequiredInfo), findsOneWidget);
    expect(find.byType(InkWell), findsNothing);
    expect(HomeAlertCard.renders(HomeAlertCode.invitationsWaitingPlan), isTrue);
  });

  testWidgets('M58: the plan lines, else the six platform lines (AR, EN)', (
    tester,
  ) async {
    await pumpLocalized(
      tester,
      const PlanFeaturesCard(
        features: ['3 مستخدمين', 'خط ثان'],
        ownPlan: true,
      ),
    );
    expect(find.text(ar.billingPlanFeaturesTitle), findsOneWidget);
    expect(find.text('خط ثان'), findsOneWidget);
    expect(find.byType(BrandChevron), findsNWidgets(2));

    await pumpLocalized(
      tester,
      const PlanFeaturesCard(features: [], ownPlan: false),
      locale: const Locale('en'),
    );
    expect(find.text(en.billingPlatformFeaturesTitle), findsOneWidget);
    expect(
      find.text('Competitive (forward) auctions to sell assets and surplus'),
      findsOneWidget,
    );
    expect(find.byType(BrandChevron), findsNWidgets(6));
    // Information only: no price, link or button.
    expect(find.byType(ButtonStyleButton), findsNothing);
  });

  testWidgets('M62: light, dark or system, applied and kept', (tester) async {
    final store = InMemoryPreferencesStore();
    final cubit = ThemeCubit(store);
    addTearDown(cubit.close);
    await pumpLocalized(
      tester,
      const AppearanceTile(),
      providers: [BlocProvider<ThemeCubit>.value(value: cubit)],
    );
    expect(find.text(ar.accountAppearanceTitle), findsOneWidget);
    expect(find.text(ar.appearanceSystem), findsOneWidget);

    await tester.tap(find.byKey(const Key('account.appearance')));
    await tester.pumpAndSettle();
    expect(find.text(ar.appearanceHint), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('appearance.dark')));
    await tester.pumpAndSettle();
    expect(cubit.state, AppThemeMode.dark);
    expect(store.values['bafo.theme_mode'], 'dark');
  });

  testWidgets('live rooms: the mute switch and the signal toast (§6.2)', (
    tester,
  ) async {
    final service = RecordingLiveFeedbackService(
      preferences: InMemoryPreferencesStore(),
    );
    addTearDown(service.dispose);
    await pumpLocalized(
      tester,
      Builder(
        builder: (context) => Column(
          children: [
            const LiveFeedbackToggle(),
            TextButton(
              onPressed: () => showLiveSignal(context, LiveSignal.lostLead),
              child: const Text('signal'),
            ),
          ],
        ),
      ),
      providers: [
        RepositoryProvider<LiveFeedbackService>.value(value: service),
      ],
    );
    expect(find.byIcon(Icons.volume_up_rounded), findsOneWidget);
    await tester.tap(find.text('signal'));
    await tester.pump();
    expect(find.text(ar.liveSignalLostLead), findsOneWidget);
    expect(service.sounds, [LiveSound.negative]);

    await tester.tap(find.byKey(const Key('live.feedbackToggle')));
    await tester.pump();
    expect(find.byIcon(Icons.volume_off_rounded), findsOneWidget);
    expect(service.enabled.value, isFalse);
    expect(liveSignalTone(LiveSignal.lostLead), StatusTone.warning);
    expect(liveSignalTone(LiveSignal.becameLeader), StatusTone.success);
  });
}
