import 'package:bafo/core/l10n/l10n.dart';
import 'package:bafo/core/theme/derived_colors.dart';
import 'package:bafo/core/theme/tokens.dart';
import 'package:flutter_svg/flutter_svg.dart';
import 'package:material_ui/material_ui.dart';

/// The BAFO symbol (green V over red Λ) from the vector master.
///
/// The wordmark is never re-typeset as live text (05_brand.md §2.4); until
/// vector lockups exist, screens show the symbol only. Minimum size: 24 dp.
class BrandMark extends StatelessWidget {
  const BrandMark({
    this.size = 48,
    this.excludeFromSemantics = false,
    super.key,
  });

  static const String asset = 'assets/brand/mark.svg';

  final double size;

  /// Set when an adjacent text already names the app.
  final bool excludeFromSemantics;

  @override
  Widget build(BuildContext context) {
    assert(size >= 24, 'The mark must be at least 24 dp high.');
    final dark = Theme.of(context).brightness == Brightness.dark;
    return SvgPicture.asset(
      asset,
      width: size,
      height: size,
      // Dark surfaces (FEEDBACK_R1.md §13.4): the brighter brand green and
      // red keep the mark legible on charcoal.
      colorMapper: dark ? const _DarkMarkColors() : null,
      excludeFromSemantics: excludeFromSemantics,
      semanticsLabel: excludeFromSemantics ? null : context.l10n.appName,
    );
  }
}

/// Maps the master's green and red to their dark-surface variants.
class _DarkMarkColors extends ColorMapper {
  const _DarkMarkColors();

  @override
  Color substitute(
    String? id,
    String elementName,
    String attributeName,
    Color color,
  ) {
    if (color == BafoTokens.brandGreen) return BafoDerivedColors.darkGreen;
    if (color == BafoTokens.brandRed) return BafoDerivedColors.darkRed;
    return color;
  }
}
