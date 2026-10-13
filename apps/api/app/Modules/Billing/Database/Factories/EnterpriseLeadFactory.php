<?php

declare(strict_types=1);

namespace App\Modules\Billing\Database\Factories;

use App\Modules\Billing\Enums\ErpSystem;
use App\Modules\Billing\Enums\LeadStatus;
use App\Modules\Billing\Enums\LeadTimeline;
use App\Modules\Billing\Enums\ProcurementValuePeriod;
use App\Modules\Billing\Models\EnterpriseLead;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A complete request-a-quote lead (FEEDBACK_R1 §11.2), status `new`.
 *
 * @extends Factory<EnterpriseLead>
 */
final class EnterpriseLeadFactory extends Factory
{
    protected $model = EnterpriseLead::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_name' => 'الشركة الوطنية للتطوير',
            'contact_name' => 'خالد العمري',
            'email' => 'procurement'.$this->faker->unique()->numerify('###').'@national-dev.example',
            'phone' => '+966501234567',
            'procurement_staff_count' => 12,
            'users_count' => 25,
            'procurement_value_minor' => 50_000_000_000,
            'procurement_value_period' => ProcurementValuePeriod::Annual,
            'erp_system' => ErpSystem::Sap,
            'erp_other' => null,
            'active_suppliers_count' => 400,
            'approved_suppliers_count' => 150,
            'budget_minor' => 50_000_000,
            'timeline' => LeadTimeline::Within3Months,
            'message' => 'نرغب في عرض تقديمي للمنصة وربطها مع نظام SAP لدينا.',
            'locale' => 'ar',
            'status' => LeadStatus::New,
        ];
    }
}
