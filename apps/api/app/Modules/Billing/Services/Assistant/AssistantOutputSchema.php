<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services\Assistant;

use App\Modules\Billing\Enums\AssistantStage;
use App\Modules\Billing\Enums\LeadTimeline;

/**
 * The structured output of every «مساعد بافو» turn (`output_config.format`, type `json_schema`):
 *
 *   {"reply": "<the message to the visitor>", "fields": {…all nullable…}, "stage": "collecting|confirming|confirmed"}
 *
 * Field names follow the conversation, not the database: money is whole riyals (`procurement_value`,
 * `budget`), the ERP is `erp` with `dynamics`. AssistantFields::fromModel() maps and validates them.
 * Every object has `additionalProperties: false` and lists every property in `required`
 * (nullable through `anyOf … null`); numeric and length limits are checked server-side because
 * structured outputs do not support them.
 */
final class AssistantOutputSchema
{
    /** Values of `fields.erp`. */
    public const array ERP_VALUES = ['sap', 'oracle', 'dynamics', 'odoo', 'other', 'none'];

    /** Values of `fields.procurement_value_period`. */
    public const array PERIOD_VALUES = ['annual', 'monthly'];

    /**
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        $fields = [
            'company_name' => self::nullable(['type' => 'string'], 'Company or government entity name.'),
            'contact_name' => self::nullable(['type' => 'string'], 'Name of the contact person.'),
            'email' => self::nullable(['type' => 'string'], 'Work e-mail address, exactly as given.'),
            'phone' => self::nullable(['type' => 'string'], 'Saudi mobile number, digits as given.'),
            'procurement_staff_count' => self::nullable(['type' => 'integer'], 'Number of procurement staff.'),
            'users_count' => self::nullable(['type' => 'integer'], 'Expected number of platform users.'),
            'procurement_value' => self::nullable(['type' => 'integer'], 'Procurement value in whole Saudi riyals (SAR), excluding VAT.'),
            'procurement_value_period' => self::nullable(['type' => 'string', 'enum' => self::PERIOD_VALUES], 'Whether procurement_value is annual or monthly.'),
            'erp' => self::nullable(['type' => 'string', 'enum' => self::ERP_VALUES], 'ERP in use: SAP, Oracle, Microsoft Dynamics, Odoo, another system, or none.'),
            'erp_other' => self::nullable(['type' => 'string'], 'Name of the ERP when erp is "other".'),
            'active_suppliers_count' => self::nullable(['type' => 'integer'], 'Number of active suppliers.'),
            'approved_suppliers_count' => self::nullable(['type' => 'integer'], 'Number of approved (qualified) suppliers.'),
            'budget' => self::nullable(['type' => 'integer'], 'Budget allocated for the new system, in whole Saudi riyals.'),
            'timeline' => self::nullable(['type' => 'string', 'enum' => LeadTimeline::values()], 'When they want to start.'),
            'message' => self::nullable(['type' => 'string'], 'Their needs and any notes, in their own words.'),
        ];

        return [
            'type' => 'object',
            'properties' => [
                'reply' => ['type' => 'string', 'description' => 'The next message to the visitor, in their language.'],
                'fields' => [
                    'type' => 'object',
                    'properties' => $fields,
                    'required' => array_keys($fields),
                    'additionalProperties' => false,
                ],
                'stage' => ['type' => 'string', 'enum' => AssistantStage::values()],
            ],
            'required' => ['reply', 'fields', 'stage'],
            'additionalProperties' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $type
     * @return array<string, mixed>
     */
    private static function nullable(array $type, string $description): array
    {
        return ['anyOf' => [$type, ['type' => 'null']], 'description' => $description];
    }
}
