<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Http\Controllers;

use App\Modules\Assistant\Actions\AnswerAssistantMessage;
use App\Modules\Assistant\Http\Requests\AssistantMessageRequest;
use App\Modules\Assistant\Services\AssistantContext;
use App\Modules\Assistant\Services\AssistantManager;
use App\Modules\Assistant\Services\AssistantUnavailable;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AccountGate;
use App\Support\Auth\Actor;
use App\Support\Auth\CurrentActor;
use App\Support\Http\Controllers\ApiController;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * `POST /assistant/messages` (guest-tolerant): «مساعد بافو», the in-product help assistant.
 *
 * The bearer token is read softly: a valid token of an active account gives the customer mode
 * (read-only tools over their own organization); no token, a stale token or a blocked account
 * gives the visitor mode. It never answers 401, so a stale token on a public page does not sign
 * the browser out. Answers `{reply, mode}`; 503 `assistant_unavailable` when the model cannot
 * answer or all `max_in_flight` answer slots are busy.
 */
final class AssistantController extends ApiController
{
    public function store(AssistantMessageRequest $request, AssistantManager $assistant, AnswerAssistantMessage $answer, AccountGate $gate): JsonResponse
    {
        if (! $assistant->enabled()) {
            throw (new AssistantUnavailable('disabled'))->toApiException();
        }

        $context = $this->context($request, $gate);
        $slot = $this->takeSlot();

        if ($slot === null) {
            Log::notice('assistant.busy');

            throw (new AssistantUnavailable('busy'))->toApiException();
        }

        try {
            $reply = $answer->handle($context, $request->message(), $request->history());
        } catch (AssistantUnavailable $e) {
            throw $e->toApiException();
        } finally {
            $slot->release();
        }

        // `mode` tells the chat which greeting and suggestions fit (the server decides, not the token cookie).
        return $this->ok(['reply' => $reply, 'mode' => $context->signedIn() ? 'customer' : 'visitor']);
    }

    /**
     * One of `max_in_flight` answer slots across the API (cache locks, Redis in production), or
     * null when all are taken. A slot outlives a crashed request by at most its TTL.
     */
    private function takeSlot(): ?Lock
    {
        $slots = max(1, (int) config('bafo.assistant.max_in_flight', 4));
        $ttl = (int) ceil((float) config('bafo.assistant.deadline_seconds', 45)) + 30;

        foreach (range(1, $slots) as $index) {
            $lock = Cache::lock('assistant:in-flight:'.$index, $ttl);

            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }

    private function context(AssistantMessageRequest $request, AccountGate $gate): AssistantContext
    {
        $locale = app()->getLocale() === 'en' ? 'en' : 'ar';
        $user = $request->user('sanctum');

        if ($user instanceof User && $gate->blockerFor($user) === null) {
            $user->loadMissing('membership.organization');
            $organization = $user->membership?->organization;

            if ($organization !== null) {
                // The presenters and policies the tools reuse read the current actor.
                CurrentActor::set(Actor::forUser($user, $request));

                return new AssistantContext($user, $organization, $locale, $request->page());
            }
        }

        return new AssistantContext(null, null, $locale, $request->page());
    }
}
