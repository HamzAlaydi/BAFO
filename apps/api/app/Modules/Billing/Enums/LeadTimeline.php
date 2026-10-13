<?php

declare(strict_types=1);

namespace App\Modules\Billing\Enums;

/**
 * `enterprise_leads.timeline` (FEEDBACK_R1 §11.2): when the requester wants to start.
 */
enum LeadTimeline: string
{
    case Asap = 'asap';
    case Within3Months = 'within_3_months';
    case Within6Months = 'within_6_months';
    case Within12Months = 'within_12_months';
    case Exploring = 'exploring';

    /** Label in the given locale (default: the app locale). Key: `billing.enums.lead_timeline.<value>`. */
    public function label(?string $locale = null): string
    {
        $label = __('billing.enums.lead_timeline.'.$this->value, [], $locale);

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
