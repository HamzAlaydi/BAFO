<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Requests;

use App\Modules\Billing\Enums\ErpSystem;
use App\Modules\Billing\Enums\LeadTimeline;
use App\Modules\Billing\Enums\ProcurementValuePeriod;
use App\Support\Phone\SaudiPhone;
use Illuminate\Validation\Rule;

/**
 * `POST /enterprise-leads` (FEEDBACK_R1 §11.2): the request-a-quote form. Only `email` is
 * required. The phone may be typed in a local Saudi form (normalised to E.164). `website_url` is
 * the honeypot: it must be absent or empty.
 */
final class StoreEnterpriseLeadRequest extends BillingFormRequest
{
    private const array FIELDS = [
        'company_name', 'contact_name', 'email', 'phone', 'procurement_staff_count', 'users_count',
        'procurement_value_minor', 'procurement_value_period', 'erp_system', 'erp_other',
        'active_suppliers_count', 'approved_suppliers_count', 'budget_minor', 'timeline', 'message',
    ];

    protected function prepareForValidation(): void
    {
        $phone = $this->input('phone');

        if (is_string($phone)) {
            $this->merge(['phone' => SaudiPhone::normalize($phone)]);
        }
    }

    public function rules(): array
    {
        return [
            'company_name' => ['nullable', 'string', 'max:200'],
            'contact_name' => ['nullable', 'string', 'max:150'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'regex:'.SaudiPhone::PATTERN],
            'procurement_staff_count' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'users_count' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'procurement_value_minor' => ['nullable', 'integer', 'min:0', 'max:100000000000000000'],
            'procurement_value_period' => ['nullable', 'required_with:procurement_value_minor', Rule::enum(ProcurementValuePeriod::class)],
            'erp_system' => ['nullable', Rule::enum(ErpSystem::class)],
            'erp_other' => ['nullable', 'required_if:erp_system,other', 'string', 'max:100'],
            'active_suppliers_count' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'approved_suppliers_count' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'budget_minor' => ['nullable', 'integer', 'min:0', 'max:100000000000000000'],
            'timeline' => ['nullable', Rule::enum(LeadTimeline::class)],
            'message' => ['nullable', 'string', 'max:5000'],
            'website_url' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $message = __('billing.validation.phone');

        return ['phone.regex' => is_string($message) ? $message : 'phone'];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $attributes = [];

        foreach ([...self::FIELDS, 'website_url'] as $field) {
            $label = __('billing.enterprise_lead.fields.'.$field);
            $attributes[$field] = is_string($label) ? $label : $field;
        }

        return $attributes;
    }

    /**
     * The validated fields, trimmed, blanks as null.
     *
     * @return array<string, mixed>
     */
    public function leadData(): array
    {
        $data = [];

        foreach (self::FIELDS as $field) {
            $value = $this->validated($field);
            $data[$field] = is_string($value) ? (trim($value) === '' ? null : trim($value)) : $value;
        }

        $data['email'] = mb_strtolower((string) $data['email']);

        if ($data['erp_system'] !== ErpSystem::Other->value) {
            $data['erp_other'] = null;
        }

        return $data;
    }
}
