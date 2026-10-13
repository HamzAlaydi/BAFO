<?php

declare(strict_types=1);

namespace App\Modules\Competitions\Http\Controllers\AppV1;

use App\Modules\Competitions\Actions\ChangeCommentVisibility;
use App\Modules\Competitions\Actions\PostComment;
use App\Modules\Competitions\Actions\UpdateQaSettings;
use App\Modules\Competitions\Data\Viewer;
use App\Modules\Competitions\Http\Controllers\Concerns\ActsForCaller;
use App\Modules\Competitions\Http\Requests\StoreCommentRequest;
use App\Modules\Competitions\Http\Requests\UpdateCommentVisibilityRequest;
use App\Modules\Competitions\Http\Requests\UpdateQaRequest;
use App\Modules\Competitions\Http\Resources\CommentResource;
use App\Modules\Competitions\Models\Comment;
use App\Modules\Competitions\Models\Competition;
use App\Modules\Competitions\Services\QaRoom;
use App\Modules\Competitions\Services\ViewerResolver;
use App\Support\Http\ApiResponse;
use App\Support\Http\Controllers\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The Q&A room of a competition (API.md §1.4, FEEDBACK_R1 §9): the issuer's members,
 * participants and invitees whose invitation is sent or viewed, after publish. Top-level comments
 * newest first, paginated; replies oldest first. Each viewer sees the public threads and its own
 * organization's private ones; the issuer sees everything.
 *
 *   GET   …/comments               ?filter=unanswered|all (issuer), meta.qa
 *   POST  …/comments               question, reply, announcement
 *   PATCH …/comments/{comment}     issuer: publish or hide a question thread
 *   PUT   …/qa                     owner/admin: the Q&A closing date
 */
final class CompetitionCommentController extends ApiController
{
    use ActsForCaller;

    public function __construct(
        private readonly ViewerResolver $viewers,
        private readonly QaRoom $room,
    ) {}

    public function index(Request $request, Competition $competition): JsonResponse
    {
        $this->authorize('discuss', $competition);

        $viewer = $this->viewers->for($competition, $this->actor());
        $meta = ['qa' => $this->room->meta($competition, $viewer)];

        if ($competition->isDraft()) {
            return ApiResponse::ok([], [...$meta, 'pagination' => ['type' => 'page', 'current_page' => 1, 'per_page' => 20, 'has_more' => false, 'total' => 0, 'last_page' => 1]]);
        }

        $perPage = min(100, max(1, (int) ($request->integer('per_page') ?: 20)));
        $unanswered = $viewer->isIssuer() && $request->query('filter') === 'unanswered';

        $query = Comment::query()
            ->with(['authorOrganization', 'authorParticipant', 'replies' => static fn ($q) => $q
                ->with(['authorOrganization', 'authorParticipant'])
                ->orderBy('created_at')->orderBy('id')])
            ->where('competition_id', $competition->id)
            ->whereNull('parent_id')
            ->when($unanswered, static fn ($q) => $q->where('is_issuer', false)->whereNull('answered_at'))
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $page = $this->room->visibleThreads($query, $viewer)->paginate($perPage);

        $data = collect($page->items())
            ->map(fn (Comment $comment): array => $this->resource($comment, $viewer)->resolve($request))
            ->values()->all();

        return ApiResponse::ok($data, [...$meta, 'pagination' => ApiResponse::pagination($page)]);
    }

    public function store(StoreCommentRequest $request, Competition $competition, PostComment $post): JsonResponse
    {
        $this->authorize('discuss', $competition);

        $viewer = $this->viewers->for($competition, $this->actor());
        $parent = null;

        if ($request->filled('parent_id')) {
            $parent = Comment::query()
                ->where('competition_id', $competition->id)
                ->whereNull('parent_id')
                ->where('public_id', strtolower($request->string('parent_id')->toString()))
                ->first();

            if ($parent === null || ! $this->room->threadVisibleTo($parent, $viewer)) {
                $message = __('competitions.validation.parent_comment');

                throw ValidationException::withMessages(['parent_id' => [is_string($message) ? $message : 'parent_id']]);
            }
        }

        $comment = $post->handle($competition, $viewer, $request->string('body')->toString(), $parent, $this->actor(), $request->visibility());
        $comment->load(['authorOrganization', 'authorParticipant', 'parent']);

        return $this->created($this->resource($comment, $viewer)->resolve($request));
    }

    public function update(UpdateCommentVisibilityRequest $request, Competition $competition, Comment $comment, ChangeCommentVisibility $change): JsonResponse
    {
        $this->authorize('manage', $competition);

        $viewer = $this->viewers->for($competition, $this->actor());
        $thread = $change->handle($comment, $request->visibility(), $this->actor());
        $thread->load(['authorOrganization', 'authorParticipant', 'replies' => static fn ($q) => $q
            ->with(['authorOrganization', 'authorParticipant'])
            ->orderBy('created_at')->orderBy('id')]);

        return $this->ok($this->resource($thread, $viewer)->resolve($request));
    }

    public function qa(UpdateQaRequest $request, Competition $competition, UpdateQaSettings $update): JsonResponse
    {
        $this->authorize('manageQa', $competition);

        $updated = $update->handle($competition, $request->closesAt(), $this->actor());

        return $this->ok($this->room->block($updated));
    }

    private function resource(Comment $comment, Viewer $viewer): CommentResource
    {
        return new CommentResource($comment, $viewer->organizationId, $viewer->isIssuer());
    }
}
