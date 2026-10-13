<?php

declare(strict_types=1);

namespace App\Modules\Billing\Enums;

/**
 * `enterprise_assistant_conversations.stage`: where «مساعد بافو» is in the request-a-quote
 * conversation. The model proposes a stage on every turn; the server decides it
 * (App\Modules\Billing\Services\Assistant\StageGate): `confirmed` is reachable only from
 * `confirming`, with the required fields valid and unchanged, and it creates the lead.
 */
enum AssistantStage: string
{
    case Collecting = 'collecting';
    case Confirming = 'confirming';
    case Confirmed = 'confirmed';

    /** Label in the given locale (default: the app locale). Key: `billing.enums.assistant_stage.<value>`. */
    public function label(?string $locale = null): string
    {
        $label = __('billing.enums.assistant_stage.'.$this->value, [], $locale);

        return is_string($label) ? $label : $this->value;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
