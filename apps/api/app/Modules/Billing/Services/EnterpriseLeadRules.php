<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Billing\Enums\ErpSystem;
use App\Modules\Billing\Enums\LeadTimeline;
use App\Modules\Billing\Enums\ProcurementValuePeriod;
use App\Support\Phone\SaudiPhone;
use Illuminate\Validation\Rule;

/**
 * The fields of an enterprise lead and their validation rules (FEEDBACK_R1 §11.2), shared by the
 * request-a-quote form (`StoreEnterpriseLeadRequest`) and «مساعد بافو» (`AssistantFields`), so a lead
 * from either source passes the same checks.
 */
final class EnterpriseLeadRules
{
    /**
     * In form order.
     */
    public const array FIELDS = [
        'company_name', 'contact_name', 'email', 'phone', 'procurement_staff_count', 'users_count',
        'procurement_value_minor', 'procurement_value_period', 'erp_system', 'erp_other',
        'active_suppliers_count', 'approved_suppliers_count', 'budget_minor', 'timeline', 'message',
    ];

    public const int COUNT_MAX = 100_000;

    public const int SUPPLIERS_MAX = 10_000_000;

    public const int MONEY_MAX_MINOR = 100_000_000_000_000_000;

    public const int MESSAGE_MAX = 5000;

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'company_name' => ['nullable', 'string', 'max:200'],
            'contact_name' => ['nullable', 'string', 'max:150'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'regex:'.SaudiPhone::PATTERN],
            'procurement_staff_count' => ['nullable', 'integer', 'min:0', 'max:'.self::COUNT_MAX],
            'users_count' => ['nullable', 'integer', 'min:0', 'max:'.self::COUNT_MAX],
            'procurement_value_minor' => ['nullable', 'integer', 'min:0', 'max:'.self::MONEY_MAX_MINOR],
            'procurement_value_period' => ['nullable', 'required_with:procurement_value_minor', Rule::enum(ProcurementValuePeriod::class)],
            'erp_system' => ['nullable', Rule::enum(ErpSystem::class)],
            'erp_other' => ['nullable', 'required_if:erp_system,other', 'string', 'max:100'],
            'active_suppliers_count' => ['nullable', 'integer', 'min:0', 'max:'.self::SUPPLIERS_MAX],
            'approved_suppliers_count' => ['nullable', 'integer', 'min:0', 'max:'.self::SUPPLIERS_MAX],
            'budget_minor' => ['nullable', 'integer', 'min:0', 'max:'.self::MONEY_MAX_MINOR],
            'timeline' => ['nullable', Rule::enum(LeadTimeline::class)],
            'message' => ['nullable', 'string', 'max:'.self::MESSAGE_MAX],
        ];
    }

    /**
     * The validated fields as the lead stores them: trimmed, blanks as null, the e-mail lower-cased,
     * `erp_other` only with `erp_system = other`.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public static function leadData(array $validated): array
    {
        $data = [];

        foreach (self::FIELDS as $field) {
            $value = $validated[$field] ?? null;
            $data[$field] = is_string($value) ? (trim($value) === '' ? null : trim($value)) : $value;
        }

        $data['email'] = is_string($data['email']) ? mb_strtolower($data['email']) : $data['email'];

        if ($data['erp_system'] !== ErpSystem::Other->value) {
            $data['erp_other'] = null;
        }

        return $data;
    }
}
