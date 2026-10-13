<?php

declare(strict_types=1);

namespace App\Modules\Billing\Enums;

/**
 * `enterprise_leads.erp_system` (FEEDBACK_R1 §11.2): the requester's ERP.
 */
enum ErpSystem: string
{
    case Sap = 'sap';
    case Oracle = 'oracle';
    case MicrosoftDynamics = 'microsoft_dynamics';
    case Odoo = 'odoo';
    case Other = 'other';
    case None = 'none';

    /** Label in the given locale (default: the app locale). Key: `billing.enums.erp_system.<value>`. */
    public function label(?string $locale = null): string
    {
        $label = __('billing.enums.erp_system.'.$this->value, [], $locale);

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
