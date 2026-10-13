<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Billing\Enums\ErpSystem;
use App\Modules\Billing\Models\EnterpriseLead;
use App\Support\Money\Money;

/**
 * The filled fields of an enterprise lead as `[label, value]` rows in one language (FEEDBACK_R1
 * §11.2): the confirmation e-mail, the internal notification and the ops panel use it.
 */
final class EnterpriseLeadSummary
{
    /**
     * @return list<array{0: string, 1: string}>
     */
    public static function rows(EnterpriseLead $lead, string $locale): array
    {
        $erp = $lead->erp_system === ErpSystem::Other && $lead->erp_other !== null && $lead->erp_other !== ''
            ? $lead->erp_system->label($locale).': '.$lead->erp_other
            : $lead->erp_system?->label($locale);

        $value = $lead->procurement_value_minor !== null
            ? Money::format($lead->procurement_value_minor, $locale).($lead->procurement_value_period !== null ? ' ('.$lead->procurement_value_period->label($locale).')' : '')
            : null;

        $rows = [
            'company_name' => $lead->company_name,
            'contact_name' => $lead->contact_name,
            'email' => $lead->email,
            'phone' => $lead->phone,
            'procurement_staff_count' => self::count($lead->procurement_staff_count),
            'users_count' => self::count($lead->users_count),
            'procurement_value_minor' => $value,
            'erp_system' => $erp,
            'active_suppliers_count' => self::count($lead->active_suppliers_count),
            'approved_suppliers_count' => self::count($lead->approved_suppliers_count),
            'budget_minor' => $lead->budget_minor !== null ? Money::format($lead->budget_minor, $locale) : null,
            'timeline' => $lead->timeline?->label($locale),
            'message' => $lead->message,
        ];

        $list = [];

        foreach ($rows as $field => $text) {
            if ($text !== null && $text !== '') {
                $label = __('billing.enterprise_lead.fields.'.$field, [], $locale);
                $list[] = [is_string($label) ? $label : $field, $text];
            }
        }

        return $list;
    }

    private static function count(?int $value): ?string
    {
        return $value === null ? null : number_format($value);
    }
}
