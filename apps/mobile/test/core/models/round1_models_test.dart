import 'package:bafo/core/api/api_client.dart';
import 'package:bafo/core/api/pagination.dart';
import 'package:bafo/core/models/competition_enums.dart';
import 'package:bafo/features/billing/domain/billing_models.dart';
import 'package:bafo/features/competitions/domain/comment.dart';
import 'package:bafo/features/competitions/domain/competition.dart';
import 'package:bafo/features/competitions/domain/issuer_models.dart';
import 'package:bafo/features/home/domain/home_models.dart';
import 'package:bafo/features/live/domain/live_models.dart';
import 'package:flutter_test/flutter_test.dart';

import '../../helpers/fakes.dart';

/// The round-1 contract shapes (FEEDBACK_R1.md §5–§15), from the `r1_*`
/// contract fixtures built on the captured payloads.
void main() {
  group('issuer blind until close (§5.2)', () {
    test('the snapshot hides amounts, ranks and the leader; counts stay', () {
      final snapshot = IssuerLiveSnapshot.fromJson(
        fixtureData('r1_live_issuer_blind'),
      );
      expect(snapshot.issuerView, IssuerView.blindUntilClose);
      expect(snapshot.isBlind, isTrue);
      expect(snapshot.leader, isNull);
      expect(snapshot.reserveMet, isNull);
      expect(snapshot.ranking, isEmpty);
      expect(snapshot.metrics.improvementVsStartBps, isNull);
      expect(snapshot.metrics.bestImprovementsCount, 2);
      expect(snapshot.metrics.offersCount, greaterThan(0));
      expect(snapshot.activity, hasLength(4));
      expect(snapshot.activity.first.seq, 4);
      expect(snapshot.activity.first.improvedBest, isFalse);
      expect(snapshot.activity[1].improvedBest, isTrue);
      expect(snapshot.lastChange.signal, LiveSignal.bestImproved);
    });

    test('the issuer projection carries issuer_view, qa and permissions', () {
      final competition = Competition.fromJson(
        fixtureData('r1_issuer_competition_live_blind'),
      );
      expect(competition.issuerView, IssuerView.blindUntilClose);
      expect(competition.issuerBlind, isTrue);
      expect(competition.leadingAmountMinor, isNull);
      expect(
        competition.rules.issuerLiveVisibility,
        IssuerLiveVisibility.blindUntilClose,
      );
      expect(competition.qa?.open, isTrue);
      expect(competition.qa?.closesAt, isNull);
      expect(competition.qa?.effectiveClosesAt, isNotNull);
      expect(competition.permissions.canManageQa, isTrue);
      expect(competition.counts?.unansweredQuestions, 1);
      // The live block's resync carries no signal.
      expect(competition.issuerLive?.lastChange.signal, isNull);
    });

    test('a captured (pre-round) payload reads as full', () {
      final snapshot = IssuerLiveSnapshot.fromJson(
        fixtureData('live_issuer_final_window'),
      );
      expect(snapshot.isBlind, isFalse);
      expect(snapshot.activity, isEmpty);
      expect(snapshot.metrics.bestImprovementsCount, 0);
    });

    test('an anonymous offer log entry has no bidder and no amount', () {
      final entry = OfferLogEntry.fromJson(const {
        'id': '01j',
        'seq': 3,
        'participant': null,
        'amount_minor': null,
        'stage': 'live',
        'accepted_at': '2026-09-29T17:48:30.500Z',
        'improved_best': true,
      });
      expect(entry.isAnonymous, isTrue);
      expect(entry.aliasNo, isNull);
      expect(entry.amountMinor, isNull);
      expect(entry.improvedBest, isTrue);
    });
  });

  group('live signals (§6.1)', () {
    test('participant snapshots carry the recipient signal', () {
      final snapshot = ParticipantLiveSnapshot.fromJson(
        fixtureData('r1_live_supplier_a_lost_lead'),
      );
      expect(snapshot.lastChange.kind, LastChangeKind.offer);
      expect(snapshot.lastChange.signal, LiveSignal.lostLead);
    });

    test('every wire value parses; unknown and null are ignored', () {
      for (final (wire, signal) in [
        ('became_leader', LiveSignal.becameLeader),
        ('kept_lead', LiveSignal.keptLead),
        ('lost_lead', LiveSignal.lostLead),
        ('offer_not_leading', LiveSignal.offerNotLeading),
        ('best_improved', LiveSignal.bestImproved),
        ('offer_no_improvement', LiveSignal.offerNoImprovement),
      ]) {
        expect(
          LastChange.fromJson({'kind': 'offer', 'signal': wire}).signal,
          signal,
        );
      }
      expect(LastChange.fromJson(const {'kind': 'offer'}).signal, isNull);
      expect(
        LastChange.fromJson(const {'kind': 'offer', 'signal': 'x'}).signal,
        isNull,
      );
    });
  });

  group('invitations (§7)', () {
    test('access.cta is read with plan_required, absent otherwise', () {
      final access = ParticipationAccess.fromJson(const {
        'state': 'plan_required',
        'coverage': 'none',
        'cta': 'start_trial',
      });
      expect(access.cta, AccessCta.startTrial);
      expect(
        ParticipationAccess.fromJson(const {
          'state': 'join_required',
          'coverage': 'own_plan',
        }).cta,
        isNull,
      );
    });

    test('the join deadline equals the close: «until the close»', () {
      final close = DateTime.utc(2026, 10, 14, 18);
      expect(joinsUntilClose(close, close), isTrue);
      expect(
        joinsUntilClose(close.subtract(const Duration(hours: 1)), close),
        isFalse,
      );
      expect(joinsUntilClose(null, close), isFalse);
    });

    test('home alert invitations_waiting_plan with its count', () {
      final alert = HomeAlert.fromJson(const {
        'code': 'invitations_waiting_plan',
        'params': {'count': 2},
      });
      expect(alert.code, HomeAlertCode.invitationsWaitingPlan);
      expect(alert.count, 2);
    });
  });

  group('Q&A room (§9.2)', () {
    test('comments carry visibility, answered_at and the author kinds', () {
      final threads = fixtureList(
        'r1_comments_issuer',
      ).map(Comment.fromJson).toList();
      final private = threads[0];
      expect(private.isPrivate, isTrue);
      expect(private.isQuestion, isTrue);
      expect(private.isUnanswered, isTrue);
      expect(private.author.aliasNo, 9);
      final answered = threads[1];
      expect(answered.visibility, CommentVisibility.public);
      expect(answered.isUnanswered, isFalse);
      expect(answered.author.kind, CommentAuthorKind.invitee);
      expect(answered.replies.single.author.kind, CommentAuthorKind.issuer);
      final announcement = threads[2];
      expect(announcement.isQuestion, isFalse);
      // An older payload without visibility reads as public.
      expect(
        Comment.fromJson(const {
          'id': 'c',
          'body': 'b',
          'author': {'kind': 'issuer'},
          'created_at': '2026-09-29T17:20:00.000Z',
        }).visibility,
        CommentVisibility.public,
      );
    });

    test('meta.qa of the list', () {
      final body = fixtureBody('r1_comments_issuer');
      final meta = QaMeta.fromJson(
        (body['meta'] as Map<String, dynamic>)['qa'] as Map<String, dynamic>,
      );
      expect(meta.open, isTrue);
      expect(meta.canPost, isTrue);
      expect(meta.unansweredCount, 1);
      expect(meta.closesAt, isNull);
      final response = ApiResponse.fromBody(body, statusCode: 200);
      final page = CommentsPage(
        page: Paged.fromResponse(response, Comment.fromJson),
        qa: meta,
      );
      expect(page.items, hasLength(3));
      expect(page.hasMore, isFalse);
    });
  });

  group('supplier book and report (§10, §15)', () {
    test('vendor tags and vendor tag refs', () {
      final tags = fixtureList(
        'r1_vendor_tags_issuer',
      ).map(VendorTag.fromJson).toList();
      expect(tags.map((tag) => tag.name), ['تقنية', 'كهرباء', 'مقاولات']);
      expect(tags.first.vendorsCount, 3);
      final vendor = Vendor.fromJson({
        ...fixtureList('vendors_issuer').first,
        'tags': [
          {'id': 't1', 'name': 'كهرباء'},
        ],
      });
      expect(vendor.tags.single.name, 'كهرباء');
    });

    test('report data, best first per direction', () {
      final data = ReportData.fromJson(fixtureData('r1_report_data_issuer'));
      expect(data.direction, Direction.tender);
      expect(data.finalRanking, hasLength(3));
      expect(data.finalRanking.first.isBest, isTrue);
      expect(data.summary.extensionCount, 1);
      expect(data.summary.improvementVsStartBps, 480);
      expect(
        data.bestFirst.map((row) => row.amountMinor),
        [23800000, 23900000, 24600000],
      );
      final auction = ReportData.fromJson({
        ...fixtureData('r1_report_data_issuer'),
        'direction': 'auction',
      });
      expect(
        auction.bestFirst.map((row) => row.amountMinor),
        [24600000, 23900000, 23800000],
      );
    });

    test('plan feature lines (§11.1)', () {
      final plan = PlanFeatures.fromJson(const {
        'code': 'pro',
        'name': 'باقة برو',
        'features': ['3 مستخدمين', 'حوكمة وشفافية في جميع مراحل التفاوض'],
        'monthly_price_minor': 150000,
      });
      expect(plan.features, hasLength(2));
      expect(plan.isContactOnly, isFalse);
      expect(
        PlanFeatures.fromJson(const {
          'code': 'enterprise',
          'name': 'x',
          'is_contact_only': true,
        }).isContactOnly,
        isTrue,
      );
    });
  });
}
