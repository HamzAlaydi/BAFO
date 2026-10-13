<?php

declare(strict_types=1);

namespace App\Modules\Billing\Enums;

/**
 * `enterprise_leads.source`: the request-a-quote form or «مساعد بافو», the AI assistant on /enterprise.
 */
enum LeadSource: string
{
    case Form = 'form';
    case AiAssistant = 'ai_assistant';

    /** Label in the given locale (default: the app locale). Key: `billing.enums.lead_source.<value>`. */
    public function label(?string $locale = null): string
    {
        $label = __('billing.enums.lead_source.'.$this->value, [], $locale);

        return is_string($label) ? $label : $this->value;
    }
}
