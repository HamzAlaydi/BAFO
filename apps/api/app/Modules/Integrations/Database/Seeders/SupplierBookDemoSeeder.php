<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Database\Seeders;

use App\Modules\Catalog\Models\Category;
use App\Modules\Identity\Models\Organization;
use App\Modules\Identity\Models\User;
use App\Modules\Integrations\Actions\Vendors\CreateVendor;
use App\Modules\Integrations\Enums\VendorSource;
use App\Modules\Integrations\Models\Vendor;
use App\Modules\Integrations\Services\VendorTags;
use App\Support\Auth\Actor;
use Database\Seeders\DemoSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Log;

/**
 * Issuer Co's supplier book (FEEDBACK_R1 §19.4, items 10 and 23): the tags «كهرباء», «تقنية»
 * and «مقاولات», and eight suppliers with their specialties (platform categories) and tags.
 * Idempotent: existing suppliers (by e-mail) are reused and only get the missing tags and
 * categories. Run by IntegrationsDemoSeeder and by `demo:ensure`.
 */
final class SupplierBookDemoSeeder extends Seeder
{
    /**
     * e-mail => [name, contact, phone, category codes, tags]. The first four are the demo
     * organizations and Al Ofoq of IntegrationsDemoSeeder.
     *
     * @var array<string, array{0: string, 1: string|null, 2: string|null, 3: list<string>, 4: list<string>}>
     */
    public const array SUPPLIERS = [
        'supplier-a.owner@demo.bafo.test' => ['مورد أ التجريبي', 'أحمد مورد أ', '+966501110001', ['it_hardware'], ['تقنية']],
        'supplier-b.owner@demo.bafo.test' => ['مورد ب التجريبي', 'فهد مورد ب', '+966501110002', ['facility_management'], ['كهرباء']],
        'supplier-c.owner@demo.bafo.test' => ['مورد ج التجريبي', 'ريم مورد ج', '+966501110003', ['it_hardware', 'software_services'], ['تقنية']],
        'sales@ofoq.demo.bafo.test' => ['مؤسسة الأفق للتوريدات', null, null, ['office_supplies'], ['تقنية']],
        'info@noor-electric.demo.bafo.test' => ['شركة النور للأعمال الكهربائية', 'سلمان القحطاني', '+966501110005', ['construction', 'facility_management'], ['كهرباء', 'مقاولات']],
        'sales@watan-build.demo.bafo.test' => ['مؤسسة الوطن للمقاولات', 'عبدالله الشهري', '+966501110006', ['construction'], ['مقاولات']],
        'contact@qimma-net.demo.bafo.test' => ['شركة القمة للشبكات', 'نوف الدوسري', '+966501110007', ['it_hardware'], ['تقنية', 'كهرباء']],
        'orders@saqr-maint.demo.bafo.test' => ['مؤسسة الصقر للصيانة', 'ماجد العتيبي', '+966501110008', ['facility_management'], ['كهرباء']],
    ];

    public function run(CreateVendor $create, VendorTags $tags): void
    {
        $issuer = Organization::query()->where('cr_number', DemoSeeder::ORGANIZATIONS['issuer']['cr_number'])->first();
        $owner = User::query()->with('membership')->where('email', DemoSeeder::user('issuer.owner')['email'])->first();

        if ($issuer === null || $owner === null) {
            Log::warning('SupplierBookDemoSeeder: Issuer Co not found (run IdentityDemoSeeder first); skipped.');

            return;
        }

        $actor = Actor::forUser($owner);
        $categories = Category::query()->pluck('id', 'code')->all();

        foreach (self::SUPPLIERS as $email => [$name, $contact, $phone, $codes, $tagNames]) {
            $categoryIds = array_values(array_filter(array_map(static fn (string $code): ?int => isset($categories[$code]) ? (int) $categories[$code] : null, $codes)));

            $vendor = Vendor::query()->where('organization_id', $issuer->id)->where('email', $email)->first()
                ?? $create->handle($issuer, [
                    'name' => $name,
                    'email' => $email,
                    'contact_name' => $contact,
                    'phone' => $phone,
                    'city' => 'الرياض',
                    'category_ids' => $categoryIds,
                ], VendorSource::Web, $actor);

            $vendor->categories()->syncWithoutDetaching($categoryIds);
            $existing = $vendor->tags()->pluck('vendor_tags.id')->map(static fn (mixed $id): int => (int) $id)->all();
            $tags->sync($vendor, $existing, $tagNames);
        }
    }
}
