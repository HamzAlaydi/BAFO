import 'package:bafo/core/api/json.dart';
import 'package:bafo/core/api/pagination.dart';
import 'package:equatable/equatable.dart';

enum CommentAuthorKind implements WireEnum {
  issuer('issuer'),
  participant('participant'),

  /// An invitee who has not joined (issuer view only, FEEDBACK_R1.md §9.1).
  invitee('invitee'),

  /// The viewer's own organisation (render «أنتم» / "You").
  me('me'),
  unknown('unknown');

  const CommentAuthorKind(this.wire);

  @override
  final String wire;

  static CommentAuthorKind parse(Object? raw) => parseWire(values, raw, unknown);
}

/// `comments.visibility` (FEEDBACK_R1.md §9.1): a question is private (the
/// issuer and the asker's organisation) until the issuer answers it
/// publicly. Announcements are always public.
enum CommentVisibility implements WireEnum {
  public('public'),
  private('private'),
  unknown('unknown');

  const CommentVisibility(this.wire);

  @override
  final String wire;

  static CommentVisibility parse(Object? raw) =>
      parseWire(values, raw, public);
}

/// The `author` projection (FEEDBACK_R1.md §9.1): the issuer sees aliases
/// and names; other participants see only «أحد المتنافسين» (no alias, no
/// name); the viewer's own organisation is `me`.
final class CommentAuthor extends Equatable {
  const CommentAuthor({required this.kind, this.aliasNo, this.organizationName});

  factory CommentAuthor.fromJson(Json json) => CommentAuthor(
    kind: CommentAuthorKind.parse(json['kind']),
    aliasNo: json.intOrNull('alias_no'),
    organizationName: json.strOrNull('organization_name'),
  );

  final CommentAuthorKind kind;
  final int? aliasNo;
  final String? organizationName;

  @override
  List<Object?> get props => [kind, aliasNo, organizationName];
}

/// A Q&A question, announcement or reply.
final class Comment extends Equatable {
  const Comment({
    required this.id,
    required this.body,
    required this.author,
    required this.createdAt,
    this.parentId,
    this.replies = const [],
    this.visibility = CommentVisibility.public,
    this.answeredAt,
  });

  factory Comment.fromJson(Json json) => Comment(
    id: json.str('id'),
    parentId: json.strOrNull('parent_id'),
    body: json.str('body'),
    author: CommentAuthor.fromJson(json.obj('author')),
    createdAt: json.date('created_at'),
    replies: json.list('replies', Comment.fromJson),
    visibility: CommentVisibility.parse(json['visibility']),
    answeredAt: json.dateOrNull('answered_at'),
  );

  final String id;

  /// Null for top-level comments.
  final String? parentId;
  final String body;
  final CommentAuthor author;
  final DateTime createdAt;

  /// Oldest first.
  final List<Comment> replies;

  /// Replies inherit the thread's visibility. Absent (older servers):
  /// public, as every comment was before.
  final CommentVisibility visibility;

  /// The first issuer reply to a question (top-level only).
  final DateTime? answeredAt;

  bool get isPrivate => visibility == CommentVisibility.private;

  /// A participant's or invitee's question (not an issuer announcement).
  bool get isQuestion =>
      parentId == null && author.kind != CommentAuthorKind.issuer;

  /// A question still waiting for the issuer.
  bool get isUnanswered => isQuestion && answeredAt == null;

  Comment withReplies(List<Comment> replies) => copyWith(replies: replies);

  Comment copyWith({
    List<Comment>? replies,
    CommentVisibility? visibility,
    DateTime? Function()? answeredAt,
  }) => Comment(
    id: id,
    parentId: parentId,
    body: body,
    author: author,
    createdAt: createdAt,
    replies: replies ?? this.replies,
    visibility: visibility ?? this.visibility,
    answeredAt: answeredAt == null ? this.answeredAt : answeredAt(),
  );

  @override
  List<Object?> get props => [
    id,
    parentId,
    body,
    author,
    createdAt,
    replies,
    visibility,
    answeredAt,
  ];
}

/// `meta.qa` of `GET …/comments` (FEEDBACK_R1.md §9.2).
final class QaMeta extends Equatable {
  const QaMeta({
    this.closesAt,
    this.effectiveClosesAt,
    this.open = true,
    this.canPost = false,
    this.unansweredCount = 0,
  });

  factory QaMeta.fromJson(Json json) => QaMeta(
    closesAt: json.dateOrNull('closes_at'),
    effectiveClosesAt: json.dateOrNull('effective_closes_at'),
    open: json.flag('open', fallback: true),
    canPost: json.flag('can_post'),
    unansweredCount: json.intOrNull('unanswered_count') ?? 0,
  );

  /// Null: the room follows the competition's effective close.
  final DateTime? closesAt;
  final DateTime? effectiveClosesAt;
  final bool open;
  final bool canPost;

  /// Issuer only.
  final int unansweredCount;

  @override
  List<Object?> get props => [
    closesAt,
    effectiveClosesAt,
    open,
    canPost,
    unansweredCount,
  ];
}

/// One page of `GET …/comments` with its `meta.qa` (null from a server
/// that does not send it yet).
final class CommentsPage extends Equatable {
  const CommentsPage({required this.page, this.qa});

  final Paged<Comment> page;
  final QaMeta? qa;

  List<Comment> get items => page.items;
  PageMeta get meta => page.meta;
  bool get hasMore => page.hasMore;

  @override
  List<Object?> get props => [page, qa];
}

/// The answer of `PUT …/qa`.
final class QaSettings extends Equatable {
  const QaSettings({this.closesAt, this.effectiveClosesAt, this.open = false});

  factory QaSettings.fromJson(Json json) => QaSettings(
    closesAt: json.dateOrNull('closes_at'),
    effectiveClosesAt: json.dateOrNull('effective_closes_at'),
    open: json.flag('open'),
  );

  final DateTime? closesAt;
  final DateTime? effectiveClosesAt;
  final bool open;

  @override
  List<Object?> get props => [closesAt, effectiveClosesAt, open];
}
