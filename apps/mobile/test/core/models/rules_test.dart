import 'package:bafo/core/models/competition_enums.dart';
import 'package:bafo/core/models/rules.dart';
import 'package:flutter_test/flutter_test.dart';

/// FEEDBACK_R1.md §13.5 and §5.1: R13 (2–50 participants) and the issuer's
/// live visibility.
void main() {
  test('min participants defaults to 2 (R13)', () {
    expect(const Rules().minParticipants, 2);
    expect(Rules.defaultMinParticipants, 2);
    expect(Rules.fromJson(const {}).minParticipants, 2);
    expect(Rules.fromJson(const {'min_participants': 5}).minParticipants, 5);
  });

  test('issuer_live_visibility parses, is optional and round-trips', () {
    final blind = Rules.fromJson(const {
      'issuer_live_visibility': 'blind_until_close',
    });
    expect(blind.issuerLiveVisibility, IssuerLiveVisibility.blindUntilClose);
    expect(blind.toJson()['issuer_live_visibility'], 'blind_until_close');

    // Presets never carry it: nothing is sent, the server default applies.
    final preset = Rules.fromJson(const {'rank_visibility': 'leading_flag'});
    expect(preset.issuerLiveVisibility, isNull);
    expect(preset.toJson().containsKey('issuer_live_visibility'), isFalse);
    expect(
      Rules.fromJson(const {
        'issuer_live_visibility': 'mystery',
      }).toJson().containsKey('issuer_live_visibility'),
      isFalse,
    );
  });

  test('copyWith changes the visibility and must_beat (R22, R3)', () {
    const rules = Rules(
      rankVisibility: RankVisibility.full,
      showPrices: true,
      mustBeat: MustBeat.best,
    );
    final hidden = rules.copyWith(
      rankVisibility: RankVisibility.none,
      showPrices: false,
      mustBeat: () => MustBeat.own,
    );
    expect(hidden.rankVisibility, RankVisibility.none);
    expect(hidden.showPrices, isFalse);
    expect(hidden.mustBeat, MustBeat.own);
    expect(hidden.pricesAllowed, isFalse);
    expect(rules.pricesAllowed, isTrue);
    // Untouched fields stay.
    expect(rules.copyWith().mustBeat, MustBeat.best);
  });
}
