<?php

declare(strict_types=1);

namespace App\Modules\Billing\Data;

use App\Modules\Billing\Enums\ErpSystem;
use App\Modules\Billing\Services\EnterpriseLeadRules;
use App\Support\Phone\SaudiPhone;
use Illuminate\Support\Facades\Validator;

/**
 * The lead fields «مساعد بافو» has gathered, validated server-side with the form's rules
 * (EnterpriseLeadRules). Keys are the lead's: money in halalas (`procurement_value_minor`,
 * `budget_minor`), the ERP as `erp_system`. Every key is present; unknown or invalid values are
 * null. Model output is untrusted: fromModel() maps the conversation schema
 * (AssistantOutputSchema) and drops anything that does not pass.
 */
final readonly class AssistantFields
{
    /** Needed before the assistant may show the summary for confirmation. */
    public const array REQUIRED = ['company_name', 'contact_name', 'email'];

    /**
     * @param  array<string, mixed>  $values  every EnterpriseLeadRules::FIELDS key
     */
    private function __construct(public array $values) {}

    public static function empty(): self
    {
        return new self(array_fill_keys(EnterpriseLeadRules::FIELDS, null));
    }

    /**
     * Values stored on the conversation (already validated); re-checked anyway.
     *
     * @param  array<string, mixed>  $stored
     */
    public static function fromStored(array $stored): self
    {
        return self::validated($stored);
    }

    /**
     * The `fields` object of a model turn (AssistantOutputSchema names), mapped to lead fields.
     *
     * @param  array<array-key, mixed>  $raw
     */
    public static function fromModel(array $raw): self
    {
        $erp = $raw['erp'] ?? null;

        return self::validated([
            'company_name' => self::text($raw['company_name'] ?? null),
            'contact_name' => self::text($raw['contact_name'] ?? null),
            'email' => is_string($raw['email'] ?? null) ? mb_strtolower(trim($raw['email'])) : null,
            'phone' => is_string($raw['phone'] ?? null) ? SaudiPhone::normalize($raw['phone']) : null,
            'procurement_staff_count' => self::integer($raw['procurement_staff_count'] ?? null),
            'users_count' => self::integer($raw['users_count'] ?? null),
            'procurement_value_minor' => self::riyalsToMinor($raw['procurement_value'] ?? null),
            'procurement_value_period' => $raw['procurement_value_period'] ?? null,
            'erp_system' => $erp === 'dynamics' ? ErpSystem::MicrosoftDynamics->value : $erp,
            'erp_other' => self::text($raw['erp_other'] ?? null),
            'active_suppliers_count' => self::integer($raw['active_suppliers_count'] ?? null),
            'approved_suppliers_count' => self::integer($raw['approved_suppliers_count'] ?? null),
            'budget_minor' => self::riyalsToMinor($raw['budget'] ?? null),
            'timeline' => $raw['timeline'] ?? null,
            'message' => is_string($raw['message'] ?? null) ? mb_substr(trim($raw['message']), 0, EnterpriseLeadRules::MESSAGE_MAX) : null,
        ]);
    }

    /**
     * Newer non-null values win; a null never erases what was gathered.
     */
    public function merge(self $newer): self
    {
        $values = $this->values;

        foreach ($newer->values as $field => $value) {
            if ($value !== null) {
                $values[$field] = $value;
            }
        }

        if ($values['erp_system'] !== ErpSystem::Other->value) {
            $values['erp_other'] = null;
        }

        return new self($values);
    }

    /**
     * The fields whose value differs from $before.
     *
     * @return list<string>
     */
    public function changedSince(self $before): array
    {
        $changed = [];

        foreach ($this->values as $field => $value) {
            if ($value !== $before->values[$field]) {
                $changed[] = $field;
            }
        }

        return $changed;
    }

    /**
     * @return list<string>
     */
    public function missingRequired(): array
    {
        return array_values(array_filter(self::REQUIRED, fn (string $field): bool => $this->values[$field] === null));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->values;
    }

    /**
     * The lead data for SubmitEnterpriseLead, through the complete form rules. A value whose
     * companion is missing (a procurement value without its period, `other` without the system
     * name) is left out rather than failing the lead; the transcript keeps what was said.
     *
     * @return array<string, mixed>
     */
    public function leadData(): array
    {
        $data = $this->values;
        $validator = Validator::make($data, EnterpriseLeadRules::rules());

        if ($validator->fails()) {
            foreach (array_keys($validator->errors()->messages()) as $field) {
                $data[$field] = null;
            }

            if ($data['procurement_value_period'] === null) {
                $data['procurement_value_minor'] = null;
            }

            if ($data['erp_system'] === ErpSystem::Other->value && $data['erp_other'] === null) {
                $data['erp_system'] = null;
            }
        }

        return EnterpriseLeadRules::leadData($data);
    }

    /**
     * Each field on its own, with the form rules minus the cross-field ones (`required*`): a value
     * that fails becomes null.
     *
     * @param  array<array-key, mixed>  $candidate
     */
    private static function validated(array $candidate): self
    {
        $values = array_fill_keys(EnterpriseLeadRules::FIELDS, null);
        $rules = EnterpriseLeadRules::rules();

        foreach (EnterpriseLeadRules::FIELDS as $field) {
            $value = $candidate[$field] ?? null;

            if ($value === null || $value === '') {
                continue;
            }

            $fieldRules = array_values(array_filter(
                $rules[$field],
                static fn (mixed $rule): bool => ! (is_string($rule) && str_starts_with($rule, 'required')),
            ));

            if (Validator::make([$field => $value], [$field => $fieldRules])->passes()) {
                $values[$field] = $value;
            }
        }

        if ($values['erp_system'] !== ErpSystem::Other->value) {
            $values['erp_other'] = null;
        }

        return new self($values);
    }

    private static function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private static function integer(mixed $value): ?int
    {
        return match (true) {
            is_int($value) => $value,
            is_float($value) && is_finite($value) && floor($value) === $value && abs($value) < PHP_INT_MAX => (int) $value,
            is_string($value) && preg_match('/^\d{1,15}$/', $value) === 1 => (int) $value,
            default => null,
        };
    }

    /** Whole riyals (the schema asks for integers) → halalas; negative or out of range → null. */
    private static function riyalsToMinor(mixed $value): ?int
    {
        $riyals = self::integer($value);

        return $riyals !== null && $riyals >= 0 && $riyals <= intdiv(EnterpriseLeadRules::MONEY_MAX_MINOR, 100)
            ? $riyals * 100
            : null;
    }
}
