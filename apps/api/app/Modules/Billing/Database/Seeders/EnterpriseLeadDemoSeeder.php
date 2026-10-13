<?php

declare(strict_types=1);

namespace App\Modules\Billing\Database\Seeders;

use App\Modules\Billing\Enums\ErpSystem;
use App\Modules\Billing\Enums\LeadStatus;
use App\Modules\Billing\Enums\LeadTimeline;
use App\Modules\Billing\Enums\ProcurementValuePeriod;
use App\Modules\Billing\Models\EnterpriseLead;
use Illuminate\Database\Seeder;

/**
 * One request-a-quote lead (status `new`) for the ops panel's «العملاء المحتملون»
 * (FEEDBACK_R1 §19.4). Idempotent by e-mail. Run by BillingDemoSeeder and `demo:ensure`.
 */
final class EnterpriseLeadDemoSeeder extends Seeder
{
    public const string EMAIL = 'procurement@national-dev.demo.bafo.test';

    public function run(): void
    {
        EnterpriseLead::query()->firstOrCreate(['email' => self::EMAIL], [
            'company_name' => 'الشركة الوطنية للتطوير',
            'contact_name' => 'خالد العمري',
            'phone' => '+966501234567',
            'procurement_staff_count' => 12,
            'users_count' => 25,
            'procurement_value_minor' => 50_000_000_000,
            'procurement_value_period' => ProcurementValuePeriod::Annual,
            'erp_system' => ErpSystem::Sap,
            'active_suppliers_count' => 400,
            'approved_suppliers_count' => 150,
            'budget_minor' => 50_000_000,
            'timeline' => LeadTimeline::Within3Months,
            'message' => 'نرغب في عرض تقديمي للمنصة وربطها مع نظام SAP لدينا، مع تدريب فريق المشتريات.',
            'locale' => 'ar',
            'status' => LeadStatus::New,
        ]);
    }
}
