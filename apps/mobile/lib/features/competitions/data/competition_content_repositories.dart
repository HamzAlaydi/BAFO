import 'package:bafo/core/api/api_client.dart';
import 'package:bafo/core/api/json.dart';
import 'package:bafo/core/api/pagination.dart';
import 'package:bafo/features/competitions/domain/attachment.dart';
import 'package:bafo/features/competitions/domain/comment.dart';
import 'package:bafo/features/competitions/domain/issuer_models.dart';
import 'package:dio/dio.dart' show ProgressCallback;

/// Competition documents and links (API.md §1.4). Downloads go through
/// `FileDownloadService` (bearer header, temporary directory).
abstract interface class AttachmentsRepository {
  /// `GET …/attachments`: what the viewer may see (invitees get invitation
  /// documents only).
  Future<List<Attachment>> list(String competitionId);

  /// `POST …/attachments` (multipart). Mobile uploads `document` only
  /// (≤ 100 MB; pdf, doc, docx, xls, xlsx, png, jpg, jpeg, zip).
  Future<Attachment> uploadFile(
    String competitionId, {
    required String filePath,
    String? fileName,
    String? title,
    AttachmentKind kind = AttachmentKind.document,
    ProgressCallback? onSendProgress,
  });

  /// `PATCH …/attachments/{id}`.
  Future<Attachment> update(
    String competitionId,
    String attachmentId, {
    String? title,
    int? sortOrder,
  });

  /// `DELETE …/attachments/{id}` (draft or scheduled only).
  Future<void> delete(String competitionId, String attachmentId);
}

final class ApiAttachmentsRepository implements AttachmentsRepository {
  ApiAttachmentsRepository(this._api);

  final ApiClient _api;

  @override
  Future<List<Attachment>> list(String competitionId) async =>
      (await _api.get('competitions/$competitionId/attachments')).dataList
          .map(Attachment.fromJson)
          .toList();

  @override
  Future<Attachment> uploadFile(
    String competitionId, {
    required String filePath,
    String? fileName,
    String? title,
    AttachmentKind kind = AttachmentKind.document,
    ProgressCallback? onSendProgress,
  }) async {
    final response = await _api.upload(
      'competitions/$competitionId/attachments',
      filePath: filePath,
      fileName: fileName,
      fields: {'kind': kind.wire, 'title': title},
      onSendProgress: onSendProgress,
    );
    return Attachment.fromJson(response.dataMap);
  }

  @override
  Future<Attachment> update(
    String competitionId,
    String attachmentId, {
    String? title,
    int? sortOrder,
  }) async => Attachment.fromJson(
    (await _api.patch(
      'competitions/$competitionId/attachments/$attachmentId',
      body: {'title': ?title, 'sort_order': ?sortOrder},
    )).dataMap,
  );

  @override
  Future<void> delete(String competitionId, String attachmentId) =>
      _api.delete('competitions/$competitionId/attachments/$attachmentId');
}

/// `filter` of `GET …/comments` (issuer only).
enum QaFilter {
  all('all'),
  unanswered('unanswered');

  const QaFilter(this.wire);

  final String wire;
}

/// The Q&A room (FEEDBACK_R1.md §9.2). Readable after publish by the
/// issuer, participants and invitees (sent or viewed); posting needs the
/// room open (`now < qa.effective_closes_at`), otherwise 409
/// `comments_closed` (`details.closes_at`).
abstract interface class CommentsRepository {
  /// `GET …/comments`: top-level comments newest first, paginated, with
  /// `meta.qa`. [filter] is the issuer's «بلا إجابة / الكل».
  Future<CommentsPage> list(
    String competitionId, {
    int page = 1,
    int perPage = PageMeta.defaultPerPage,
    QaFilter? filter,
  });

  /// `POST …/comments` (1–2000 characters). [visibility] is for issuer
  /// replies only (`public` publishes the whole thread without the asker's
  /// name); participants and invitees never send it.
  Future<Comment> post(
    String competitionId, {
    required String body,
    String? parentId,
    CommentVisibility? visibility,
  });

  /// `PATCH …/comments/{comment}` `{visibility}`: the issuer publishes a
  /// private question (or makes it private again).
  Future<Comment> setVisibility(
    String competitionId,
    String commentId,
    CommentVisibility visibility,
  );

  /// `PUT …/qa` `{closes_at}` (`competitions.manage_all`): null follows the
  /// close. 422 `qa_closes_at_invalid` (`details.max`).
  Future<QaSettings> setClosesAt(String competitionId, DateTime? closesAt);
}

final class ApiCommentsRepository implements CommentsRepository {
  ApiCommentsRepository(this._api);

  final ApiClient _api;

  @override
  Future<CommentsPage> list(
    String competitionId, {
    int page = 1,
    int perPage = PageMeta.defaultPerPage,
    QaFilter? filter,
  }) async {
    final response = await _api.get(
      'competitions/$competitionId/comments',
      query: {
        ...pageQuery(page, perPage),
        if (filter != null) 'filter': filter.wire,
      },
    );
    final qa = response.meta['qa'];
    return CommentsPage(
      page: Paged.fromResponse(response, Comment.fromJson),
      qa: qa is Json ? QaMeta.fromJson(qa) : null,
    );
  }

  @override
  Future<Comment> post(
    String competitionId, {
    required String body,
    String? parentId,
    CommentVisibility? visibility,
  }) async => Comment.fromJson(
    (await _api.post(
      'competitions/$competitionId/comments',
      body: {
        'body': body,
        'parent_id': parentId,
        if (visibility != null && visibility != CommentVisibility.unknown)
          'visibility': visibility.wire,
      },
    )).dataMap,
  );

  @override
  Future<Comment> setVisibility(
    String competitionId,
    String commentId,
    CommentVisibility visibility,
  ) async => Comment.fromJson(
    (await _api.patch(
      'competitions/$competitionId/comments/$commentId',
      body: {'visibility': visibility.wire},
    )).dataMap,
  );

  @override
  Future<QaSettings> setClosesAt(
    String competitionId,
    DateTime? closesAt,
  ) async => QaSettings.fromJson(
    (await _api.put(
      'competitions/$competitionId/qa',
      body: {'closes_at': closesAt == null ? null : toApiTime(closesAt)},
    )).dataMap,
  );
}

/// The issuer's supplier book (invite picker, FEEDBACK_R1.md §10). Mobile
/// reads it only; suppliers and tags are managed on the web.
abstract interface class VendorsRepository {
  /// `GET /vendors?q=&tag_id=&category_id=` (needs `competitions.create`).
  /// [tagIds] and [categoryIds] match any of the given ids.
  Future<Paged<Vendor>> search({
    String? query,
    Set<String> tagIds = const {},
    Set<String> categoryIds = const {},
    int page = 1,
    int perPage = PageMeta.defaultPerPage,
  });

  /// `GET /vendor-tags`, sorted by name (≤ 200).
  Future<List<VendorTag>> tags();
}

final class ApiVendorsRepository implements VendorsRepository {
  ApiVendorsRepository(this._api);

  final ApiClient _api;

  @override
  Future<Paged<Vendor>> search({
    String? query,
    Set<String> tagIds = const {},
    Set<String> categoryIds = const {},
    int page = 1,
    int perPage = PageMeta.defaultPerPage,
  }) async {
    final search = query?.trim();
    return Paged.fromResponse(
      await _api.get(
        'vendors',
        query: {
          if (search != null && search.isNotEmpty) 'q': search,
          if (tagIds.isNotEmpty) 'tag_id': tagIds.join(','),
          if (categoryIds.isNotEmpty) 'category_id': categoryIds.join(','),
          'status': 'active',
          ...pageQuery(page, perPage),
        },
      ),
      Vendor.fromJson,
    );
  }

  @override
  Future<List<VendorTag>> tags() async =>
      (await _api.get('vendor-tags')).dataList.map(VendorTag.fromJson).toList();
}
