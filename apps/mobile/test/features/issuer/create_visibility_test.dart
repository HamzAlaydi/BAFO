import 'dart:convert';

import 'package:bafo/core/models/lookups.dart';
import 'package:bafo/core/storage/preferences_store.dart';
import 'package:bafo/features/issuer/domain/competition_draft_form.dart';
import 'package:bafo/features/issuer/presentation/create/create_competition_cubit.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mocktail/mocktail.dart';

import 'issuer_test_helpers.dart';

/// FEEDBACK_R1.md §5.3 (items 11 and Q0) on M36: "what participants see",
/// pre-filled by the tier, R22 and the must-beat switch of R3.
void main() {
  setUpAll(registerIssuerFallbacks);

  final lookups = tieredLookups();
  final now = DateTime.utc(2026, 10, 1, 9);
  Preset tier(String code) =>
      lookups.presets.firstWhere((preset) => preset.code == code);
  final standard = tier('tender_live_standard');
  final protected = tier('tender_live_protected');

  group('CompetitionDraftForm', () {
    test('without a choice the tier decides', () {
      const form = CompetitionDraftForm();
      expect(
        form.effectiveRankVisibility(standard),
        standard.rules.rankVisibility,
      );
      expect(form.effectiveShowPrices(standard), standard.rules.showPrices);
      expect(form.visibilityCustomised(standard), isFalse);
      expect(
        form.effectiveRankVisibility(protected),
        RankVisibility.none,
      );
    });

    test('R22: no prices while the rank is hidden', () {
      const form = CompetitionDraftForm(
        rankVisibility: RankVisibility.none,
        showPrices: true,
      );
      expect(form.effectiveShowPrices(standard), isFalse);
      expect(form.visibilityRules(standard).showPrices, isFalse);
      expect(form.visibilityCustomised(standard), isTrue);
    });

    test('R3: hiding prices switches must_beat best → own', () {
      final best = Preset(
        id: 'p',
        code: 'best',
        name: 'best',
        direction: standard.direction,
        format: standard.format,
        rules: standard.rules.copyWith(
          rankVisibility: RankVisibility.full,
          showPrices: true,
          mustBeat: () => MustBeat.best,
        ),
      );
      const shown = CompetitionDraftForm();
      expect(shown.mustBeatSwitched(best), isFalse);
      expect(shown.visibilityRules(best).mustBeat, MustBeat.best);

      const hidden = CompetitionDraftForm(showPrices: false);
      expect(hidden.mustBeatSwitched(best), isTrue);
      expect(hidden.visibilityRules(best).mustBeat, MustBeat.own);
    });

    test('the input carries the chosen visibility with the prices', () {
      final form = CompetitionDraftForm(
        direction: standard.direction,
        format: standard.format,
        presetCode: standard.code,
        title: 'توريد',
        categoryId: lookups.categories.first.id,
        regionId: lookups.regions.first.id,
        startPriceMinor: 100000,
        rankVisibility: RankVisibility.full,
        showPrices: true,
      );
      final input = form.toInput(standard, lookups);
      expect(input.rules?.rankVisibility, RankVisibility.full);
      expect(input.rules?.showPrices, isTrue);
      expect(input.rules?.startPriceMinor, 100000);
      // Presets never carry the issuer's live visibility (§5.1).
      expect(
        input.rules?.toJson().containsKey('issuer_live_visibility'),
        isFalse,
      );
    });

    test('the autosave keeps the choice', () {
      const form = CompetitionDraftForm(
        rankVisibility: RankVisibility.full,
        showPrices: true,
      );
      final restored = CompetitionDraftForm.fromJson(
        jsonDecode(jsonEncode(form.toJson())) as Map<String, dynamic>,
      );
      expect(restored.rankVisibility, RankVisibility.full);
      expect(restored.showPrices, isTrue);
      expect(
        CompetitionDraftForm.fromJson(const {}).rankVisibility,
        isNull,
      );
    });
  });

  group('CreateCompetitionCubit', () {
    late MockCompetitions competitions;
    late MockLookups lookupsRepository;

    setUp(() {
      competitions = MockCompetitions();
      lookupsRepository = MockLookups();
      when(() => lookupsRepository.lookups()).thenAnswer((_) async => lookups);
    });

    Future<CreateCompetitionCubit> loaded() async {
      final cubit = CreateCompetitionCubit(
        competitions: competitions,
        lookups: lookupsRepository,
        now: () => now,
        auctionEnabled: true,
        drafts: InMemoryPreferencesStore(),
      );
      await cubit.load();
      cubit
        ..setFormat(CompetitionFormat.live)
        ..setDirection(Direction.tender);
      return cubit;
    }

    CompetitionDraftForm formOf(CreateCompetitionCubit cubit) =>
        (cubit.state as CreateCompetitionEditing).form;

    test('the radios and the switch follow R22', () async {
      final cubit = await loaded();
      addTearDown(cubit.close);
      expect(formOf(cubit).presetCode, standard.code);

      cubit.setRankVisibility(RankVisibility.full);
      cubit.setShowPrices(true);
      expect(formOf(cubit).effectiveShowPrices(standard), isTrue);

      cubit.setRankVisibility(RankVisibility.none);
      expect(formOf(cubit).showPrices, isFalse);
      // The switch is disabled while nothing is shown.
      cubit.setShowPrices(true);
      expect(formOf(cubit).showPrices, isFalse);
    });

    test('a new tier pre-fills the visibility again', () async {
      final cubit = await loaded();
      addTearDown(cubit.close);
      cubit.setRankVisibility(RankVisibility.full);
      expect(formOf(cubit).rankVisibility, RankVisibility.full);
      cubit.selectPreset(protected.code);
      expect(formOf(cubit).rankVisibility, isNull);
      expect(
        formOf(cubit).effectiveRankVisibility(protected),
        RankVisibility.none,
      );
    });

    test('the min participants of every tier is at least 2 (§13.5)', () {
      for (final preset in lookups.presets.where((p) => p.isTiered)) {
        expect(
          preset.rules.minParticipants,
          greaterThanOrEqualTo(2),
          reason: preset.code,
        );
      }
    });

    test('the local autosave key is allowed', () {
      expect(PreferenceKeys.all, contains(PreferenceKeys.issuerCreateDraft));
    });
  });
}
