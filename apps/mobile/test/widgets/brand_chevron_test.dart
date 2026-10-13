import 'package:bafo/core/models/competition_enums.dart';
import 'package:bafo/core/theme/derived_colors.dart';
import 'package:bafo/core/theme/tokens.dart';
import 'package:bafo/widgets/widgets.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';

import '../helpers/pump.dart';

/// FEEDBACK_R1.md §13.1–§13.2: the logo chevrons on the direction chip and
/// next to prices.
void main() {
  test('price chevron table (§13.2)', () {
    expect(priceChevron(Direction.tender, isBest: true), (
      shape: ChevronShape.down,
      tone: ChevronTone.green,
    ));
    expect(priceChevron(Direction.tender, isBest: false), (
      shape: ChevronShape.up,
      tone: ChevronTone.red,
    ));
    expect(priceChevron(Direction.auction, isBest: true), (
      shape: ChevronShape.up,
      tone: ChevronTone.green,
    ));
    expect(priceChevron(Direction.auction, isBest: false), (
      shape: ChevronShape.down,
      tone: ChevronTone.red,
    ));
    expect(priceChevron(Direction.tender, isBest: null), isNull);
    expect(priceChevron(Direction.unknown, isBest: true), isNull);
  });

  test('direction chevrons (§13.1): tender green down, auction red up', () {
    expect(directionChevron(Direction.tender), (
      shape: ChevronShape.down,
      tone: ChevronTone.green,
    ));
    expect(directionChevron(Direction.auction), (
      shape: ChevronShape.up,
      tone: ChevronTone.red,
    ));
    expect(directionChevron(Direction.unknown), isNull);
  });

  test('brand colours, brighter on dark surfaces', () {
    expect(
      BrandChevron.colorOf(ChevronTone.green, Brightness.light),
      BafoTokens.brandGreen,
    );
    expect(
      BrandChevron.colorOf(ChevronTone.red, Brightness.light),
      BafoTokens.brandRed,
    );
    expect(
      BrandChevron.colorOf(ChevronTone.green, Brightness.dark),
      BafoDerivedColors.darkGreen,
    );
    expect(
      BrandChevron.colorOf(ChevronTone.red, Brightness.dark),
      BafoDerivedColors.darkRed,
    );
  });

  testWidgets('the price chevron is labelled; null renders nothing', (
    tester,
  ) async {
    final semantics = tester.ensureSemantics();
    await pumpLocalized(
      tester,
      const Row(
        children: [
          PriceChevron(direction: Direction.tender, isBest: true),
          PriceChevron(direction: Direction.tender, isBest: false),
          PriceChevron(direction: Direction.auction, isBest: null),
        ],
      ),
    );
    expect(find.byType(BrandChevron), findsNWidgets(2));
    expect(find.bySemanticsLabel('أفضل سعر'), findsOneWidget);
    expect(find.bySemanticsLabel('ليس أفضل سعر'), findsOneWidget);
    semantics.dispose();
  });

  testWidgets('chevrons are never mirrored in RTL', (tester) async {
    await pumpLocalized(
      tester,
      const DirectionChip(direction: Direction.tender),
    );
    final paint = tester.widget<CustomPaint>(
      find.descendant(
        of: find.byType(BrandChevron),
        matching: find.byType(CustomPaint),
      ),
    );
    final painter = paint.painter! as BrandChevronPainter;
    expect(painter.shape, ChevronShape.down);
    expect(painter.color, BafoTokens.brandGreen);
    // No Transform flips the chevron in Arabic.
    expect(
      find.ancestor(
        of: find.byType(BrandChevron),
        matching: find.byType(Transform),
      ),
      findsNothing,
    );
  });

  test('the painter repaints only when the shape or colour changes', () {
    const a = BrandChevronPainter(
      shape: ChevronShape.up,
      color: BafoTokens.brandRed,
    );
    const b = BrandChevronPainter(
      shape: ChevronShape.up,
      color: BafoTokens.brandRed,
    );
    const c = BrandChevronPainter(
      shape: ChevronShape.down,
      color: BafoTokens.brandRed,
    );
    expect(a.shouldRepaint(b), isFalse);
    expect(a.shouldRepaint(c), isTrue);
  });
}
