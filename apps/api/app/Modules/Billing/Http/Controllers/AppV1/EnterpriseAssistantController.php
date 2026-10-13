<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers\AppV1;

use App\Modules\Billing\Actions\SendEnterpriseAssistantMessage;
use App\Modules\Billing\Http\Requests\StoreEnterpriseAssistantMessageRequest;
use App\Modules\Billing\Http\Resources\EnterpriseAssistantConversationResource;
use App\Modules\Billing\Services\Assistant\AssistantConversations;
use App\Support\Auth\CurrentActor;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\App;

/**
 * «مساعد بافو», the enterprise request-a-quote assistant on /enterprise (guest; limiter
 * `enterprise-assistant`; 503 `assistant_unavailable` while disabled).
 *
 *   POST /enterprise-assistant/messages              {conversation_id?, message} → the reply and state
 *   GET  /enterprise-assistant/conversations/{id}    resume (same visitor IP only, else 404)
 */
final class EnterpriseAssistantController extends BillingController
{
    public function store(StoreEnterpriseAssistantMessageRequest $request, SendEnterpriseAssistantMessage $send): JsonResponse
    {
        $exchange = $send->handle($request->conversationId(), $request->message(), App::getLocale(), CurrentActor::get());

        return $this->ok($exchange->toArray());
    }

    public function show(string $conversation): JsonResponse
    {
        return $this->ok(new EnterpriseAssistantConversationResource(
            AssistantConversations::findForVisitor($conversation, CurrentActor::get()->ip),
        ));
    }
}
