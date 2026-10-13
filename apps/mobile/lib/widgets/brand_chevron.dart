import 'package:bafo/core/l10n/l10n.dart';
import 'package:bafo/core/models/competition_enums.dart';
import 'package:bafo/core/theme/derived_colors.dart';
import 'package:bafo/core/theme/tokens.dart';
import 'package:material_ui/material_ui.dart';

/// Which of the two logo chevrons (`icon_master.svg`).
enum ChevronShape {
  /// The green V of the logo: heavier stroke (32/200).
  down,

  /// The red Λ of the logo: lighter stroke (22/200).
  up,
}

/// The brand colour of a chevron (FEEDBACK_R1.md §13.1).
enum ChevronTone { green, red }

/// One logo chevron drawn with the geometry of
/// `assets/brand/02_logo_files/vector-source/icon_master.svg`, centred in its
/// own 200 × 200 box. It is never mirrored in RTL: the shape carries the
/// direction. Colours: brand green `#0E9F6E` / red `#B3261E`, and the
/// brighter `#16C27E` / `#EB6B5D` on dark surfaces.
class BrandChevron extends StatelessWidget {
  const BrandChevron({
    required this.shape,
    required this.tone,
    this.size = 16,
    this.semanticLabel,
    super.key,
  });

  final ChevronShape shape;
  final ChevronTone tone;
  final double size;

  /// Announced when set; otherwise the chevron is decorative (a text label
  /// next to it already says the same, so colour is never the only signal).
  final String? semanticLabel;

  /// The colour of [tone] for [brightness].
  static Color colorOf(ChevronTone tone, Brightness brightness) {
    final dark = brightness == Brightness.dark;
    return switch (tone) {
      ChevronTone.green =>
        dark ? BafoDerivedColors.darkGreen : BafoTokens.brandGreen,
      ChevronTone.red => dark ? BafoDerivedColors.darkRed : BafoTokens.brandRed,
    };
  }

  @override
  Widget build(BuildContext context) {
    final color = colorOf(tone, Theme.of(context).brightness);
    final paint = CustomPaint(
      size: Size.square(size),
      painter: BrandChevronPainter(shape: shape, color: color),
    );
    final label = semanticLabel;
    if (label == null) return ExcludeSemantics(child: paint);
    return Semantics(label: label, image: true, child: paint);
  }
}

/// Paints one logo chevron into a square canvas.
class BrandChevronPainter extends CustomPainter {
  const BrandChevronPainter({required this.shape, required this.color});

  final ChevronShape shape;
  final Color color;

  /// The logo polylines, re-centred vertically in the 200 × 200 box (the
  /// master stacks them: V at y 45–135, Λ at y 100–160).
  static const List<Offset> _down = [
    Offset(45, 55),
    Offset(100, 145),
    Offset(155, 55),
  ];
  static const List<Offset> _up = [
    Offset(55, 130),
    Offset(100, 70),
    Offset(145, 130),
  ];

  @override
  void paint(Canvas canvas, Size size) {
    final scale = size.shortestSide / 200;
    final points = shape == ChevronShape.down ? _down : _up;
    final stroke = (shape == ChevronShape.down ? 32 : 22) * scale;
    final dx = (size.width - 200 * scale) / 2;
    final dy = (size.height - 200 * scale) / 2;
    final path = Path()
      ..moveTo(dx + points[0].dx * scale, dy + points[0].dy * scale)
      ..lineTo(dx + points[1].dx * scale, dy + points[1].dy * scale)
      ..lineTo(dx + points[2].dx * scale, dy + points[2].dy * scale);
    canvas.drawPath(
      path,
      Paint()
        ..color = color
        ..style = PaintingStyle.stroke
        ..strokeWidth = stroke
        ..strokeCap = StrokeCap.round
        ..strokeJoin = StrokeJoin.round
        ..isAntiAlias = true,
    );
  }

  @override
  bool shouldRepaint(BrandChevronPainter oldDelegate) =>
      oldDelegate.shape != shape || oldDelegate.color != color;
}

/// The chevron of a competition direction (item 3): tender → green down
/// («الأقل سعراً يفوز»), auction → red up («الأعلى سعراً يفوز»).
({ChevronShape shape, ChevronTone tone})? directionChevron(Direction direction) =>
    switch (direction) {
      Direction.tender => (shape: ChevronShape.down, tone: ChevronTone.green),
      Direction.auction => (shape: ChevronShape.up, tone: ChevronTone.red),
      Direction.unknown => null,
    };

/// The chevron next to a price (item 13, FEEDBACK_R1.md §13.2): the best
/// price is green and points the winning way (down for a tender, up for an
/// auction); any other price is red and points the other way. Null when the
/// viewer does not know whether the price is the best.
({ChevronShape shape, ChevronTone tone})? priceChevron(
  Direction direction, {
  required bool? isBest,
}) {
  if (isBest == null) return null;
  return switch (direction) {
    Direction.tender =>
      isBest
          ? (shape: ChevronShape.down, tone: ChevronTone.green)
          : (shape: ChevronShape.up, tone: ChevronTone.red),
    Direction.auction =>
      isBest
          ? (shape: ChevronShape.up, tone: ChevronTone.green)
          : (shape: ChevronShape.down, tone: ChevronTone.red),
    Direction.unknown => null,
  };
}

/// [priceChevron] as a widget with its accessible label («أفضل سعر» /
/// «ليس أفضل سعر»). Renders nothing when [isBest] is null. Not used on the
/// start price, the own offers history or input fields.
class PriceChevron extends StatelessWidget {
  const PriceChevron({
    required this.direction,
    required this.isBest,
    this.size = 14,
    super.key,
  });

  final Direction direction;
  final bool? isBest;
  final double size;

  @override
  Widget build(BuildContext context) {
    final chevron = priceChevron(direction, isBest: isBest);
    if (chevron == null) return const SizedBox.shrink();
    final l10n = context.l10n;
    return BrandChevron(
      shape: chevron.shape,
      tone: chevron.tone,
      size: size,
      semanticLabel: isBest! ? l10n.priceChevronBest : l10n.priceChevronNotBest,
    );
  }
}
