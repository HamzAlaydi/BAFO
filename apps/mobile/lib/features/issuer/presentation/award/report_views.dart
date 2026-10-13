import 'package:bafo/core/l10n/l10n.dart';
import 'package:bafo/core/models/competition_enums.dart';
import 'package:bafo/core/money/money.dart';
import 'package:bafo/core/money/money_format.dart';
import 'package:bafo/core/theme/spacing.dart';
import 'package:bafo/core/theme/typography.dart';
import 'package:bafo/features/competitions/domain/issuer_models.dart';
import 'package:bafo/features/issuer/presentation/award/award_cubits.dart';
import 'package:bafo/features/issuer/presentation/widgets/issuer_widgets.dart';
import 'package:bafo/widgets/widgets.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:material_ui/material_ui.dart';

/// The two report views of M48 (FEEDBACK_R1.md §15.3). The timeline is web
/// and PDF only in this round.
enum ReportView { summary, bars }

/// «التقرير»: a segmented switch between the summary list and the bar
/// chart, from `GET …/report/data`. Hidden while the data is unavailable.
class ReportViews extends StatefulWidget {
  const ReportViews({super.key});

  @override
  State<ReportViews> createState() => _ReportViewsState();
}

class _ReportViewsState extends State<ReportViews> {
  ReportView _view = ReportView.summary;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    return BlocBuilder<ReportDataCubit, ReportDataState>(
      builder: (context, state) {
        if (state is! ReportDataLoaded) return const SizedBox.shrink();
        final data = state.data;
        return Column(
          key: const Key('report.views'),
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            SectionHeader(title: l10n.issuerReportViewTitle),
            SegmentedButton<ReportView>(
              segments: [
                ButtonSegment(
                  value: ReportView.summary,
                  label: Text(l10n.issuerReportViewSummary),
                  icon: const Icon(Icons.table_rows_outlined),
                ),
                ButtonSegment(
                  value: ReportView.bars,
                  label: Text(l10n.issuerReportViewBars),
                  icon: const Icon(Icons.bar_chart_rounded),
                ),
              ],
              selected: {_view},
              showSelectedIcon: false,
              onSelectionChanged: (selection) =>
                  setState(() => _view = selection.first),
            ),
            const SizedBox(height: BafoSpacing.md),
            switch (_view) {
              ReportView.summary => ReportSummaryView(data: data),
              ReportView.bars => ReportBarChart(data: data),
            },
          ],
        );
      },
    );
  }
}

/// «الملخص»: the summary tiles and the final ranking list.
class ReportSummaryView extends StatelessWidget {
  const ReportSummaryView({required this.data, super.key});

  final ReportData data;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final summary = data.summary;
    final improvement = summary.improvementVsStartBps;
    final muted = theme.textTheme.bodySmall?.copyWith(
      color: theme.colorScheme.onSurfaceVariant,
    );
    return Column(
      key: const Key('report.summary'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        MetricGrid(
          tiles: [
            MetricTile(
              label: l10n.issuerCountOffers,
              value: '${summary.offersCount}',
            ),
            MetricTile(
              label: l10n.issuerCountJoined,
              value: '${summary.participantsJoined}',
            ),
            MetricTile(
              label: l10n.issuerCountWithOffers,
              value: '${summary.participantsWithOffers}',
            ),
            MetricTile(
              label: l10n.issuerBlindImprovements,
              value: '${summary.bestImprovementsCount}',
            ),
            if (improvement != null)
              MetricTile(
                label: l10n.issuerLiveImprovement(data.direction.wire),
                value: formatSignedBps(improvement),
              ),
            MetricTile(
              label: l10n.issuerTimelineExtensions,
              value: '${summary.extensionCount}',
            ),
          ],
        ),
        const SizedBox(height: BafoSpacing.md),
        if (data.finalRanking.isEmpty)
          Text(l10n.issuerReportNoOffers, style: theme.textTheme.bodyMedium)
        else
          for (final row in data.finalRanking)
            Padding(
              padding: const EdgeInsetsDirectional.only(bottom: BafoSpacing.sm),
              child: BafoCard(
                padding: const EdgeInsetsDirectional.all(BafoSpacing.md),
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    RankText(rank: row.rank),
                    const SizedBox(width: BafoSpacing.xs),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            participantLabel(
                              l10n,
                              row.aliasNo,
                              row.organizationName,
                            ),
                            style: theme.textTheme.titleSmall,
                          ),
                          const SizedBox(height: BafoSpacing.xxs),
                          if (row.amountMinor != null)
                            Row(
                              children: [
                                AmountText(
                                  row.amountMinor!,
                                  currency: data.currency,
                                  style: theme.textTheme.bodyLarge?.copyWith(
                                    fontWeight: FontWeight.w600,
                                  ),
                                ),
                                const SizedBox(width: BafoSpacing.xs),
                                PriceChevron(
                                  direction: data.direction,
                                  isBest: row.isBest,
                                ),
                              ],
                            ),
                          if (row.firstAmountMinor != null)
                            Text(
                              l10n.issuerLiveFirstOffer(
                                ltrIsolate(
                                  MoneyFormat.format(
                                    Money(
                                      row.firstAmountMinor!,
                                      currency: data.currency,
                                    ),
                                    languageCode: context.languageCode,
                                  ),
                                ),
                              ),
                              style: muted,
                            ),
                          Text(
                            [
                              l10n.issuerLiveOffersCount(row.offersCount),
                              if (row.changeRatioBps != null)
                                l10n.issuerAwardChange(
                                  ltrIsolate(
                                    formatSignedBps(row.changeRatioBps!),
                                  ),
                                ),
                            ].join(' · '),
                            style: muted,
                          ),
                        ],
                      ),
                    ),
                  ],
                ),
              ),
            ),
      ],
    );
  }
}

/// «الأعمدة»: horizontal bars, best first (tender ascending, auction
/// descending). The best bar is brand green, the others neutral; each row
/// carries the amount and its price chevron, so colour is never the only
/// signal.
class ReportBarChart extends StatelessWidget {
  const ReportBarChart({required this.data, super.key});

  final ReportData data;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final rows = data.bestFirst;
    if (rows.isEmpty) {
      return Text(l10n.issuerReportNoOffers, style: theme.textTheme.bodyMedium);
    }
    final max = rows
        .map((row) => row.amountMinor!)
        .reduce((a, b) => a > b ? a : b);
    final best = BrandChevron.colorOf(ChevronTone.green, theme.brightness);
    final other = theme.colorScheme.outline.withValues(alpha: 0.6);
    final style = BafoTypography.tabular(
      theme.textTheme.bodySmall ?? const TextStyle(),
    );
    return BafoCard(
      key: const Key('report.bars'),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            l10n.issuerReportBarsCaption,
            style: theme.textTheme.bodySmall?.copyWith(
              color: theme.colorScheme.onSurfaceVariant,
            ),
          ),
          const SizedBox(height: BafoSpacing.md),
          for (final (index, row) in rows.indexed) ...[
            if (index > 0) const SizedBox(height: BafoSpacing.md),
            _BarRow(
              label: participantLabel(l10n, row.aliasNo, row.organizationName),
              amount: MoneyFormat.format(
                Money(row.amountMinor!, currency: data.currency),
                languageCode: context.languageCode,
              ),
              fraction: max <= 0 ? 0 : row.amountMinor! / max,
              color: index == 0 ? best : other,
              direction: data.direction,
              isBest: index == 0,
              style: style,
            ),
          ],
        ],
      ),
    );
  }
}

class _BarRow extends StatelessWidget {
  const _BarRow({
    required this.label,
    required this.amount,
    required this.fraction,
    required this.color,
    required this.direction,
    required this.isBest,
    required this.style,
  });

  final String label;
  final String amount;
  final double fraction;
  final Color color;
  final Direction direction;
  final bool isBest;
  final TextStyle style;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    return Semantics(
      label: l10n.issuerReportBarSemantics(label, amount),
      excludeSemantics: true,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              Expanded(
                child: Text(
                  label,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: Theme.of(context).textTheme.bodyMedium,
                ),
              ),
              const SizedBox(width: BafoSpacing.sm),
              Ltr(child: Text(amount, style: style)),
              const SizedBox(width: BafoSpacing.xs),
              PriceChevron(direction: direction, isBest: isBest),
            ],
          ),
          const SizedBox(height: BafoSpacing.xs),
          SizedBox(
            height: 14,
            child: CustomPaint(
              painter: ReportBarPainter(
                fraction: fraction,
                color: color,
                track: Theme.of(context).colorScheme.surfaceContainerHigh,
                textDirection: Directionality.of(context),
              ),
            ),
          ),
        ],
      ),
    );
  }
}

/// One horizontal bar on its track, growing from the reading start.
class ReportBarPainter extends CustomPainter {
  const ReportBarPainter({
    required this.fraction,
    required this.color,
    required this.track,
    required this.textDirection,
  });

  final double fraction;
  final Color color;
  final Color track;
  final TextDirection textDirection;

  @override
  void paint(Canvas canvas, Size size) {
    final radius = Radius.circular(size.height / 2);
    canvas.drawRRect(
      RRect.fromRectAndRadius(Offset.zero & size, radius),
      Paint()..color = track,
    );
    final width = (size.width * fraction.clamp(0, 1)).clamp(
      size.height,
      size.width,
    );
    final left = textDirection == TextDirection.rtl ? size.width - width : 0.0;
    canvas.drawRRect(
      RRect.fromRectAndRadius(
        Rect.fromLTWH(left, 0, width, size.height),
        radius,
      ),
      Paint()..color = color,
    );
  }

  @override
  bool shouldRepaint(ReportBarPainter oldDelegate) =>
      oldDelegate.fraction != fraction ||
      oldDelegate.color != color ||
      oldDelegate.track != track ||
      oldDelegate.textDirection != textDirection;
}
