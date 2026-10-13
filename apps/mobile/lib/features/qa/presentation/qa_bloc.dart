import 'dart:async';

import 'package:bafo/core/api/api_exception.dart';
import 'package:bafo/core/api/json.dart';
import 'package:bafo/core/realtime/competition_channel_hub.dart';
import 'package:bafo/features/competitions/data/competition_content_repositories.dart';
import 'package:bafo/features/competitions/data/competitions_repository.dart';
import 'package:bafo/features/competitions/domain/comment.dart';
import 'package:bafo/features/competitions/domain/competition.dart';
import 'package:equatable/equatable.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

sealed class QaState extends Equatable {
  const QaState();

  @override
  List<Object?> get props => [];
}

final class QaInitial extends QaState {
  const QaInitial();
}

final class QaLoading extends QaState {
  const QaLoading();
}

/// 404: never reveals the competition.
final class QaNotFound extends QaState {
  const QaNotFound();
}

final class QaFailure extends QaState {
  const QaFailure(this.error);

  final ApiException error;

  @override
  List<Object?> get props => [error];
}

final class QaLoaded extends QaState {
  const QaLoaded({
    required this.competition,
    required this.threads,
    required this.page,
    required this.hasMore,
    this.loadingMore = false,
    this.loadMoreError,
    this.unseen = 0,
    this.highlighted = const {},
    this.refreshing = false,
    this.qa,
    this.filter = QaFilter.all,
    this.publishing = const {},
    this.actionError,
  });

  final Competition competition;

  /// `meta.qa` of the last page (FEEDBACK_R1.md §9.2); null from a server
  /// that does not send it.
  final QaMeta? qa;

  /// The issuer's «الكل / بلا إجابة» filter.
  final QaFilter filter;

  /// Threads whose visibility change is in flight.
  final Set<String> publishing;

  /// The last failed thread action (publish).
  final ApiException? actionError;

  /// Top-level comments newest first, each with its replies oldest first.
  final List<Comment> threads;
  final int page;
  final bool hasMore;
  final bool loadingMore;
  final ApiException? loadMoreError;

  /// Comments received while the reader was scrolled away («{n} رسائل
  /// جديدة»).
  final int unseen;

  /// Ids received live, briefly highlighted.
  final Set<String> highlighted;
  final bool refreshing;

  /// Posting is allowed by the server: the room is open (`meta.qa.can_post`)
  /// and the viewer may post (`permissions.can_comment`, invitees included);
  /// otherwise the page is read-only.
  bool get canComment => qa?.canPost ?? competition.permissions.canComment;

  /// The room's window: open until [closesAt] (null: unknown).
  bool get roomOpen => qa?.open ?? competition.qa?.open ?? canComment;

  DateTime? get closesAt =>
      qa?.effectiveClosesAt ?? competition.qa?.effectiveClosesAt;

  /// The composer's top-level action: a participant or invitee asks, the
  /// issuer announces.
  bool get isIssuer => competition.isIssuerView;

  /// The owner or admin sets the closing date (M64).
  bool get canManageQa => competition.permissions.canManageQa;

  int get unansweredCount =>
      qa?.unansweredCount ?? competition.counts?.unansweredQuestions ?? 0;

  /// Reply buttons: the issuer on every thread; a participant or invitee
  /// only under its own organisation's questions (FEEDBACK_R1.md §9.1).
  bool canReplyTo(Comment thread) =>
      canComment &&
      thread.parentId == null &&
      (isIssuer || thread.author.kind == CommentAuthorKind.me);

  /// The issuer publishes a private question (with its answers) to all.
  bool canPublish(Comment thread) =>
      isIssuer && thread.isQuestion && thread.isPrivate;

  QaLoaded copyWith({
    Competition? competition,
    List<Comment>? threads,
    int? page,
    bool? hasMore,
    bool? loadingMore,
    ApiException? loadMoreError,
    bool clearLoadMoreError = false,
    int? unseen,
    Set<String>? highlighted,
    bool? refreshing,
    QaMeta? Function()? qa,
    QaFilter? filter,
    Set<String>? publishing,
    ApiException? Function()? actionError,
  }) => QaLoaded(
    competition: competition ?? this.competition,
    threads: threads ?? this.threads,
    page: page ?? this.page,
    hasMore: hasMore ?? this.hasMore,
    loadingMore: loadingMore ?? this.loadingMore,
    loadMoreError: clearLoadMoreError
        ? null
        : (loadMoreError ?? this.loadMoreError),
    unseen: unseen ?? this.unseen,
    highlighted: highlighted ?? this.highlighted,
    refreshing: refreshing ?? this.refreshing,
    qa: qa == null ? this.qa : qa(),
    filter: filter ?? this.filter,
    publishing: publishing ?? this.publishing,
    actionError: actionError == null ? this.actionError : actionError(),
  );

  @override
  List<Object?> get props => [
    competition,
    threads,
    page,
    hasMore,
    loadingMore,
    loadMoreError,
    unseen,
    highlighted,
    refreshing,
    qa,
    filter,
    publishing,
    actionError,
  ];
}

sealed class QaEvent {
  const QaEvent();
}

final class QaStarted extends QaEvent {
  const QaStarted();
}

final class QaNextPageRequested extends QaEvent {
  const QaNextPageRequested();
}

final class QaRefreshed extends QaEvent {
  const QaRefreshed();
}

/// A comment the viewer posted (from the ask/reply sheet).
final class QaCommentPosted extends QaEvent {
  const QaCommentPosted(this.comment);

  final Comment comment;
}

/// `comment.created` on the viewer's channel.
final class QaCommentReceived extends QaEvent {
  const QaCommentReceived(this.comment, {this.readerAway = false});

  final Comment comment;

  /// The reader is scrolled away from the top: count it as unseen.
  final bool readerAway;
}

/// The reader scrolled back to the newest comments.
final class QaUnseenCleared extends QaEvent {
  const QaUnseenCleared();
}

/// The issuer's «الكل / بلا إجابة» filter.
final class QaFilterChanged extends QaEvent {
  const QaFilterChanged(this.filter);

  final QaFilter filter;
}

/// The issuer publishes a private thread to everyone (`PATCH`).
final class QaThreadPublished extends QaEvent {
  const QaThreadPublished(this.threadId);

  final String threadId;
}

/// M64 saved a new closing date (`PUT …/qa`).
final class QaSettingsSaved extends QaEvent {
  const QaSettingsSaved(this.settings);

  final QaSettings settings;
}

final class _ChannelComment extends QaEvent {
  const _ChannelComment(this.json);

  final Json json;
}

/// M31: the competition's Q&A room (FEEDBACK_R1.md §9) for the issuer,
/// participants and invitees.
///
/// Comments come from `GET …/comments` (paginated by top-level comment) and
/// `comment.created`; both are de-duplicated by id, and a reply goes under
/// its `parent_id` (SCREENS.md S4). Authors are rendered exactly as the
/// server projects them (other participants as «أحد المتنافسين»).
/// `qa.changed` (a thread became public or private) refetches. Invitees
/// have no competition channel: a `comment.created` notification on the
/// user channel ([notifications]) refetches instead.
class QaBloc extends Bloc<QaEvent, QaState> {
  QaBloc({
    required this._competitions,
    required this._comments,
    required this._hub,
    required this.competitionId,
    this.organizationId,
    this.isReaderAway,
    this._notifications,
  }) : super(const QaInitial()) {
    on<QaStarted>(_onStarted);
    on<QaNextPageRequested>(_onNextPage);
    on<QaRefreshed>(_onRefreshed);
    on<QaCommentPosted>((event, emit) => _insert(event.comment, emit));
    on<QaCommentReceived>(
      (event, emit) =>
          _insert(event.comment, emit, live: true, away: event.readerAway),
    );
    on<QaUnseenCleared>(_onUnseenCleared);
    on<_ChannelComment>(_onChannelComment);
    on<QaFilterChanged>(_onFilterChanged);
    on<QaThreadPublished>(_onThreadPublished);
    on<QaSettingsSaved>(_onSettingsSaved);
  }

  final CompetitionsRepository _competitions;
  final CommentsRepository _comments;
  final CompetitionChannelHub _hub;
  final String competitionId;
  final String? organizationId;

  /// Asked when a live comment arrives: is the reader away from the top?
  final bool Function()? isReaderAway;

  /// `notification.created` payloads of the user channel (invitees).
  final Stream<Map<String, dynamic>>? _notifications;

  CompetitionChannel? _channel;
  final List<StreamSubscription<Object?>> _subscriptions = [];

  Future<void> _onStarted(QaStarted event, Emitter<QaState> emit) async {
    emit(const QaLoading());
    try {
      final (competition, page) = await _loadFirstPage(QaFilter.all);
      _follow(competition);
      emit(
        QaLoaded(
          competition: competition,
          threads: _dedupe(page.items),
          page: page.meta.currentPage,
          hasMore: page.hasMore,
          qa: page.qa,
        ),
      );
    } on ApiException catch (error) {
      emit(
        error.statusCode == 404 || error.code == 'not_found'
            ? const QaNotFound()
            : QaFailure(error),
      );
    }
  }

  /// The competition (role, `can_comment`) and the first page, in parallel.
  Future<(Competition, CommentsPage)> _loadFirstPage(QaFilter filter) async {
    final page = filter == QaFilter.all
        ? _comments.list(competitionId)
        : _comments.list(competitionId, filter: filter);
    try {
      final competition = await _competitions.show(competitionId);
      return (competition, await page);
    } on Object {
      // Both failed or the first did: the other error is not unhandled.
      page.ignore();
      rethrow;
    }
  }

  void _follow(Competition competition) {
    if (_channel != null) return;
    if (competition.isInviteeView) {
      final notifications = _notifications;
      if (notifications != null) {
        _subscriptions.add(
          notifications
              .where(_concernsThisQa)
              .listen((_) => add(const QaRefreshed())),
        );
      }
    }
    final channel = _hub.acquire(
      competitionId: competitionId,
      role: competition.viewerRole,
      organizationId: organizationId,
    );
    _channel = channel;
    _subscriptions
      ..add(
        channel.commentsCreated.listen((json) => add(_ChannelComment(json))),
      )
      ..add(channel.resyncRequests.listen((_) => add(const QaRefreshed())))
      ..add(channel.qaChanges.listen((_) => add(const QaRefreshed())))
      ..add(
        // The status may have changed (e.g. comments closed at the close).
        channel.competitionUpdates.listen((_) => add(const QaRefreshed())),
      );
  }

  /// A `comment.created` notification about this competition.
  bool _concernsThisQa(Map<String, dynamic> notification) {
    if (notification['type'] != 'comment.created') return false;
    final subject = notification['subject'];
    final route = notification['route'];
    final params = notification['params'];
    final ids = [
      if (subject is Map) subject['id'],
      if (params is Map) params['competition_id'],
    ];
    if (ids.contains(competitionId)) return true;
    if (route is String && route.contains(competitionId)) return true;
    // Without a subject the notification may still be ours: refetch.
    return ids.every((id) => id == null) && route == null;
  }

  void _onChannelComment(_ChannelComment event, Emitter<QaState> emit) {
    final Comment comment;
    try {
      comment = Comment.fromJson(event.json);
    } on FormatException {
      return;
    }
    _insert(comment, emit, live: true, away: isReaderAway?.call() ?? false);
  }

  Future<void> _onNextPage(
    QaNextPageRequested event,
    Emitter<QaState> emit,
  ) async {
    final current = state;
    if (current is! QaLoaded || !current.hasMore || current.loadingMore) return;
    emit(current.copyWith(loadingMore: true, clearLoadMoreError: true));
    try {
      final next = current.filter == QaFilter.all
          ? await _comments.list(competitionId, page: current.page + 1)
          : await _comments.list(
              competitionId,
              page: current.page + 1,
              filter: current.filter,
            );
      final latest = state;
      if (latest is! QaLoaded) return;
      emit(
        latest.copyWith(
          threads: _dedupe([...latest.threads, ...next.items]),
          page: next.meta.currentPage,
          hasMore: next.hasMore,
          loadingMore: false,
          qa: next.qa == null ? null : () => next.qa,
        ),
      );
    } on ApiException catch (error) {
      final latest = state;
      if (latest is QaLoaded) {
        emit(latest.copyWith(loadingMore: false, loadMoreError: error));
      }
    }
  }

  /// Reloads the first page and the competition (status, `can_comment`),
  /// keeping what is on screen until the answer arrives.
  Future<void> _onRefreshed(QaRefreshed event, Emitter<QaState> emit) async {
    final current = state;
    if (current is! QaLoaded) {
      if (current is QaFailure) add(const QaStarted());
      return;
    }
    emit(current.copyWith(refreshing: true));
    try {
      final (competition, page) = await _loadFirstPage(current.filter);
      final latest = state;
      if (latest is! QaLoaded) return;
      emit(
        latest.copyWith(
          competition: competition,
          threads: _dedupe(page.items),
          page: page.meta.currentPage,
          hasMore: page.hasMore,
          refreshing: false,
          unseen: 0,
          clearLoadMoreError: true,
          qa: () => page.qa ?? latest.qa,
        ),
      );
    } on ApiException {
      final latest = state;
      if (latest is QaLoaded) emit(latest.copyWith(refreshing: false));
    }
  }

  Future<void> _onFilterChanged(
    QaFilterChanged event,
    Emitter<QaState> emit,
  ) async {
    final current = state;
    if (current is! QaLoaded || current.filter == event.filter) return;
    emit(current.copyWith(filter: event.filter, refreshing: true));
    try {
      final page = event.filter == QaFilter.all
          ? await _comments.list(competitionId)
          : await _comments.list(competitionId, filter: event.filter);
      final latest = state;
      if (latest is! QaLoaded || latest.filter != event.filter) return;
      emit(
        latest.copyWith(
          threads: _dedupe(page.items),
          page: page.meta.currentPage,
          hasMore: page.hasMore,
          refreshing: false,
          clearLoadMoreError: true,
          qa: () => page.qa ?? latest.qa,
        ),
      );
    } on ApiException catch (error) {
      final latest = state;
      if (latest is QaLoaded) {
        emit(latest.copyWith(refreshing: false, actionError: () => error));
      }
    }
  }

  /// `PATCH …/comments/{id}` `{visibility: public}`; the thread updates
  /// from the answer (no optimistic change, CD9).
  Future<void> _onThreadPublished(
    QaThreadPublished event,
    Emitter<QaState> emit,
  ) async {
    final current = state;
    if (current is! QaLoaded || current.publishing.contains(event.threadId)) {
      return;
    }
    emit(
      current.copyWith(
        publishing: {...current.publishing, event.threadId},
        actionError: () => null,
      ),
    );
    try {
      final updated = await _comments.setVisibility(
        competitionId,
        event.threadId,
        CommentVisibility.public,
      );
      final latest = state;
      if (latest is! QaLoaded) return;
      emit(
        latest.copyWith(
          threads: [
            for (final thread in latest.threads)
              if (thread.id == updated.id)
                updated.copyWith(
                  replies: updated.replies.isEmpty
                      ? [
                          for (final reply in thread.replies)
                            reply.copyWith(visibility: updated.visibility),
                        ]
                      : updated.replies,
                )
              else
                thread,
          ],
          publishing: {...latest.publishing}..remove(event.threadId),
        ),
      );
    } on ApiException catch (error) {
      final latest = state;
      if (latest is QaLoaded) {
        emit(
          latest.copyWith(
            publishing: {...latest.publishing}..remove(event.threadId),
            actionError: () => error,
          ),
        );
      }
    }
  }

  void _onSettingsSaved(QaSettingsSaved event, Emitter<QaState> emit) {
    final current = state;
    if (current is! QaLoaded) return;
    final previous = current.qa;
    emit(
      current.copyWith(
        qa: () => QaMeta(
          closesAt: event.settings.closesAt,
          effectiveClosesAt: event.settings.effectiveClosesAt,
          open: event.settings.open,
          canPost: event.settings.open && (previous?.canPost ?? true),
          unansweredCount: previous?.unansweredCount ?? 0,
        ),
      ),
    );
    add(const QaRefreshed());
  }

  void _onUnseenCleared(QaUnseenCleared event, Emitter<QaState> emit) {
    final current = state;
    if (current is QaLoaded && current.unseen > 0) {
      emit(current.copyWith(unseen: 0));
    }
  }

  /// Inserts [comment] once: a top-level comment first (newest first), a
  /// reply at the end of its thread (oldest first). A reply whose thread is
  /// not loaded yet is left for the page that holds it.
  void _insert(
    Comment comment,
    Emitter<QaState> emit, {
    bool live = false,
    bool away = false,
  }) {
    final current = state;
    if (current is! QaLoaded) return;
    if (_contains(current.threads, comment.id)) return;
    final parentId = comment.parentId;
    final List<Comment> threads;
    if (parentId == null) {
      threads = [comment, ...current.threads];
    } else {
      final index = current.threads.indexWhere((t) => t.id == parentId);
      if (index < 0) return;
      final parent = current.threads[index];
      threads = [...current.threads]
        ..[index] = parent.withReplies([...parent.replies, comment]);
    }
    emit(
      current.copyWith(
        threads: threads,
        unseen: live && away ? current.unseen + 1 : current.unseen,
        highlighted: live
            ? {...current.highlighted, comment.id}
            : current.highlighted,
      ),
    );
  }

  static bool _contains(List<Comment> threads, String id) => threads.any(
    (thread) => thread.id == id || thread.replies.any((r) => r.id == id),
  );

  /// Pages can overlap when new top-level comments shift the pagination.
  static List<Comment> _dedupe(List<Comment> threads) {
    final seen = <String>{};
    return [
      for (final thread in threads)
        if (seen.add(thread.id)) thread,
    ];
  }

  @override
  Future<void> close() async {
    for (final subscription in _subscriptions) {
      await subscription.cancel();
    }
    await _channel?.release();
    return super.close();
  }
}

sealed class QaComposerState extends Equatable {
  const QaComposerState();

  @override
  List<Object?> get props => [];
}

final class QaComposerIdle extends QaComposerState {
  const QaComposerIdle({this.error});

  final ApiException? error;

  @override
  List<Object?> get props => [error];
}

final class QaComposerPosting extends QaComposerState {
  const QaComposerPosting();
}

final class QaComposerPosted extends QaComposerState {
  const QaComposerPosted(this.comment);

  final Comment comment;

  @override
  List<Object?> get props => [comment];
}

/// M32: posts a question, an announcement or a reply (1–2000 characters).
class QaComposerCubit extends Cubit<QaComposerState> {
  QaComposerCubit({
    required this._comments,
    required this.competitionId,
    this.parentId,
  }) : super(const QaComposerIdle());

  /// The issuer's reply visibility (FEEDBACK_R1.md §9.1); null for
  /// participants, invitees and top-level posts.

  /// Server limit on `body` (API.md §1.4).
  static const int maxLength = 2000;

  final CommentsRepository _comments;
  final String competitionId;

  /// The thread replied to; null for a top-level question or announcement.
  final String? parentId;

  Future<void> post(String body, {CommentVisibility? visibility}) async {
    final text = body.trim();
    if (text.isEmpty || text.length > maxLength) return;
    if (state is QaComposerPosting) return;
    emit(const QaComposerPosting());
    try {
      final comment = await _comments.post(
        competitionId,
        body: text,
        parentId: parentId,
        visibility: visibility,
      );
      if (!isClosed) emit(QaComposerPosted(comment));
    } on ApiException catch (error) {
      if (!isClosed) emit(QaComposerIdle(error: error));
    }
  }
}
