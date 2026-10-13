<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use App\Modules\Billing\Enums\AssistantStage;
use App\Support\Database\Concerns\HasPublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A «مساعد بافو» conversation on /enterprise (`enterprise_assistant_conversations`).
 *
 * The transcript is server-side and append-only: the browser sends only the conversation id and
 * the visitor's text, so it can never inject an assistant turn. Each entry of `messages` is
 *
 *   {"role": "user", "content": "<visitor text>", "at": "…Z"}
 *   {"role": "assistant", "content": "<the model's JSON output>", "reply": "<shown text>",
 *    "stage": "collecting|confirming|confirmed", "model": "claude-opus-5-5|fake", "at": "…Z"}
 *
 * `fields` holds the validated lead fields gathered so far (EnterpriseLeadRules names); `lead_id`
 * the one lead created on confirmation. Abandoned conversations (no lead) are pruned after
 * `bafo.ai.enterprise_assistant.prune_after_days`.
 *
 * @property int $id
 * @property string $public_id
 * @property string $locale
 * @property list<array<string, mixed>> $messages
 * @property array<string, mixed> $fields
 * @property AssistantStage $stage
 * @property int $turns
 * @property string $ip_hash
 * @property int|null $lead_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read EnterpriseLead|null $lead
 */
class EnterpriseAssistantConversation extends Model
{
    use HasPublicId, MassPrunable;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'locale',
        'messages',
        'fields',
        'stage',
        'turns',
        'ip_hash',
        'lead_id',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'messages' => '[]',
        'fields' => '{}',
        'stage' => 'collecting',
        'turns' => 0,
    ];

    /**
     * @return BelongsTo<EnterpriseLead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(EnterpriseLead::class, 'lead_id');
    }

    /**
     * The transcript as Messages API turns (`role` + `content` only), oldest first.
     *
     * @return list<array{role: 'user'|'assistant', content: string}>
     */
    public function history(): array
    {
        $history = [];

        foreach ($this->messages as $message) {
            $role = $message['role'] ?? null;
            $content = $message['content'] ?? null;

            if (($role === 'user' || $role === 'assistant') && is_string($content)) {
                $history[] = ['role' => $role, 'content' => $content];
            }
        }

        return $history;
    }

    /**
     * The transcript as people read it (the visitor's text and the assistant's replies), for the
     * resume endpoint and the ops panel.
     *
     * @return list<array{role: 'user'|'assistant', text: string, at: string|null}>
     */
    public function displayMessages(): array
    {
        $display = [];

        foreach ($this->messages as $message) {
            $role = $message['role'] ?? null;
            $text = $role === 'assistant' ? ($message['reply'] ?? null) : ($message['content'] ?? null);

            if (($role === 'user' || $role === 'assistant') && is_string($text)) {
                $at = $message['at'] ?? null;
                $display[] = ['role' => $role, 'text' => $text, 'at' => is_string($at) ? $at : null];
            }
        }

        return $display;
    }

    public function isExpired(): bool
    {
        $hours = (int) config('bafo.ai.enterprise_assistant.ttl_hours', 24);

        return $this->updated_at !== null && $this->updated_at->lessThan(now()->subHours($hours));
    }

    /**
     * Abandoned conversations: no lead and untouched for `prune_after_days`.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        $days = (int) config('bafo.ai.enterprise_assistant.prune_after_days', 30);

        return static::query()->whereNull('lead_id')->where('updated_at', '<', now()->subDays($days));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'messages' => 'array',
            'fields' => 'array',
            'stage' => AssistantStage::class,
            'turns' => 'integer',
            'lead_id' => 'integer',
        ];
    }
}
