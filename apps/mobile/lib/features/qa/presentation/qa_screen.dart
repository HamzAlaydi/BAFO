import 'dart:async';

import 'package:bafo/core/api/api_exception.dart';
import 'package:bafo/core/l10n/l10n.dart';
import 'package:bafo/core/realtime/competition_channel_hub.dart';
import 'package:bafo/core/realtime/unread_count_cubit.dart';
import 'package:bafo/core/session/session_cubit.dart';
import 'package:bafo/core/theme/spacing.dart';
import 'package:bafo/core/time/bafo_date_format.dart';
import 'package:bafo/core/time/server_clock.dart';
import 'package:bafo/features/competitions/data/competition_content_repositories.dart';
import 'package:bafo/features/competitions/data/competitions_repository.dart';
import 'package:bafo/features/competitions/domain/comment.dart';
import 'package:bafo/features/participant/presentation/widgets/offline_gate.dart';
import 'package:bafo/features/qa/presentation/qa_bloc.dart';
import 'package:bafo/widgets/widgets.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:material_ui/material_ui.dart';

/// M31: the Q&A room of a competition (FEEDBACK_R1.md §9) for the issuer,
/// participants and invitees.
///
/// Authors appear exactly as the server projects them: the issuer by name
/// with the «طارح المنافسة» badge; the viewer's own organisation as «أنتم»;
/// other participants as «أحد المتنافسين» (no alias, no name); the issuer
/// sees aliases and names. Questions are private until the issuer answers
/// them publicly; each thread shows its visibility. The owner or admin sets
/// the room's closing date (M64).
class QaScreen extends StatelessWidget {
  const QaScreen({required this.competitionId, super.key});

  final String competitionId;

  @override
  Widget build(BuildContext context) =>
      _QaProvider(competitionId: competitionId);
}

class _QaProvider extends StatefulWidget {
  const _QaProvider({required this.competitionId});

  final String competitionId;

  @override
  State<_QaProvider> createState() => _QaProviderState();
}

class _QaProviderState extends State<_QaProvider> {
  final ScrollController _scroll = ScrollController();

  /// Away from the newest comments (the top of the list).
  bool get _away => _scroll.hasClients && _scroll.offset > 120;

  @override
  void dispose() {
    _scroll.dispose();
    super.dispose();
  }

  static Stream<Map<String, dynamic>>? _notifications(BuildContext context) {
    try {
      return context.read<UnreadCountCubit>().notificationCreated;
    } on ProviderNotFoundException {
      return null;
    }
  }

  @override
  Widget build(BuildContext context) => BlocProvider(
    create: (context) => QaBloc(
      competitions: context.read<CompetitionsRepository>(),
      comments: context.read<CommentsRepository>(),
      hub: context.read<CompetitionChannelHub>(),
      competitionId: widget.competitionId,
      organizationId: context.read<SessionCubit>().state.me?.organization.id,
      isReaderAway: () => _away,
      notifications: _notifications(context),
    )..add(const QaStarted()),
    child: _QaView(scroll: _scroll),
  );
}

class _QaView extends StatefulWidget {
  const _QaView({required this.scroll});

  final ScrollController scroll;

  @override
  State<_QaView> createState() => _QaViewState();
}

class _QaViewState extends State<_QaView> {
  @override
  void initState() {
    super.initState();
    widget.scroll.addListener(_onScroll);
  }

  @override
  void dispose() {
    widget.scroll.removeListener(_onScroll);
    super.dispose();
  }

  void _onScroll() {
    final scroll = widget.scroll;
    if (!scroll.hasClients) return;
    final bloc = context.read<QaBloc>();
    if (scroll.offset <= 120) bloc.add(const QaUnseenCleared());
    if (scroll.position.pixels >= scroll.position.maxScrollExtent - 320) {
      bloc.add(const QaNextPageRequested());
    }
  }

  Future<void> _compose(QaLoaded state, {Comment? replyTo}) async {
    final l10n = context.l10n;
    final bloc = context.read<QaBloc>();
    final posted = await showQaComposeSheet(
      context,
      competitionId: state.competition.id,
      comments: context.read<CommentsRepository>(),
      mode: replyTo != null
          ? QaComposeMode.reply
          : (state.isIssuer
                ? QaComposeMode.announcement
                : QaComposeMode.question),
      parentId: replyTo?.id,
      // §9.1: the issuer chooses public or private per answer to a
      // question (announcement threads are public anyway).
      issuerReply: state.isIssuer && replyTo != null && replyTo.isQuestion,
    );
    if (!mounted) return;
    switch (posted) {
      case QaComposePosted(:final comment):
        bloc.add(QaCommentPosted(comment));
        // A public answer publishes the thread: reload its visibility.
        if (replyTo != null && state.isIssuer) bloc.add(const QaRefreshed());
        BafoToast.success(
          context,
          replyTo != null
              ? l10n.qaReplyPosted
              : (state.isIssuer ? l10n.qaAnnouncementPosted : l10n.qaPosted),
        );
      case QaComposeClosed():
        // `comments_closed`: the status changed; reload the page state.
        bloc.add(const QaRefreshed());
      case null:
        break;
    }
  }

  Future<void> _settings(QaLoaded state) async {
    final l10n = context.l10n;
    final saved = await showQaSettingsSheet(
      context,
      competitionId: state.competition.id,
      comments: context.read<CommentsRepository>(),
      closesAt: state.qa?.closesAt ?? state.competition.qa?.closesAt,
    );
    if (saved == null || !mounted) return;
    context.read<QaBloc>().add(QaSettingsSaved(saved));
    BafoToast.success(context, l10n.qaSettingsSaved);
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    return BlocConsumer<QaBloc, QaState>(
      listenWhen: (previous, current) =>
          current is QaLoaded &&
          current.actionError != null &&
          (previous is! QaLoaded ||
              previous.actionError != current.actionError),
      listener: (context, state) {
        if (state is QaLoaded && state.actionError != null) {
          BafoToast.error(context, errorMessage(l10n, state.actionError));
        }
      },
      builder: (context, state) {
        final loaded = state is QaLoaded ? state : null;
        return Scaffold(
          appBar: BafoAppBar(
            title: l10n.qaTitle,
            actions: [
              if (loaded != null && loaded.canManageQa)
                IconButton(
                  key: const Key('qa-settings'),
                  tooltip: l10n.qaSettingsTitle,
                  icon: const Icon(Icons.tune_rounded),
                  onPressed: () => unawaited(_settings(loaded)),
                ),
            ],
          ),
          floatingActionButton: loaded != null && loaded.canComment
              ? FloatingActionButton.extended(
                  key: const Key('qa-compose'),
                  onPressed: () => unawaited(_compose(loaded)),
                  icon: Icon(
                    loaded.isIssuer
                        ? Icons.campaign_outlined
                        : Icons.help_outline_rounded,
                  ),
                  label: Text(
                    loaded.isIssuer ? l10n.qaAnnounceAction : l10n.qaAskAction,
                  ),
                )
              : null,
          body: switch (state) {
            QaInitial() || QaLoading() => const LoadingSkeletonList(),
            QaNotFound() => NotFoundState(
              message: l10n.competitionsDetailNotFound,
            ),
            QaFailure(:final error) => ErrorState(
              error: error,
              onRetry: () => context.read<QaBloc>().add(const QaStarted()),
            ),
            QaLoaded() => Stack(
              children: [
                RefreshIndicator(
                  onRefresh: () async {
                    final bloc = context.read<QaBloc>()
                      ..add(const QaRefreshed());
                    await bloc.stream.firstWhere(
                      (s) => s is! QaLoaded || !s.refreshing,
                    );
                  },
                  child: _Threads(
                    state: state,
                    scroll: widget.scroll,
                    onReply: (thread) =>
                        unawaited(_compose(state, replyTo: thread)),
                    onPublish: (thread) => context.read<QaBloc>().add(
                      QaThreadPublished(thread.id),
                    ),
                  ),
                ),
                if (state.unseen > 0)
                  PositionedDirectional(
                    top: BafoSpacing.sm,
                    start: 0,
                    end: 0,
                    child: Center(
                      child: Semantics(
                        liveRegion: true,
                        child: ActionChip(
                          avatar: const Icon(
                            Icons.arrow_upward_rounded,
                            size: 16,
                          ),
                          label: Text(l10n.qaNewMessages(state.unseen)),
                          onPressed: () {
                            unawaited(
                              widget.scroll.animateTo(
                                0,
                                duration:
                                    MediaQuery.disableAnimationsOf(context)
                                    ? const Duration(milliseconds: 1)
                                    : const Duration(milliseconds: 300),
                                curve: Curves.easeOut,
                              ),
                            );
                            context.read<QaBloc>().add(const QaUnseenCleared());
                          },
                        ),
                      ),
                    ),
                  ),
              ],
            ),
          },
        );
      },
    );
  }
}

class _Threads extends StatelessWidget {
  const _Threads({
    required this.state,
    required this.scroll,
    required this.onReply,
    required this.onPublish,
  });

  final QaLoaded state;
  final ScrollController scroll;
  final ValueChanged<Comment> onReply;
  final ValueChanged<Comment> onPublish;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    // Closed is the room's window (FEEDBACK_R1.md §9.1), not a viewer who
    // may only read.
    final closed = !state.roomOpen;
    const header = 1;
    final footer = state.hasMore || state.loadMoreError != null ? 1 : 0;
    if (state.threads.isEmpty) {
      return ListView(
        controller: scroll,
        physics: const AlwaysScrollableScrollPhysics(),
        padding: BafoSpacing.pagePadding,
        children: [
          _QaHeader(state: state, closed: closed),
          const SizedBox(height: BafoSpacing.xl),
          EmptyState(
            icon: Icons.forum_outlined,
            title: l10n.qaEmptyTitle,
            message: l10n.qaEmptyMessage,
          ),
        ],
      );
    }
    return ListView.separated(
      controller: scroll,
      physics: const AlwaysScrollableScrollPhysics(),
      padding: const EdgeInsetsDirectional.fromSTEB(
        BafoSpacing.page,
        BafoSpacing.page,
        BafoSpacing.page,
        96,
      ),
      itemCount: header + state.threads.length + footer,
      separatorBuilder: (_, _) => const SizedBox(height: BafoSpacing.md),
      itemBuilder: (context, index) {
        if (index == 0) return _QaHeader(state: state, closed: closed);
        final position = index - header;
        if (position >= state.threads.length) {
          if (state.loadMoreError != null) {
            return Center(
              child: BafoButton.text(
                label: l10n.commonActionsRetry,
                onPressed: () =>
                    context.read<QaBloc>().add(const QaNextPageRequested()),
              ),
            );
          }
          return Padding(
            padding: const EdgeInsets.all(BafoSpacing.md),
            child: Center(
              child: SizedBox.square(
                dimension: 24,
                child: CircularProgressIndicator(
                  strokeWidth: 2,
                  semanticsLabel: l10n.commonLoading,
                ),
              ),
            ),
          );
        }
        final thread = state.threads[position];
        return QaThreadTile(
          key: ValueKey(thread.id),
          thread: thread,
          highlighted: state.highlighted,
          showUnanswered: state.isIssuer,
          publishing: state.publishing.contains(thread.id),
          onReply: state.canReplyTo(thread) ? () => onReply(thread) : null,
          onPublish: state.canPublish(thread) ? () => onPublish(thread) : null,
        );
      },
    );
  }
}

/// The room's state above the threads: the issuer's filter, and whether
/// (and until when) the room is open.
class _QaHeader extends StatelessWidget {
  const _QaHeader({required this.state, required this.closed});

  final QaLoaded state;
  final bool closed;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final closesAt = state.closesAt;
    final language = context.languageCode;
    final children = <Widget>[
      if (state.isIssuer)
        Wrap(
          spacing: BafoSpacing.sm,
          runSpacing: BafoSpacing.xs,
          children: [
            ChoiceChip(
              key: const Key('qa-filter-all'),
              label: Text(l10n.qaFilterAll),
              selected: state.filter == QaFilter.all,
              onSelected: (_) => context.read<QaBloc>().add(
                const QaFilterChanged(QaFilter.all),
              ),
            ),
            ChoiceChip(
              key: const Key('qa-filter-unanswered'),
              label: Text(l10n.qaFilterUnanswered(state.unansweredCount)),
              selected: state.filter == QaFilter.unanswered,
              onSelected: (_) => context.read<QaBloc>().add(
                const QaFilterChanged(QaFilter.unanswered),
              ),
            ),
          ],
        ),
      if (closed)
        InfoNotice(
          key: const Key('qa-closed'),
          tone: StatusTone.neutral,
          icon: Icons.lock_outline_rounded,
          title: l10n.qaClosedTitle,
          message: closesAt != null && !state.roomOpen
              ? l10n.qaClosedOn(
                  BafoDateFormat.deadline(closesAt, language, l10n),
                )
              : l10n.qaClosedBody,
        )
      else if (closesAt != null)
        Text(
          l10n.qaOpenUntil(BafoDateFormat.deadline(closesAt, language, l10n)),
          key: const Key('qa-open-until'),
          style: Theme.of(context).textTheme.bodySmall
              ?.copyWith(color: Theme.of(context).colorScheme.onSurfaceVariant),
        ),
    ];
    if (children.isEmpty) return const SizedBox.shrink();
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        for (final (index, child) in children.indexed) ...[
          if (index > 0) const SizedBox(height: BafoSpacing.sm),
          child,
        ],
      ],
    );
  }
}

/// The author line of a comment, from the server projection only.
String qaAuthorLabel(AppLocalizations l10n, CommentAuthor author) =>
    switch (author.kind) {
      CommentAuthorKind.issuer =>
        author.organizationName ?? l10n.competitionsDetailIssuer,
      CommentAuthorKind.me => l10n.qaAuthorMe,
      CommentAuthorKind.participant => switch ((
        author.aliasNo,
        author.organizationName,
      )) {
        (final int alias, final String name) => l10n.qaAuthorParticipantNamed(
          alias,
          name,
        ),
        (final int alias, null) => l10n.qaAuthorParticipant(alias),
        // FEEDBACK_R1.md §9.1: others see neither alias nor name.
        _ => l10n.qaAuthorAParticipant,
      },
      CommentAuthorKind.invitee => switch (author.organizationName) {
        final String name => l10n.qaAuthorInvitee(name),
        null => l10n.qaAuthorAParticipant,
      },
      CommentAuthorKind.unknown => l10n.qaAuthorUnknown,
    };

/// W18 `QaThread`: a question or announcement with its replies.
class QaThreadTile extends StatelessWidget {
  const QaThreadTile({
    required this.thread,
    this.highlighted = const {},
    this.onReply,
    this.onPublish,
    this.showUnanswered = false,
    this.publishing = false,
    super.key,
  });

  final Comment thread;
  final Set<String> highlighted;
  final VoidCallback? onReply;

  /// The issuer publishes this private question (§9.3).
  final VoidCallback? onPublish;

  /// The issuer's «بلا إجابة» pill.
  final bool showUnanswered;
  final bool publishing;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final announcement =
        thread.parentId == null &&
        thread.author.kind == CommentAuthorKind.issuer;
    return BafoCard(
      padding: const EdgeInsetsDirectional.all(BafoSpacing.md),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          _CommentBody(
            comment: thread,
            highlighted: highlighted.contains(thread.id),
            badge: announcement
                ? StatusPill(
                    label: l10n.qaAnnouncement,
                    tone: StatusTone.info,
                    icon: Icons.campaign_outlined,
                  )
                : null,
          ),
          if (thread.isQuestion) ...[
            const SizedBox(height: BafoSpacing.xs),
            Wrap(
              spacing: BafoSpacing.xs,
              runSpacing: BafoSpacing.xs,
              children: [
                thread.isPrivate
                    ? StatusPill(
                        key: ValueKey('qa-private-${thread.id}'),
                        label: l10n.qaVisibilityPrivate,
                        icon: Icons.lock_outline_rounded,
                      )
                    : StatusPill(
                        key: ValueKey('qa-public-${thread.id}'),
                        label: l10n.qaVisibilityPublic,
                        tone: StatusTone.info,
                        icon: Icons.public_rounded,
                      ),
                if (showUnanswered && thread.isUnanswered)
                  StatusPill(
                    label: l10n.qaUnanswered,
                    tone: StatusTone.warning,
                    icon: Icons.help_outline_rounded,
                  ),
              ],
            ),
          ],
          if (thread.replies.isNotEmpty) ...[
            const SizedBox(height: BafoSpacing.sm),
            Semantics(
              label: l10n.qaRepliesCount(thread.replies.length),
              child: Container(
                padding: const EdgeInsetsDirectional.only(
                  start: BafoSpacing.md,
                ),
                decoration: BoxDecoration(
                  border: BorderDirectional(
                    start: BorderSide(
                      color: theme.colorScheme.outlineVariant,
                      width: 2,
                    ),
                  ),
                ),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    for (final reply in thread.replies)
                      Padding(
                        padding: const EdgeInsetsDirectional.only(
                          top: BafoSpacing.sm,
                        ),
                        child: _CommentBody(
                          comment: reply,
                          highlighted: highlighted.contains(reply.id),
                        ),
                      ),
                  ],
                ),
              ),
            ),
          ],
          if (onReply != null || onPublish != null)
            Wrap(
              alignment: WrapAlignment.end,
              spacing: BafoSpacing.xs,
              children: [
                if (onPublish != null)
                  BafoButton.text(
                    key: ValueKey('qa-publish-${thread.id}'),
                    label: l10n.qaPublishAction,
                    icon: Icons.public_rounded,
                    loading: publishing,
                    onPressed: publishing ? null : onPublish,
                  ),
                if (onReply != null)
                  BafoButton.text(
                    label: l10n.qaReplyAction,
                    icon: Icons.reply_rounded,
                    onPressed: onReply,
                  ),
              ],
            ),
        ],
      ),
    );
  }
}

class _CommentBody extends StatelessWidget {
  const _CommentBody({
    required this.comment,
    required this.highlighted,
    this.badge,
  });

  final Comment comment;
  final bool highlighted;
  final Widget? badge;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final author = comment.author;
    final issuer = author.kind == CommentAuthorKind.issuer;
    final time = BafoDateFormat.relative(
      comment.createdAt,
      now: context.read<ServerClock>().now(),
      languageCode: context.languageCode,
      l10n: l10n,
    );
    return AnimatedContainer(
      duration: MediaQuery.disableAnimationsOf(context)
          ? Duration.zero
          : const Duration(milliseconds: 300),
      padding: const EdgeInsetsDirectional.all(BafoSpacing.xs),
      decoration: BoxDecoration(
        color: highlighted ? theme.colorScheme.surfaceContainerLow : null,
        borderRadius: BorderRadius.circular(BafoRadii.sm),
      ),
      child: MergeSemantics(
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Wrap(
              spacing: BafoSpacing.xs,
              runSpacing: BafoSpacing.xxs,
              crossAxisAlignment: WrapCrossAlignment.center,
              children: [
                Text(
                  qaAuthorLabel(l10n, author),
                  style: theme.textTheme.labelLarge,
                ),
                if (issuer)
                  StatusPill(
                    label: l10n.competitionsDetailIssuer,
                    tone: StatusTone.success,
                    icon: Icons.verified_outlined,
                  ),
                ?badge,
                Text(
                  time,
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: theme.colorScheme.onSurfaceVariant,
                  ),
                ),
              ],
            ),
            const SizedBox(height: BafoSpacing.xs),
            Text(comment.body, style: theme.textTheme.bodyMedium),
          ],
        ),
      ),
    );
  }
}

enum QaComposeMode { question, announcement, reply }

/// The outcome of the ask/reply sheet.
sealed class QaComposeResult {
  const QaComposeResult();
}

final class QaComposePosted extends QaComposeResult {
  const QaComposePosted(this.comment);

  final Comment comment;
}

/// `comments_closed`: Q&A closed while the sheet was open.
final class QaComposeClosed extends QaComposeResult {
  const QaComposeClosed();
}

/// M32: 1–2000 characters with a counter.
Future<QaComposeResult?> showQaComposeSheet(
  BuildContext context, {
  required String competitionId,
  required CommentsRepository comments,
  required QaComposeMode mode,
  String? parentId,
  bool issuerReply = false,
}) {
  final l10n = context.l10n;
  return showBafoBottomSheet<QaComposeResult>(
    context,
    title: switch (mode) {
      QaComposeMode.question => l10n.qaAskAction,
      QaComposeMode.announcement => l10n.qaAnnounceAction,
      QaComposeMode.reply => l10n.qaReplyTitle,
    },
    builder: (_) => BlocProvider(
      create: (_) => QaComposerCubit(
        comments: comments,
        competitionId: competitionId,
        parentId: parentId,
      ),
      child: _ComposeSheet(mode: mode, issuerReply: issuerReply),
    ),
  );
}

class _ComposeSheet extends StatefulWidget {
  const _ComposeSheet({required this.mode, this.issuerReply = false});

  final QaComposeMode mode;

  /// The issuer answers a question: public (default) or private.
  final bool issuerReply;

  @override
  State<_ComposeSheet> createState() => _ComposeSheetState();
}

class _ComposeSheetState extends State<_ComposeSheet> {
  final TextEditingController _body = TextEditingController();
  final GlobalKey<FormState> _form = GlobalKey<FormState>();
  CommentVisibility _visibility = CommentVisibility.public;

  @override
  void dispose() {
    _body.dispose();
    super.dispose();
  }

  void _send() {
    if (!(_form.currentState?.validate() ?? false)) return;
    unawaited(
      context.read<QaComposerCubit>().post(
        _body.text,
        visibility: widget.issuerReply ? _visibility : null,
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    return BlocConsumer<QaComposerCubit, QaComposerState>(
      listener: (context, state) {
        if (state is QaComposerPosted) {
          Navigator.of(context).pop(QaComposePosted(state.comment));
        } else if (state is QaComposerIdle &&
            state.error?.code == 'comments_closed') {
          BafoToast.error(context, errorMessage(l10n, state.error));
          Navigator.of(context).pop(const QaComposeClosed());
        }
      },
      builder: (context, state) {
        final busy = state is QaComposerPosting;
        final error = state is QaComposerIdle ? state.error : null;
        return Form(
          key: _form,
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              BafoTextField(
                key: const Key('qa-body'),
                label: switch (widget.mode) {
                  QaComposeMode.question => l10n.qaQuestionLabel,
                  QaComposeMode.announcement => l10n.qaAnnouncementLabel,
                  QaComposeMode.reply => l10n.qaReplyLabel,
                },
                helperText: widget.mode == QaComposeMode.question
                    ? l10n.qaComposerNote
                    : null,
                controller: _body,
                required: true,
                autofocus: true,
                enabled: !busy,
                maxLines: 6,
                minLines: 3,
                maxLength: QaComposerCubit.maxLength,
                textCapitalization: TextCapitalization.sentences,
                validator: (value) => (value ?? '').trim().isEmpty
                    ? l10n.validationRequired
                    : null,
              ),
              if (widget.issuerReply) ...[
                const SizedBox(height: BafoSpacing.md),
                RadioGroup<CommentVisibility>(
                  groupValue: _visibility,
                  onChanged: (value) {
                    if (value != null && !busy) {
                      setState(() => _visibility = value);
                    }
                  },
                  child: Column(
                    children: [
                      RadioListTile<CommentVisibility>(
                        key: const Key('qa-reply-public'),
                        value: CommentVisibility.public,
                        contentPadding: EdgeInsetsDirectional.zero,
                        title: Text(l10n.qaReplyPublic),
                      ),
                      RadioListTile<CommentVisibility>(
                        key: const Key('qa-reply-private'),
                        value: CommentVisibility.private,
                        contentPadding: EdgeInsetsDirectional.zero,
                        title: Text(l10n.qaReplyPrivate),
                      ),
                    ],
                  ),
                ),
              ],
              if (error != null) ...[
                const SizedBox(height: BafoSpacing.sm),
                InfoNotice(
                  tone: StatusTone.danger,
                  icon: Icons.error_outline_rounded,
                  message: errorMessage(l10n, error),
                ),
              ],
              const SizedBox(height: BafoSpacing.lg),
              BafoButton(
                key: const Key('qa-send'),
                label: l10n.qaSend,
                icon: Icons.send_rounded,
                loading: busy,
                expand: true,
                onPressed: watchOffline(context) ? null : _send,
              ),
            ],
          ),
        );
      },
    );
  }
}

/// M64: the Q&A room closing date (owner or admin, `PUT …/qa`). Follows
/// the competition's close by default, or a specific Riyadh time up to 14
/// days after the close. Resolves to the saved settings, or null.
Future<QaSettings?> showQaSettingsSheet(
  BuildContext context, {
  required String competitionId,
  required CommentsRepository comments,
  DateTime? closesAt,
}) => showBafoBottomSheet<QaSettings>(
  context,
  title: context.l10n.qaSettingsTitle,
  builder: (_) => QaSettingsSheet(
    competitionId: competitionId,
    comments: comments,
    closesAt: closesAt,
  ),
);

class QaSettingsSheet extends StatefulWidget {
  const QaSettingsSheet({
    required this.competitionId,
    required this.comments,
    this.closesAt,
    super.key,
  });

  final String competitionId;
  final CommentsRepository comments;
  final DateTime? closesAt;

  @override
  State<QaSettingsSheet> createState() => _QaSettingsSheetState();
}

class _QaSettingsSheetState extends State<QaSettingsSheet> {
  late bool _custom = widget.closesAt != null;
  late DateTime? _date = widget.closesAt;
  bool _saving = false;
  bool _showErrors = false;
  ApiException? _error;

  Future<void> _save() async {
    setState(() => _showErrors = true);
    if (_custom && _date == null) return;
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      final saved = await widget.comments.setClosesAt(
        widget.competitionId,
        _custom ? _date : null,
      );
      if (mounted) Navigator.of(context).pop(saved);
    } on ApiException catch (error) {
      if (mounted) {
        setState(() {
          _saving = false;
          _error = error;
        });
      }
    }
  }

  String _errorText(AppLocalizations l10n, ApiException error) {
    final max = error.details['max'];
    final parsed = max is String ? DateTime.tryParse(max)?.toUtc() : null;
    if (error.code == 'qa_closes_at_invalid' && parsed != null) {
      return l10n.errorsQaClosesAtInvalid(
        BafoDateFormat.deadline(parsed, context.languageCode, l10n),
      );
    }
    return errorMessage(l10n, error);
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final error = _error;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(l10n.qaSettingsOpenUntil, style: theme.textTheme.titleSmall),
        RadioGroup<bool>(
          groupValue: _custom,
          onChanged: (value) {
            if (value != null && !_saving) setState(() => _custom = value);
          },
          child: Column(
            children: [
              RadioListTile<bool>(
                key: const Key('qa-settings-follow'),
                value: false,
                contentPadding: EdgeInsetsDirectional.zero,
                title: Text(l10n.qaSettingsFollowClose),
              ),
              RadioListTile<bool>(
                key: const Key('qa-settings-custom'),
                value: true,
                contentPadding: EdgeInsetsDirectional.zero,
                title: Text(l10n.qaSettingsCustomDate),
              ),
            ],
          ),
        ),
        if (_custom) ...[
          DateTimeField(
            key: const Key('qa-settings-date'),
            label: l10n.qaSettingsCustomDate,
            value: _date,
            required: true,
            enabled: !_saving,
            helperText: l10n.qaSettingsMaxHint,
            errorText: _showErrors && _date == null
                ? l10n.qaSettingsPickDate
                : null,
            onChanged: (value) => setState(() => _date = value),
          ),
        ],
        if (error != null) ...[
          const SizedBox(height: BafoSpacing.sm),
          InfoNotice(
            tone: StatusTone.danger,
            icon: Icons.error_outline_rounded,
            message: _errorText(l10n, error),
          ),
        ],
        const SizedBox(height: BafoSpacing.lg),
        BafoButton(
          key: const Key('qa-settings-save'),
          label: l10n.commonActionsSave,
          loading: _saving,
          expand: true,
          onPressed: watchOffline(context) ? null : _save,
        ),
      ],
    );
  }
}
