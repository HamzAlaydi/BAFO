<?php

declare(strict_types=1);

namespace App\Modules\Billing\Enums;

/**
 * `enterprise_leads.status` (FEEDBACK_R1 §11.2): how far ops worked a request-a-quote lead.
 */
enum LeadStatus: string
{
    case New = 'new';
    case Contacted = 'contacted';
    case Qualified = 'qualified';
    case Won = 'won';
    case Lost = 'lost';

    /** Label in the given locale (default: the app locale). Key: `billing.enums.lead_status.<value>`. */
    public function label(?string $locale = null): string
    {
        $label = __('billing.enums.lead_status.'.$this->value, [], $locale);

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
