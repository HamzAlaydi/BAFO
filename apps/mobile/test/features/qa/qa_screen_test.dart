import 'package:bafo/core/api/api_exception.dart';
import 'package:bafo/core/api/pagination.dart';
import 'package:bafo/core/realtime/realtime_client.dart';
import 'package:bafo/features/competitions/data/competition_content_repositories.dart';
import 'package:bafo/features/competitions/domain/comment.dart';
import 'package:bafo/features/competitions/domain/competition.dart';
import 'package:bafo/features/qa/presentation/qa_screen.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';
import 'package:mocktail/mocktail.dart';

import '../../helpers/fakes.dart';
import '../../helpers/pump.dart';
import '../participant/harness.dart';

void main() {
  late ParticipantHarness h;
  final ar = l10nOf('ar');

  setUp(() async {
    h = ParticipantHarness();
    await h.signIn();
  });

  tearDown(() => h.dispose());

  Future<void> open(
    WidgetTester tester,
    String competitionFixture,
    String commentsFixture,
  ) async {
    final competition = Competition.fromJson(fixtureData(competitionFixture));
    when(() => h.competitions.show(competition.id))
        .thenAnswer((_) async => competition);
    when(() => h.comments.list(competition.id)).thenAnswer(
      (_) async => CommentsPage(
        page: Paged(
          items: fixtureList(commentsFixture).map(Comment.fromJson).toList(),
          meta: const PageMeta(currentPage: 1, perPage: 20, hasMore: false),
        ),
      ),
    );
    await pumpRouter(
      tester,
      initialLocation: '/competitions/${competition.id}/qa',
      providers: h.providers(),
      routes: [
        GoRoute(
          path: '/competitions/:id/qa',
          builder: (_, state) =>
              QaScreen(competitionId: state.pathParameters['id']!),
        ),
      ],
    );
    await tester.pumpAndSettle();
  }

  testWidgets(
    'M31 participant: authors by alias, «أنتم», replies only on own threads',
    (tester) async {
      await open(
        tester,
        'competition_supplier_a_live_initial',
        'comments_supplier_a_live_initial',
      );
      expect(find.text(ar.qaTitle), findsOneWidget);
      expect(find.text(ar.qaAuthorMe), findsOneWidget);
      expect(find.text(ar.qaAuthorParticipant(2)), findsOneWidget);
      // Other participants' organisations are never named.
      expect(find.textContaining('Supplier'), findsNothing);
      expect(find.text('Issuer Co'), findsOneWidget);
      expect(find.text(ar.qaReplyAction), findsOneWidget);
      expect(find.text(ar.qaAskAction), findsOneWidget);
    },
  );

  testWidgets('M32 ask: posts the question and shows it at the top', (
    tester,
  ) async {
    await open(
      tester,
      'competition_supplier_a_live_initial',
      'comments_supplier_a_live_initial',
    );
    final competitionId =
        fixtureData('competition_supplier_a_live_initial')['id'] as String;
    when(
      () => h.comments.post(competitionId, body: 'هل يمكن التوريد على دفعات؟'),
    ).thenAnswer(
      (_) async => Comment.fromJson({
        'id': 'new-q',
        'parent_id': null,
        'body': 'هل يمكن التوريد على دفعات؟',
        'author': {'kind': 'me'},
        'created_at': '2026-09-29T18:29:00.000Z',
        'replies': <Object>[],
      }),
    );
    await tester.tap(find.byKey(const Key('qa-compose')));
    await tester.pumpAndSettle();
    // Required: an empty question is not sent.
    await tester.tap(find.byKey(const Key('qa-send')));
    await tester.pumpAndSettle();
    expect(find.text(ar.validationRequired), findsOneWidget);

    await tester.enterText(
      find.descendant(
        of: find.byKey(const Key('qa-body')),
        matching: find.byType(EditableText),
      ),
      'هل يمكن التوريد على دفعات؟',
    );
    await tester.tap(find.byKey(const Key('qa-send')));
    await tester.pumpAndSettle();
    verify(
      () => h.comments.post(competitionId, body: 'هل يمكن التوريد على دفعات؟'),
    ).called(1);
    expect(find.text(ar.qaPosted), findsOneWidget);
    expect(find.text('هل يمكن التوريد على دفعات؟'), findsOneWidget);
    expect(find.text(ar.qaAuthorMe), findsNWidgets(2));
  });

  testWidgets('M31 live: comment.created appears once', (tester) async {
    h.realtime.setConnection(RealtimeConnectionState.connected);
    await open(
      tester,
      'competition_supplier_a_live_initial',
      'comments_supplier_a_live_initial',
    );
    final id =
        fixtureData('competition_supplier_a_live_initial')['id'] as String;
    final channel = 'competition.$id.participant.${h.organizationId}';
    final payload = {
      'id': 'live-1',
      'parent_id': null,
      'body': 'إعلان: تمديد موعد الاستفسارات',
      'author': {'kind': 'issuer', 'organization_name': 'Issuer Co'},
      'created_at': '2026-09-29T18:29:30.000Z',
      'replies': <Object>[],
    };
    h.realtime
      ..emit(channel, RealtimeEvents.commentCreated, payload)
      ..emit(channel, RealtimeEvents.commentCreated, payload);
    await tester.pumpAndSettle();
    expect(find.text('إعلان: تمديد موعد الاستفسارات'), findsOneWidget);
    expect(find.text(ar.qaAnnouncement), findsOneWidget);
  });

  testWidgets('M31 closed: read-only notice and no composer', (tester) async {
    await open(
      tester,
      'competition_supplier_a_awarded',
      'comments_supplier_a_live_initial',
    );
    expect(find.text(ar.qaClosedTitle), findsOneWidget);
    expect(find.byKey(const Key('qa-compose')), findsNothing);
    expect(find.text(ar.qaReplyAction), findsNothing);
  });

  group('Q&A room (FEEDBACK_R1.md §9)', () {
    CommentsPage pageOf(String fixture) {
      final body = fixtureBody(fixture);
      final meta = body['meta'] as Map<String, dynamic>;
      return CommentsPage(
        page: Paged(
          items: (body['data'] as List)
              .cast<Map<String, dynamic>>()
              .map(Comment.fromJson)
              .toList(),
          meta: const PageMeta(currentPage: 1, perPage: 20, hasMore: false),
        ),
        qa: QaMeta.fromJson(meta['qa'] as Map<String, dynamic>),
      );
    }

    Future<Competition> openRoom(
      WidgetTester tester,
      Competition competition,
      String commentsFixture,
    ) async {
      when(() => h.competitions.show(competition.id))
          .thenAnswer((_) async => competition);
      when(() => h.comments.list(competition.id))
          .thenAnswer((_) async => pageOf(commentsFixture));
      await pumpRouter(
        tester,
        initialLocation: '/competitions/${competition.id}/qa',
        providers: h.providers(),
        routes: [
          GoRoute(
            path: '/competitions/:id/qa',
            builder: (_, state) =>
                QaScreen(competitionId: state.pathParameters['id']!),
          ),
        ],
      );
      await tester.pumpAndSettle();
      return competition;
    }

    testWidgets(
      'issuer: visibility chips, unanswered filter, invitee author, publish',
      (tester) async {
        final competition = await openRoom(
          tester,
          Competition.fromJson(fixtureData('r1_issuer_competition_live_blind')),
          'r1_comments_issuer',
        );
        expect(
          find.byKey(const ValueKey('qa-private-01r1qa000000000000000000q1')),
          findsOneWidget,
        );
        expect(
          find.byKey(const ValueKey('qa-public-01r1qa000000000000000000q2')),
          findsOneWidget,
        );
        expect(find.text(ar.qaUnanswered), findsOneWidget);
        expect(find.text(ar.qaAuthorInvitee('Buyer D')), findsOneWidget);
        expect(find.text(ar.qaFilterUnanswered(1)), findsOneWidget);
        expect(find.byKey(const Key('qa-settings')), findsOneWidget);

        // Publish the private question (PATCH visibility = public).
        final published = Comment.fromJson({
          ...fixtureList('r1_comments_issuer').first,
          'visibility': 'public',
        });
        when(
          () => h.comments.setVisibility(
            competition.id,
            '01r1qa000000000000000000q1',
            CommentVisibility.public,
          ),
        ).thenAnswer((_) async => published);
        await tester.tap(
          find.byKey(const ValueKey('qa-publish-01r1qa000000000000000000q1')),
        );
        await tester.pumpAndSettle();
        expect(
          find.byKey(const ValueKey('qa-public-01r1qa000000000000000000q1')),
          findsOneWidget,
        );
        expect(
          find.byKey(const ValueKey('qa-publish-01r1qa000000000000000000q1')),
          findsNothing,
        );

        // «بلا إجابة» asks the server for the unanswered questions only.
        when(() => h.comments.list(competition.id, filter: QaFilter.unanswered))
            .thenAnswer((_) async {
              final all = pageOf('r1_comments_issuer');
              return CommentsPage(
                page: Paged(items: [all.items.first], meta: all.meta),
                qa: all.qa,
              );
            });
        await tester.tap(find.byKey(const Key('qa-filter-unanswered')));
        await tester.pumpAndSettle();
        verify(
          () => h.comments.list(competition.id, filter: QaFilter.unanswered),
        ).called(1);
        expect(find.byType(QaThreadTile), findsOneWidget);
      },
    );

    testWidgets('issuer reply: public by default, private on request', (
      tester,
    ) async {
      final competition = await openRoom(
        tester,
        Competition.fromJson(fixtureData('r1_issuer_competition_live_blind')),
        'r1_comments_issuer',
      );
      when(
        () => h.comments.post(
          competition.id,
          body: 'نعم يشمل التوصيل.',
          parentId: '01r1qa000000000000000000q1',
          visibility: CommentVisibility.private,
        ),
      ).thenAnswer(
        (_) async => Comment.fromJson({
          'id': 'reply-1',
          'parent_id': '01r1qa000000000000000000q1',
          'body': 'نعم يشمل التوصيل.',
          'visibility': 'private',
          'author': {'kind': 'issuer', 'organization_name': 'Issuer Co'},
          'created_at': '2026-09-29T17:50:00.000Z',
          'replies': <Object>[],
        }),
      );
      await tester.tap(find.text(ar.qaReplyAction).first);
      await tester.pumpAndSettle();
      expect(find.text(ar.qaReplyPublic), findsOneWidget);
      expect(find.text(ar.qaReplyPrivate), findsOneWidget);
      await tester.tap(find.byKey(const Key('qa-reply-private')));
      await tester.enterText(
        find.descendant(
          of: find.byKey(const Key('qa-body')),
          matching: find.byType(EditableText),
        ),
        'نعم يشمل التوصيل.',
      );
      await tester.tap(find.byKey(const Key('qa-send')));
      await tester.pumpAndSettle();
      verify(
        () => h.comments.post(
          competition.id,
          body: 'نعم يشمل التوصيل.',
          parentId: '01r1qa000000000000000000q1',
          visibility: CommentVisibility.private,
        ),
      ).called(1);
    });

    testWidgets(
      'invitee: reads and asks; others are «أحد المتنافسين»; private chip',
      (tester) async {
        final json = fixtureData('competition_buyer_d_live_initial_invitee');
        await openRoom(
          tester,
          Competition.fromJson({
            ...json,
            'permissions': {
              ...(json['permissions'] as Map<String, dynamic>),
              'can_comment': true,
            },
          }),
          'r1_comments_invitee',
        );
        expect(find.text(ar.qaAuthorMe), findsOneWidget);
        expect(find.text(ar.qaAuthorAParticipant), findsOneWidget);
        expect(
          find.byKey(const ValueKey('qa-private-01r1qa000000000000000000q3')),
          findsOneWidget,
        );
        expect(find.byKey(const Key('qa-open-until')), findsOneWidget);
        // No issuer tools for an invitee.
        expect(find.byKey(const Key('qa-settings')), findsNothing);
        expect(find.byKey(const Key('qa-filter-all')), findsNothing);
        expect(
          find.byKey(const ValueKey('qa-publish-01r1qa000000000000000000q3')),
          findsNothing,
        );

        await tester.tap(find.byKey(const Key('qa-compose')));
        await tester.pumpAndSettle();
        expect(find.text(ar.qaComposerNote), findsOneWidget);
        expect(find.text(ar.qaReplyPublic), findsNothing);
      },
    );

    testWidgets('closed room: the closing date is named', (tester) async {
      final json = fixtureData('competition_supplier_a_awarded');
      final competition = Competition.fromJson(json);
      when(() => h.competitions.show(competition.id))
          .thenAnswer((_) async => competition);
      when(() => h.comments.list(competition.id)).thenAnswer(
        (_) async => CommentsPage(
          page: const Paged(
            items: [],
            meta: PageMeta(currentPage: 1, perPage: 20, hasMore: false),
          ),
          qa: QaMeta(
            closesAt: DateTime.utc(2026, 9, 30, 18),
            effectiveClosesAt: DateTime.utc(2026, 9, 30, 18),
            open: false,
          ),
        ),
      );
      await pumpRouter(
        tester,
        initialLocation: '/competitions/${competition.id}/qa',
        providers: h.providers(),
        routes: [
          GoRoute(
            path: '/competitions/:id/qa',
            builder: (_, state) =>
                QaScreen(competitionId: state.pathParameters['id']!),
          ),
        ],
      );
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('qa-closed')), findsOneWidget);
      expect(find.textContaining('أُغلقت غرفة الأسئلة في'), findsOneWidget);
      expect(find.byKey(const Key('qa-compose')), findsNothing);
    });

    testWidgets('M64 settings: follow the close, or a date within bounds', (
      tester,
    ) async {
      const id = 'comp-1';
      when(() => h.comments.setClosesAt(id, null)).thenAnswer(
        (_) async => QaSettings(
          effectiveClosesAt: DateTime.utc(2026, 10, 1, 18),
          open: true,
        ),
      );
      QaSettings? saved;
      await pumpLocalized(
        tester,
        Builder(
          builder: (context) => TextButton(
            onPressed: () async => saved = await showQaSettingsSheet(
              context,
              competitionId: id,
              comments: h.comments,
              closesAt: DateTime.utc(2026, 10, 3, 18),
            ),
            child: const Text('open'),
          ),
        ),
        providers: h.providers(),
      );
      await tester.tap(find.text('open'));
      await tester.pumpAndSettle();
      expect(find.text(ar.qaSettingsTitle), findsOneWidget);
      // The current custom date is pre-selected.
      expect(find.byKey(const Key('qa-settings-date')), findsOneWidget);

      await tester.tap(find.byKey(const Key('qa-settings-follow')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('qa-settings-date')), findsNothing);
      await tester.tap(find.byKey(const Key('qa-settings-save')));
      await tester.pumpAndSettle();
      verify(() => h.comments.setClosesAt(id, null)).called(1);
      expect(saved?.open, isTrue);
    });

    testWidgets('M64 settings: qa_closes_at_invalid names the maximum', (
      tester,
    ) async {
      const id = 'comp-2';
      final date = DateTime.utc(2026, 11, 30, 18);
      when(() => h.comments.setClosesAt(id, date)).thenThrow(
        apiErrorOf(
          'qa_closes_at_invalid',
          details: {'max': '2026-10-15T18:00:00.000Z'},
        ),
      );
      await pumpLocalized(
        tester,
        Builder(
          builder: (context) => TextButton(
            onPressed: () => showQaSettingsSheet(
              context,
              competitionId: id,
              comments: h.comments,
              closesAt: date,
            ),
            child: const Text('open'),
          ),
        ),
        providers: h.providers(),
      );
      await tester.tap(find.text('open'));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('qa-settings-save')));
      await tester.pumpAndSettle();
      expect(find.textContaining('اختر موعداً بعد الآن وقبل'), findsOneWidget);
    });
  });
}

ApiException apiErrorOf(
  String code, {
  Map<String, dynamic> details = const {},
}) => ApiException(code: code, statusCode: 422, details: details);
