<?php

declare(strict_types=1);

use App\Modules\Billing\Database\Seeders\BillingReferenceSeeder;
use App\Modules\Billing\Enums\LeadStatus;
use App\Modules\Billing\Mail\EnterpriseLeadNotificationMail;
use App\Modules\Billing\Mail\EnterpriseLeadReceivedMail;
use App\Modules\Billing\Models\EnterpriseLead;
use App\Modules\Billing\Models\Plan;
use App\Support\Audit\AuditLog;
use App\Support\Features\ReleaseScope;
use App\Support\Settings\Settings;
use Illuminate\Support\Facades\Mail;
use Tests\Support\Billing\Billing;

/*
|--------------------------------------------------------------------------
| Plans and the enterprise request-a-quote form (FEEDBACK_R1 §11, items 16 and 17a)
|--------------------------------------------------------------------------
*/

beforeEach(function () {
    Mail::fake();
    (new BillingReferenceSeeder)->run();
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function enterpriseLeadBody(array $overrides = []): array
{
    return [
        'company_name' => 'الشركة الوطنية للتطوير',
        'contact_name' => 'خالد العمري',
        'email' => 'Procurement@National-Dev.example',
        'phone' => '0501234567',
        'procurement_staff_count' => 12,
        'users_count' => 25,
        'procurement_value_minor' => 50_000_000_000,
        'procurement_value_period' => 'annual',
        'erp_system' => 'other',
        'erp_other' => 'Infor',
        'active_suppliers_count' => 400,
        'approved_suppliers_count' => 150,
        'budget_minor' => 50_000_000,
        'timeline' => 'within_3_months',
        'message' => 'نرغب في عرض تقديمي للمنصة.',
        ...$overrides,
    ];
}

describe('POST /enterprise-leads', function () {
    it('stores the lead, audits it and confirms by e-mail in the request language', function () {
        $id = $this->postJson('/api/app/v1/enterprise-leads', enterpriseLeadBody(), ['Accept-Language' => 'en'])
            ->assertCreated()
            ->json('data.id');

        $lead = EnterpriseLead::query()->sole();

        expect($lead->public_id)->toBe($id)
            ->and(array_keys($this->postJson('/api/app/v1/enterprise-leads', ['email' => 'second@example.sa'])->assertCreated()->json('data')))->toBe(['id'])
            ->and($lead->email)->toBe('procurement@national-dev.example')
            ->and($lead->phone)->toBe('+966501234567')
            ->and($lead->erp_other)->toBe('Infor')
            ->and($lead->status)->toBe(LeadStatus::New)
            ->and($lead->locale)->toBe('en')
            ->and($lead->procurement_value_minor)->toBe(50_000_000_000)
            ->and(AuditLog::query()->where('action', 'enterprise_lead.created')->count())->toBe(2);

        Mail::assertQueued(EnterpriseLeadReceivedMail::class, function (EnterpriseLeadReceivedMail $mail) use ($lead): bool {
            $html = $mail->render();

            return $mail->hasTo('procurement@national-dev.example')
                && $mail->locale === 'en'
                && $mail->envelope()->subject === 'We received your quote request — BAFO'
                && $mail->lead->is($lead)
                && str_contains($html, 'Infor')
                && str_contains($html, 'Within 3 months');
        });
        Mail::assertNotQueued(EnterpriseLeadNotificationMail::class);
    });

    it('needs only the e-mail', function () {
        $this->postJson('/api/app/v1/enterprise-leads', ['email' => 'only@example.sa'])->assertCreated();

        Mail::assertQueued(EnterpriseLeadReceivedMail::class, fn (EnterpriseLeadReceivedMail $mail): bool => $mail->locale === 'ar'
            && $mail->envelope()->subject === 'استلمنا طلب عرض السعر — بافو');
    });

    it('validates the fields', function () {
        $this->postJson('/api/app/v1/enterprise-leads', [
            'email' => 'not-an-email',
            'phone' => '12345',
            'procurement_value_minor' => 1000,
            'erp_system' => 'other',
            'timeline' => 'someday',
            'users_count' => -1,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'phone', 'procurement_value_period', 'erp_other', 'timeline', 'users_count']);

        expect(EnterpriseLead::query()->count())->toBe(0);
    });

    it('rejects the honeypot', function () {
        $this->postJson('/api/app/v1/enterprise-leads', enterpriseLeadBody(['website_url' => 'https://spam.example']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['website_url']);
    });

    it('throttles guests to 5 forms per hour', function () {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/app/v1/enterprise-leads', ['email' => "lead{$i}@example.sa"])->assertCreated();
        }

        $this->postJson('/api/app/v1/enterprise-leads', ['email' => 'lead6@example.sa'])->assertStatus(429);
    });

    it('announces the lead to the sales inbox when it is set', function () {
        app(Settings::class)->set('sales.leads_notify_email', 'sales@bafo.example', null);

        $this->postJson('/api/app/v1/enterprise-leads', enterpriseLeadBody())->assertCreated();

        Mail::assertQueued(EnterpriseLeadNotificationMail::class, fn (EnterpriseLeadNotificationMail $mail): bool => $mail->hasTo('sales@bafo.example')
            && str_contains($mail->render(), 'الشركة الوطنية للتطوير'));
    });
});

describe('plans', function () {
    it('lists the contact-only enterprise plan last in both scopes', function (ReleaseScope $scope) {
        $this->releaseScope($scope);

        $plans = $this->getJson('/api/app/v1/plans', ['Accept-Language' => 'en'])->assertOk()->json('data');
        $enterprise = end($plans);

        expect($enterprise)->toMatchArray([
            'code' => 'enterprise',
            'name' => 'Enterprise and semi-government',
            'is_contact_only' => true,
            'seats' => null,
            'monthly_price_minor' => null,
            'annual_price_minor' => null,
        ])->and($enterprise['features'][0])->toBe('Custom settings and extra features for your needs')
            ->and(collect($plans)->where('is_contact_only', true)->count())->toBe(1);
    })->with(['core' => [ReleaseScope::Core], 'full' => [ReleaseScope::Full]]);

    it('lists the seat line then the six feature lines on every priced plan', function () {
        $plans = collect($this->getJson('/api/app/v1/plans')->assertOk()->json('data'))->keyBy('code');

        expect($plans['single']['features'])->toBe([
            'مستخدم واحد',
            'حوكمة وشفافية في جميع مراحل التفاوض',
            'مزادات عكسية تقلل التكاليف وترفع الكفاءة',
            'مزايدات تنافسية (تصاعدية) لبيع الأصول والفائض',
            'إدارة وتقييم الموردين بذكاء وسهولة',
            'تقارير فورية تدعم اتخاذ القرار',
            'تواصل مباشر مع جميع الموردين في آن واحد',
        ]);

        foreach (['plus', 'pro', 'enterprise'] as $code) {
            expect(array_slice($plans[$code]['features'], -6))->toBe(array_slice($plans['single']['features'], 1));
        }

        $english = collect($this->getJson('/api/app/v1/plans', ['Accept-Language' => 'en'])->json('data'))->keyBy('code');
        expect($english['pro']['features'][3])->toBe('Competitive (forward) auctions to sell assets and surplus');
    });

    it('keeps the feature lines in sync on every seeder run', function () {
        Plan::query()->where('code', 'plus')->update(['features' => json_encode([['ar' => 'قديم', 'en' => 'Old']])]);

        (new BillingReferenceSeeder)->run();

        expect(Plan::query()->where('code', 'plus')->sole()->features[1]['en'])->toBe('Full governance and transparency across negotiations');
    });

    it('refuses a checkout of the enterprise plan', function () {
        Billing::actingAs(Billing::member());

        $this->postJson('/api/app/v1/billing/checkout/subscription', [
            'plan_id' => Plan::query()->where('code', 'enterprise')->value('public_id'),
            'interval' => 'monthly',
            'return_url' => Billing::RETURN_URL,
        ])->assertUnprocessable()
            ->assertJsonPath('code', 'plan_contact_only')
            ->assertJsonPath('message', 'هذه الباقة بعرض سعر خاص، اطلبوه من صفحة الشركات.');
    });
});
