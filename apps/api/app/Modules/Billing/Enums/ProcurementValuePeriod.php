<?php

declare(strict_types=1);

namespace App\Modules\Billing\Enums;

/**
 * `enterprise_leads.procurement_value_period` (FEEDBACK_R1 §11.2): the period of the procurement value.
 */
enum ProcurementValuePeriod: string
{
    case Annual = 'annual';
    case Monthly = 'monthly';

    /** Label in the given locale (default: the app locale). Key: `billing.enums.procurement_value_period.<value>`. */
    public function label(?string $locale = null): string
    {
        $label = __('billing.enums.procurement_value_period.'.$this->value, [], $locale);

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
