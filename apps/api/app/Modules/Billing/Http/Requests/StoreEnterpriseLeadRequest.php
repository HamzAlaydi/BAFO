<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Requests;

use App\Modules\Billing\Services\EnterpriseLeadRules;
use App\Support\Phone\SaudiPhone;

/**
 * `POST /enterprise-leads` (FEEDBACK_R1 §11.2): the request-a-quote form. Only `email` is
 * required. The phone may be typed in a local Saudi form (normalised to E.164). `website_url` is
 * the honeypot: it must be absent or empty. The field rules are shared with «مساعد بافو»
 * (EnterpriseLeadRules).
 */
final class StoreEnterpriseLeadRequest extends BillingFormRequest
{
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
            ...EnterpriseLeadRules::rules(),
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

        foreach ([...EnterpriseLeadRules::FIELDS, 'website_url'] as $field) {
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
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return EnterpriseLeadRules::leadData($validated);
    }
}
