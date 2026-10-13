<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Data\AssistantExchange;
use App\Modules\Billing\Data\AssistantFields;
use App\Modules\Billing\Data\AssistantOutput;
use App\Modules\Billing\Data\AssistantPrompt;
use App\Modules\Billing\Data\StageDecision;
use App\Modules\Billing\Enums\AssistantStage;
use App\Modules\Billing\Enums\LeadSource;
use App\Modules\Billing\Models\EnterpriseAssistantConversation;
use App\Modules\Billing\Services\Assistant\AssistantConversations;
use App\Modules\Billing\Services\Assistant\AssistantUnavailable;
use App\Modules\Billing\Services\Assistant\EnterpriseAssistantManager;
use App\Modules\Billing\Services\Assistant\StageGate;
use App\Support\Auth\Actor;
use App\Support\Exceptions\ApiException;
use App\Support\Http\Iso;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * `POST /enterprise-assistant/messages`: one visitor message to «مساعد بافو».
 *
 *  1. The conversation (new, or the visitor's own by id and IP) must be open: no lead yet, fewer
 *     than `max_turns` messages.
 *  2. The driver answers from the server-side transcript plus the new message (the model call runs
 *     outside any transaction).
 *  3. A refusal or unusable output → a friendly fallback reply suggesting the form; nothing stored.
 *     An API failure → 503 `assistant_unavailable`.
 *  4. Otherwise, under a row lock: the model's fields are validated and merged (AssistantFields),
 *     the stage is decided by the server (StageGate), both messages are appended to the transcript
 *     and, when the stage becomes `confirmed`, the lead is created through SubmitEnterpriseLead
 *     (`source = ai_assistant`, confirmation e-mails included). One lead per conversation: the
 *     row lock, the turn check and the unique `lead_id`.
 */
final readonly class SendEnterpriseAssistantMessage
{
    public function __construct(
        private EnterpriseAssistantManager $assistants,
        private SubmitEnterpriseLead $submitLead,
    ) {}

    public function handle(?string $conversationId, string $message, string $locale, Actor $actor): AssistantExchange
    {
        if (! $this->assistants->enabled()) {
            throw new AssistantUnavailable('disabled');
        }

        $conversation = $conversationId !== null
            ? AssistantConversations::findForVisitor($conversationId, $actor->ip)
            : null;

        $this->ensureOpen($conversation);

        $locale = $conversation !== null ? $conversation->locale : ($locale === 'en' ? 'en' : 'ar');
        $fieldsBefore = AssistantFields::fromStored($conversation !== null ? $conversation->fields : []);
        $stageBefore = $conversation !== null ? $conversation->stage : AssistantStage::Collecting;
        $turnsBefore = $conversation !== null ? $conversation->turns : 0;

        $prompt = new AssistantPrompt(
            locale: $locale,
            history: [...($conversation?->history() ?? []), ['role' => 'user', 'content' => $message]],
            fields: $fieldsBefore,
            stage: $stageBefore,
        );

        // AssistantUnavailable (503) propagates: the driver has logged the cause.
        $output = $this->assistants->driver()->respond($prompt);

        if ($output->isFailure()) {
            Log::warning('enterprise_assistant.fallback', [
                'conversation_id' => $conversation?->public_id,
                'failure' => $output->failure,
                'model' => $output->model,
            ]);

            return new AssistantExchange(
                conversationId: $conversation?->public_id,
                reply: self::line('fallback', $locale),
                fields: $fieldsBefore->toArray(),
                stage: $stageBefore,
                leadId: null,
                turnsLeft: max(0, self::maxTurns() - $turnsBefore),
                fallback: true,
            );
        }

        return DB::transaction(fn (): AssistantExchange => $this->record(
            $conversation, $turnsBefore, $locale, $actor, $message, $output, $fieldsBefore, $stageBefore,
        ));
    }

    private function record(
        ?EnterpriseAssistantConversation $conversation,
        int $turnsBefore,
        string $locale,
        Actor $actor,
        string $message,
        AssistantOutput $output,
        AssistantFields $fieldsBefore,
        AssistantStage $stageBefore,
    ): AssistantExchange {
        if ($conversation === null) {
            $conversation = new EnterpriseAssistantConversation([
                'locale' => $locale,
                'ip_hash' => AssistantConversations::ipHash($actor->ip),
            ]);
        } else {
            $conversation = EnterpriseAssistantConversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();

            // Another message of the same conversation was answered meanwhile (double submit).
            if ($conversation->turns !== $turnsBefore || $conversation->lead_id !== null) {
                throw new ApiException('conflict', status: 409);
            }
        }

        $fieldsAfter = $fieldsBefore->merge(AssistantFields::fromModel($output->fields));
        $decision = StageGate::decide(
            $stageBefore,
            $output->stage ?? AssistantStage::Collecting,
            $fieldsBefore,
            $fieldsAfter,
        );
        $reply = $decision->overrideReply !== null ? self::overrideReply($decision, $locale) : (string) $output->reply;
        $at = Iso::format(now());

        $conversation->fill([
            'messages' => [
                ...($conversation->exists ? $conversation->messages : []),
                ['role' => 'user', 'content' => $message, 'at' => $at],
                [
                    'role' => 'assistant',
                    // What the model sees on the next turn: its output with the server's decision
                    // applied (an overridden reply or stage is replayed as the server kept it).
                    'content' => json_encode(
                        ['reply' => $reply, 'fields' => $output->fields, 'stage' => $decision->stage->value],
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
                    ),
                    'reply' => $reply,
                    'stage' => $decision->stage->value,
                    'model' => $output->model,
                    'at' => $at,
                ],
            ],
            'fields' => $fieldsAfter->toArray(),
            'stage' => $decision->stage,
            'turns' => $turnsBefore + 1,
        ]);

        $lead = null;

        if ($decision->stage === AssistantStage::Confirmed) {
            $lead = $this->submitLead->handle($fieldsAfter->leadData(), $actor, LeadSource::AiAssistant, $locale);
            $conversation->lead_id = $lead->id;
        }

        $conversation->save();

        return new AssistantExchange(
            conversationId: $conversation->public_id,
            reply: $reply,
            fields: $fieldsAfter->toArray(),
            stage: $decision->stage,
            leadId: $lead?->public_id,
            turnsLeft: max(0, self::maxTurns() - $conversation->turns),
            fallback: false,
        );
    }

    private function ensureOpen(?EnterpriseAssistantConversation $conversation): void
    {
        if ($conversation === null) {
            return;
        }

        if ($conversation->lead_id !== null || $conversation->stage === AssistantStage::Confirmed) {
            throw new ApiException('invalid_state_transition', status: 409, details: ['status' => AssistantStage::Confirmed->value]);
        }

        if ($conversation->turns >= self::maxTurns()) {
            throw new ApiException(
                'assistant_turn_limit_reached',
                messageKey: 'billing.errors.assistant_turn_limit_reached',
                status: 409,
                details: ['max_turns' => self::maxTurns()],
            );
        }
    }

    private static function overrideReply(StageDecision $decision, string $locale): string
    {
        if ($decision->overrideReply !== StageDecision::NEED_REQUIRED) {
            return self::line((string) $decision->overrideReply, $locale);
        }

        $labels = array_map(static function (string $field) use ($locale): string {
            $label = __('billing.enterprise_lead.fields.'.$field, [], $locale);

            return is_string($label) ? $label : $field;
        }, $decision->missing);

        $line = __('billing.assistant.need_required', ['fields' => implode($locale === 'en' ? ', ' : '، ', $labels)], $locale);

        return is_string($line) ? $line : 'need_required';
    }

    private static function line(string $key, string $locale): string
    {
        $line = __('billing.assistant.'.$key, [], $locale);

        return is_string($line) ? $line : $key;
    }

    private static function maxTurns(): int
    {
        return (int) config('bafo.ai.enterprise_assistant.max_turns', 30);
    }
}
