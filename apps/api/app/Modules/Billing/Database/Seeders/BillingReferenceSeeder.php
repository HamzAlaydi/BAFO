<?php

declare(strict_types=1);

namespace App\Modules\Billing\Database\Seeders;

use App\Modules\Billing\Models\Plan;
use Illuminate\Database\Seeder;

/**
 * The BAFO plans (ARCHITECTURE §5.7 seed, §17): single, plus, pro, custom and the contact-only
 * enterprise plan (FEEDBACK_R1 §11.2). Prices are integer halalas excl. VAT; the custom plan is
 * priced per seat from the settings.
 *
 * CONTRACT-GAP: every plan value is admin-editable, so this seeder only creates missing codes
 * (`firstOrCreate` by code) and never overwrites the admin's prices on a re-run. The feature
 * lists of single, plus, pro and enterprise are the exception (FEEDBACK_R1 §11.1): they are
 * synced on every run.
 */
final class BillingReferenceSeeder extends Seeder
{
    /**
     * @var list<array<string, mixed>>
     */
    public const array PLANS = [
        [
            'code' => 'single',
            'name' => ['ar' => 'باقة فردية', 'en' => 'Single'],
            'description' => ['ar' => 'لمستخدم واحد يطرح منافساته بنفسه', 'en' => 'For one user who runs their own competitions'],
            'features' => [
                ['ar' => 'مستخدم واحد', 'en' => 'One user'],
                ...self::FEATURE_LINES,
            ],
            'seats' => 1,
            'monthly_price_minor' => 31_500,
            'annual_price_minor' => 315_000,
            'monthly_list_price_minor' => 150_000,
            'annual_list_price_minor' => 1_500_000,
            'is_custom' => false,
            'is_featured' => false,
            'sort_order' => 1,
        ],
        [
            'code' => 'plus',
            'name' => ['ar' => 'باقة بلس', 'en' => 'Plus'],
            'description' => ['ar' => 'مدير حساب ومستخدم إضافي', 'en' => 'An account admin and one more user'],
            'features' => [
                ['ar' => 'مستخدمان', 'en' => 'Two users'],
                ...self::FEATURE_LINES,
            ],
            'seats' => 2,
            'monthly_price_minor' => 90_000,
            'annual_price_minor' => 900_000,
            'monthly_list_price_minor' => 200_000,
            'annual_list_price_minor' => 2_000_000,
            'is_custom' => false,
            'is_featured' => false,
            'sort_order' => 2,
        ],
        [
            'code' => 'pro',
            'name' => ['ar' => 'باقة برو', 'en' => 'Pro'],
            'description' => ['ar' => 'مدير حساب ومستخدمان إضافيان', 'en' => 'An account admin and two more users'],
            'features' => [
                ['ar' => 'ثلاثة مستخدمين', 'en' => 'Three users'],
                ...self::FEATURE_LINES,
            ],
            'seats' => 3,
            'monthly_price_minor' => 150_000,
            'annual_price_minor' => 1_500_000,
            'monthly_list_price_minor' => 300_000,
            'annual_list_price_minor' => 3_000_000,
            'is_custom' => false,
            'is_featured' => true,
            'sort_order' => 3,
        ],
        [
            'code' => 'custom',
            'name' => ['ar' => 'باقة مخصصة', 'en' => 'Custom'],
            'description' => ['ar' => 'للشركات التي تحتاج أكثر من ثلاثة مستخدمين', 'en' => 'For companies that need more than three users'],
            'features' => [
                ['ar' => 'عدد المستخدمين حسب احتياجك', 'en' => 'As many users as you need'],
                ['ar' => 'منافسات غير محدودة', 'en' => 'Unlimited competitions'],
                ['ar' => 'الربط البرمجي مع أنظمة تخطيط الموارد', 'en' => 'ERP integration through the API'],
            ],
            'seats' => null,
            'monthly_price_minor' => null,
            'annual_price_minor' => null,
            'monthly_list_price_minor' => null,
            'annual_list_price_minor' => null,
            'is_custom' => true,
            'is_featured' => false,
            'sort_order' => 4,
        ],
        [
            // FEEDBACK_R1 §11.2 (D-R1-11): contact-only, listed in both scopes, never checked out.
            'code' => 'enterprise',
            'name' => ['ar' => 'الشركات الكبرى والجهات شبه الحكومية', 'en' => 'Enterprise and semi-government'],
            'description' => [
                'ar' => 'إعدادات وميزات مخصّصة، وتدريب لفريقكم، ودعم فني مخصّص. السعر حسب احتياجكم.',
                'en' => 'Custom settings and features, staff training and dedicated support. Priced to your needs.',
            ],
            'features' => [
                ['ar' => 'إعدادات مخصّصة وميزات إضافية حسب احتياجكم', 'en' => 'Custom settings and extra features for your needs'],
                ['ar' => 'تدريب فريق المشتريات على المنصة', 'en' => 'Training for your procurement team'],
                ['ar' => 'دعم فني مخصّص ومدير حساب', 'en' => 'Dedicated technical support and account manager'],
                ['ar' => 'عدد المستخدمين حسب الحاجة', 'en' => 'As many users as you need'],
                ['ar' => 'التكامل مع أنظمة تخطيط الموارد (ERP)', 'en' => 'ERP integration'],
                ...self::FEATURE_LINES,
            ],
            'seats' => null,
            'monthly_price_minor' => null,
            'annual_price_minor' => null,
            'monthly_list_price_minor' => null,
            'annual_list_price_minor' => null,
            'is_custom' => false,
            'is_featured' => false,
            'is_contact_only' => true,
            'sort_order' => 90,
        ],
    ];

    /**
     * The six feature lines every plan lists after its seat line (FEEDBACK_R1 §11.1, item 16).
     *
     * @var list<array{ar: string, en: string}>
     */
    public const array FEATURE_LINES = [
        ['ar' => 'حوكمة وشفافية في جميع مراحل التفاوض', 'en' => 'Full governance and transparency across negotiations'],
        ['ar' => 'مزادات عكسية تقلل التكاليف وترفع الكفاءة', 'en' => 'Reverse auctions that reduce costs and enhance efficiency'],
        ['ar' => 'مزايدات تنافسية (تصاعدية) لبيع الأصول والفائض', 'en' => 'Competitive (forward) auctions to sell assets and surplus'],
        ['ar' => 'إدارة وتقييم الموردين بذكاء وسهولة', 'en' => 'Smart supplier management and evaluation'],
        ['ar' => 'تقارير فورية تدعم اتخاذ القرار', 'en' => 'Real-time reports for informed decisions'],
        ['ar' => 'تواصل مباشر مع جميع الموردين في آن واحد', 'en' => 'Instantly communicate with all suppliers at once'],
    ];

    /**
     * Plans whose feature list this seeder keeps in sync on every run (FEEDBACK_R1 §11.1); prices
     * and the rest stay admin-owned.
     *
     * @var list<string>
     */
    public const array SYNCED_FEATURES = ['single', 'plus', 'pro', 'enterprise'];

    public function run(): void
    {
        foreach (self::PLANS as $plan) {
            $model = Plan::query()->firstOrCreate(['code' => $plan['code']], [...$plan, 'is_active' => true]);

            if (in_array($plan['code'], self::SYNCED_FEATURES, true)) {
                $model->forceFill([
                    'features' => $plan['features'],
                    'is_contact_only' => (bool) ($plan['is_contact_only'] ?? false),
                ]);

                if ($model->isDirty()) {
                    $model->save();
                }
            }
        }
    }
}
