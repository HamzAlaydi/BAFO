import 'dart:async';

import 'package:bafo/core/api/api_exception.dart';
import 'package:bafo/core/l10n/l10n.dart';
import 'package:bafo/core/theme/spacing.dart';
import 'package:bafo/core/time/bafo_date_format.dart';
import 'package:bafo/core/time/server_clock.dart';
import 'package:bafo/features/competitions/data/competitions_repository.dart';
import 'package:bafo/features/competitions/domain/competition.dart';
import 'package:bafo/features/issuer/presentation/widgets/issuer_widgets.dart';
import 'package:bafo/widgets/widgets.dart';
import 'package:equatable/equatable.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:material_ui/material_ui.dart';

/// The quick picks of M63 (FEEDBACK_R1.md §8.2), counted from the current
/// effective close.
enum ExtendPick {
  plus30(Duration(minutes: 30)),
  plusHour(Duration(hours: 1)),
  plusDay(Duration(days: 1)),
  custom(null);

  const ExtendPick(this.delta);

  final Duration? delta;
}

/// The reason chips of M63; each fills the reason text, "Other" asks for it.
enum ExtendReasonChip { participants, documents, other }

/// Mirrors of the server rules, for feedback only (the server decides).
abstract final class ExtendRules {
  /// Setting `competitions.min_extend_minutes`.
  static const Duration minExtension = Duration(minutes: 5);
  static const int reasonMin = 5;
  static const int reasonMax = 1000;
}

sealed class ExtendState extends Equatable {
  const ExtendState();

  @override
  List<Object?> get props => [];
}

final class ExtendIdle extends ExtendState {
  const ExtendIdle({this.error});

  final ApiException? error;

  @override
  List<Object?> get props => [error];
}

final class ExtendSubmitting extends ExtendState {
  const ExtendSubmitting();
}

final class ExtendDone extends ExtendState {
  const ExtendDone(this.competition);

  final Competition competition;

  @override
  List<Object?> get props => [competition];
}

/// M63: `POST /competitions/{id}/extend` while scheduled or live. No
/// optimistic state: the new close shows once the server answers (CD9).
class ExtendCompetitionCubit extends Cubit<ExtendState> {
  ExtendCompetitionCubit({
    required this._competitions,
    required this.competitionId,
  }) : super(const ExtendIdle());

  final CompetitionsRepository _competitions;
  final String competitionId;

  Future<void> extend({
    required DateTime newCloseAt,
    required String reason,
  }) async {
    if (state is ExtendSubmitting) return;
    emit(const ExtendSubmitting());
    try {
      final competition = await _competitions.extend(
        competitionId,
        newCloseAt: newCloseAt,
        reason: reason.trim(),
      );
      if (!isClosed) emit(ExtendDone(competition));
    } on ApiException catch (error) {
      if (!isClosed) emit(ExtendIdle(error: error));
    }
  }
}

/// The minimum new close: the current close plus 5 minutes.
DateTime minimumNewClose(DateTime currentClose) =>
    currentClose.add(ExtendRules.minExtension);

/// M63, the extend sheet: quick picks from the effective close, a Riyadh
/// date and time for "custom", and a reason (chips plus text, 5–1000).
/// Resolves to the updated competition, or null when dismissed.
Future<Competition?> showExtendSheet(
  BuildContext context, {
  required Competition competition,
  DateTime? effectiveCloseAt,
}) {
  final repository = context.read<CompetitionsRepository>();
  return showBafoBottomSheet<Competition>(
    context,
    title: context.l10n.issuerExtendTitle,
    builder: (_) => BlocProvider(
      create: (_) => ExtendCompetitionCubit(
        competitions: repository,
        competitionId: competition.id,
      ),
      child: ExtendSheet(
        currentClose:
            effectiveCloseAt ??
            competition.schedule.effectiveCloseAt ??
            competition.schedule.scheduledCloseAt,
      ),
    ),
  );
}

class ExtendSheet extends StatefulWidget {
  const ExtendSheet({required this.currentClose, super.key});

  /// The close the picks start from (null: only "custom" makes sense).
  final DateTime? currentClose;

  @override
  State<ExtendSheet> createState() => _ExtendSheetState();
}

class _ExtendSheetState extends State<ExtendSheet> {
  final TextEditingController _reason = TextEditingController();
  ExtendPick? _pick;
  DateTime? _custom;
  ExtendReasonChip? _chip;
  bool _showErrors = false;

  @override
  void dispose() {
    _reason.dispose();
    super.dispose();
  }

  DateTime? get _newClose {
    final pick = _pick;
    if (pick == null) return null;
    final delta = pick.delta;
    final base = widget.currentClose;
    if (delta == null) return _custom;
    return base?.add(delta);
  }

  DateTime? get _minimum {
    final base = widget.currentClose;
    return base == null ? null : minimumNewClose(base);
  }

  String? _closeError(AppLocalizations l10n, ApiException? server) {
    final newClose = _newClose;
    final minimum = _minimum;
    final language = context.languageCode;
    if (server?.code == 'extend_invalid') {
      final raw = server!.details['min_new_close_at'];
      final parsed = raw is String ? DateTime.tryParse(raw)?.toUtc() : null;
      if (parsed != null) {
        return l10n.issuerExtendTooEarly(
          BafoDateFormat.deadline(parsed, language, l10n),
        );
      }
      return errorMessage(l10n, server);
    }
    if (!_showErrors) return null;
    if (newClose == null) return l10n.issuerExtendPickClose;
    if (minimum != null && newClose.isBefore(minimum)) {
      return l10n.issuerExtendTooEarly(
        BafoDateFormat.deadline(minimum, language, l10n),
      );
    }
    return null;
  }

  String? _reasonError(AppLocalizations l10n) {
    if (!_showErrors) return null;
    final length = _reason.text.trim().length;
    if (length < ExtendRules.reasonMin) return l10n.issuerExtendReasonTooShort;
    return null;
  }

  void _selectChip(AppLocalizations l10n, ExtendReasonChip chip) {
    setState(() {
      _chip = chip;
      _reason.text = switch (chip) {
        ExtendReasonChip.participants => l10n.issuerExtendReasonParticipants,
        ExtendReasonChip.documents => l10n.issuerExtendReasonDocuments,
        ExtendReasonChip.other => '',
      };
    });
  }

  void _submit(AppLocalizations l10n) {
    setState(() => _showErrors = true);
    final newClose = _newClose;
    final minimum = _minimum;
    if (newClose == null ||
        (minimum != null && newClose.isBefore(minimum)) ||
        _reasonError(l10n) != null) {
      return;
    }
    unawaited(
      context.read<ExtendCompetitionCubit>().extend(
        newCloseAt: newClose,
        reason: _reason.text,
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = context.languageCode;
    final current = widget.currentClose;
    return BlocConsumer<ExtendCompetitionCubit, ExtendState>(
      listener: (context, state) {
        if (state is ExtendDone) {
          Navigator.of(context).pop(state.competition);
        }
      },
      builder: (context, state) {
        final busy = state is ExtendSubmitting;
        final serverError = state is ExtendIdle ? state.error : null;
        final closeError = _closeError(l10n, serverError);
        final otherError =
            serverError != null && serverError.code != 'extend_invalid'
            ? serverError
            : null;
        final newClose = _newClose;
        return Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (current != null)
              Text(
                l10n.issuerExtendCurrentClose(
                  BafoDateFormat.deadline(current, language, l10n),
                ),
                style: theme.textTheme.bodyMedium,
              ),
            const SizedBox(height: BafoSpacing.md),
            Wrap(
              spacing: BafoSpacing.sm,
              runSpacing: BafoSpacing.sm,
              children: [
                for (final pick in ExtendPick.values)
                  if (pick.delta == null || current != null)
                    ChoiceChip(
                      key: ValueKey('extend.pick.${pick.name}'),
                      label: Text(switch (pick) {
                        ExtendPick.plus30 => l10n.issuerExtendPlus30,
                        ExtendPick.plusHour => l10n.issuerExtendPlusHour,
                        ExtendPick.plusDay => l10n.issuerExtendPlusDay,
                        ExtendPick.custom => l10n.issuerExtendCustom,
                      }),
                      selected: _pick == pick,
                      onSelected: busy
                          ? null
                          : (_) => setState(() => _pick = pick),
                    ),
              ],
            ),
            if (_pick == ExtendPick.custom) ...[
              const SizedBox(height: BafoSpacing.md),
              DateTimeField(
                key: const Key('extend.custom'),
                label: l10n.issuerExtendNewClose,
                value: _custom,
                firstDate: _minimum ?? context.read<ServerClock>().now(),
                enabled: !busy,
                required: true,
                onChanged: (value) => setState(() => _custom = value),
              ),
            ] else if (newClose != null) ...[
              const SizedBox(height: BafoSpacing.md),
              KeyValueList(
                items: [
                  KeyValue(
                    l10n.issuerExtendNewClose,
                    BafoDateFormat.deadline(newClose, language, l10n),
                  ),
                ],
              ),
            ],
            if (closeError != null) ...[
              const SizedBox(height: BafoSpacing.sm),
              Semantics(
                liveRegion: true,
                child: Text(
                  closeError,
                  key: const Key('extend.closeError'),
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: theme.colorScheme.error,
                  ),
                ),
              ),
            ],
            const SizedBox(height: BafoSpacing.lg),
            Text(
              l10n.issuerExtendReasonLabel,
              style: theme.textTheme.titleSmall,
            ),
            const SizedBox(height: BafoSpacing.sm),
            Wrap(
              spacing: BafoSpacing.sm,
              runSpacing: BafoSpacing.sm,
              children: [
                for (final chip in ExtendReasonChip.values)
                  ChoiceChip(
                    key: ValueKey('extend.reason.${chip.name}'),
                    label: Text(switch (chip) {
                      ExtendReasonChip.participants =>
                        l10n.issuerExtendReasonParticipants,
                      ExtendReasonChip.documents =>
                        l10n.issuerExtendReasonDocuments,
                      ExtendReasonChip.other => l10n.issuerExtendReasonOther,
                    }),
                    selected: _chip == chip,
                    onSelected: busy ? null : (_) => _selectChip(l10n, chip),
                  ),
              ],
            ),
            const SizedBox(height: BafoSpacing.md),
            BafoTextField(
              key: const Key('extend.reason'),
              label: l10n.issuerExtendReasonLabel,
              helperText: l10n.issuerExtendReasonHelper,
              controller: _reason,
              required: true,
              enabled: !busy,
              minLines: 2,
              maxLines: 4,
              maxLength: ExtendRules.reasonMax,
              errorText: _reasonError(l10n),
              onChanged: (_) {
                if (_showErrors) setState(() {});
              },
            ),
            if (otherError != null) ...[
              const SizedBox(height: BafoSpacing.sm),
              IssuerErrorNotice(error: otherError),
            ],
            const SizedBox(height: BafoSpacing.lg),
            BafoButton(
              key: const Key('extend.confirm'),
              label: l10n.issuerExtendConfirm,
              icon: Icons.more_time_rounded,
              loading: busy,
              expand: true,
              onPressed: issuerOffline(context) ? null : () => _submit(l10n),
            ),
          ],
        );
      },
    );
  }
}
