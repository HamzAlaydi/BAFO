import 'package:bafo/core/config/app_config.dart';
import 'package:flutter_test/flutter_test.dart';

import '../../helpers/fakes.dart';
import '../../helpers/scope.dart';

/// RELEASE_SCOPE.md §1.4: `features.release_scope` and the 23
/// `features.flags` (FEEDBACK_R1.md §3 adds `supplier_import`) as the app
/// reads them.
void main() {
  test('the catalogue has the 23 flags of §1.3, in order', () {
    expect(Feature.values, hasLength(23));
    expect(Feature.values.first.wire, 'team_management');
    // FEEDBACK_R1.md §3: the 23rd flag is appended last.
    expect(Feature.values.last, Feature.supplierImport);
    expect(Feature.values.last.wire, 'supplier_import');
    expect(Feature.parse('supplier_import'), Feature.supplierImport);
    expect(Feature.parse('sealed_format'), Feature.sealedFormat);
    expect(Feature.parse('not_a_flag'), isNull);
    expect(Feature.parse(42), isNull);
  });

  test('AppConfig parses release_scope and flags; missing keys are false', () {
    final config = AppConfig.fromJson({
      ...fixtureData('app_config'),
      'features': {
        'release_scope': 'full',
        'sponsorship': true,
        'flags': {
          'team_management': true,
          'vendor_directory': false,
          'qa_comments': true,
          // A newer server: ignored.
          'teleport': true,
          // Mistyped: ignored (reads as false).
          'coupons': 'yes',
        },
      },
    });
    expect(config.releaseScope, 'full');
    expect(config.sponsorshipEnabled, isTrue);
    expect(config.flags.enabled(Feature.teamManagement), isTrue);
    expect(config.flags.enabled(Feature.vendorDirectory), isFalse);
    expect(config.flags.enabled(Feature.qaComments), isTrue);
    expect(config.flags.enabled(Feature.billingInvoices), isFalse);
    expect(config.flags.enabled(Feature.coupons), isFalse);
    expect(config.flags.asMap, hasLength(23));
  });

  test('a server without flags (today\'s fixture) reads as nothing on', () {
    final config = AppConfig.fromJson(fixtureData('app_config'));
    expect(config.releaseScope, 'core');
    // The legacy key keeps working.
    expect(config.sponsorshipEnabled, isTrue);
    expect(config.flags, FeatureFlags.none);
    for (final feature in Feature.values) {
      expect(config.flags.enabled(feature), isFalse, reason: feature.wire);
    }
  });

  test('the core and full fixtures follow §1.3', () {
    final core = AppConfig.fromJson(
      ScopeFlags.appConfigJson(ScopeFlags.core, scope: 'core'),
    );
    expect(core.releaseScope, 'core');
    // Sponsorship is core since FEEDBACK_R1.md §14 (`sponsorship.enabled`).
    expect(core.sponsorshipEnabled, isTrue);
    expect(core.flags.enabled(Feature.qaComments), isTrue);
    expect(core.flags.enabled(Feature.attachments), isTrue);
    expect(core.flags.enabled(Feature.cancelCompetition), isTrue);
    expect(core.flags.enabled(Feature.teamManagement), isFalse);
    expect(core.flags.enabled(Feature.sealedFormat), isFalse);
    // FEEDBACK_R1.md §3: the new core values.
    for (final feature in [
      Feature.vendorDirectory,
      Feature.sponsorship,
      Feature.darkMode,
      Feature.extendCompetition,
      Feature.supplierImport,
    ]) {
      expect(core.flags.enabled(feature), isTrue, reason: feature.wire);
    }
    expect(core.flags.enabled(Feature.advancedRules), isFalse);
    expect(core.flags.enabled(Feature.coupons), isFalse);
    expect(core.flags.enabled(Feature.csvImportExport), isFalse);

    final full = AppConfig.fromJson(
      ScopeFlags.appConfigJson(ScopeFlags.full, scope: 'full'),
    );
    expect(full.sponsorshipEnabled, isTrue);
    expect(full.flags.enabled(Feature.teamManagement), isTrue);
    expect(full.flags.enabled(Feature.billingInvoices), isTrue);
    for (final reserved in ScopeFlags.reserved) {
      expect(full.flags.enabled(reserved), isFalse, reason: reserved.wire);
    }
  });

  test('FeatureFlags are values', () {
    expect(
      FeatureFlags({Feature.darkMode: true}),
      FeatureFlags.fromJson({'dark_mode': true}),
    );
    expect(FeatureFlags.fromJson(null), FeatureFlags.none);
    expect(FeatureFlags.fromJson(const {}), FeatureFlags.none);
    expect(FeatureFlags({Feature.darkMode: true}), isNot(FeatureFlags.none));
  });

  group('mobile surfaces (RELEASE_SCOPE.md §4.1)', () {
    test('every surface is off in core and on in full', () {
      final core = AppConfig.fromJson(
        ScopeFlags.appConfigJson(ScopeFlags.core, scope: 'core'),
      );
      final full = AppConfig.fromJson(
        ScopeFlags.appConfigJson(ScopeFlags.full, scope: 'full'),
      );
      expect(core.surfaces, MobileSurfaces.none);
      expect(full.surfaces, MobileSurfaces.all);
      for (final surface in MobileSurface.values) {
        expect(core.surfaces.enabled(surface), isFalse, reason: surface.name);
        expect(full.surfaces.enabled(surface), isTrue, reason: surface.name);
      }
    });

    test('an unknown or missing scope reads as core (the minimal app)', () {
      expect(MobileSurfaces.forScope('beta'), MobileSurfaces.none);
      final legacy = AppConfig.fromJson({
        ...fixtureData('app_config'),
        'features': {'sponsorship': false},
      });
      expect(legacy.releaseScope, 'core');
      expect(legacy.surfaces, MobileSurfaces.none);
    });
  });
}
