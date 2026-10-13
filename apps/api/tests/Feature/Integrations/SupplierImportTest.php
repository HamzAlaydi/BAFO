<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Category;
use App\Modules\Identity\Enums\OrgRole;
use App\Modules\Integrations\Enums\ImportMode;
use App\Modules\Integrations\Enums\JobStatus;
use App\Modules\Integrations\Enums\VendorSource;
use App\Modules\Integrations\Models\ImportJob;
use App\Modules\Integrations\Models\Vendor;
use App\Modules\Integrations\Models\VendorTag;
use App\Modules\Integrations\Services\Spreadsheets\SpreadsheetReader;
use App\Support\Features\ReleaseScope;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\Integrations\IntegrationsFixtures;

/*
|--------------------------------------------------------------------------
| Supplier book import (FEEDBACK_R1 §10.4, item 21's practical path)
|--------------------------------------------------------------------------
|
| A simple CSV/XLSX template (name, email, phone, contact_name, categories, tags, cr_number,
| city, notes) in core under `supplier_import`, for every member who creates competitions.
| Arabic headers work, categories by code or name, tags created when missing, local phones
| normalised, upsert by e-mail.
|
*/

const SUPPLIER_IMPORT_HEADER = 'name,email,phone,contact_name,categories,tags,cr_number,city,notes';

beforeEach(function () {
    Storage::fake('private');
    Category::factory()->create(['code' => 'electrical', 'name' => ['ar' => 'أعمال كهربائية', 'en' => 'Electrical works']]);
    Category::factory()->create(['code' => 'it_hardware', 'name' => ['ar' => 'أجهزة الحاسب', 'en' => 'IT hardware']]);
    [$this->organization, $this->user] = IntegrationsFixtures::signIn(OrgRole::Member, apiEnabled: false);
    $this->releaseScope(ReleaseScope::Core);
});

function supplierCsv(array $lines, string $header = SUPPLIER_IMPORT_HEADER): UploadedFile
{
    return UploadedFile::fake()->createWithContent('suppliers.csv', "\xEF\xBB\xBF".$header."\n".implode("\n", $lines)."\n");
}

function supplierImport(UploadedFile $file, ImportMode $mode): TestResponse
{
    return test()->post('/api/app/v1/vendors/imports', ['file' => $file, 'mode' => $mode->value], ['Accept' => 'application/json']);
}

it('downloads the supplier book template in core', function () {
    $this->get('/api/app/v1/vendors/imports/template?format=csv')
        ->assertOk()
        ->assertHeader('Content-Disposition', 'attachment; filename="suppliers-import-template.csv"')
        ->assertSeeText(SUPPLIER_IMPORT_HEADER, false);

    $bytes = $this->get('/api/app/v1/vendors/imports/template?format=xlsx')->assertOk()->getContent();
    $path = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
    file_put_contents($path, $bytes);
    $rows = iterator_to_array((new SpreadsheetReader)->rows($path, 'xlsx', ['name', 'email']));
    unlink($path);

    expect(array_values($rows)[0])->toBe(explode(',', SUPPLIER_IMPORT_HEADER));
});

it('validates, then commits with tags, categories by code or name and normalised phones', function () {
    $file = fn () => supplierCsv([
        'شركة النور,Sales@AlNoor.sa,0551234567,سلمان,electrical;أجهزة الحاسب,كهرباء;مقاولات,1010987654,الرياض,مورد معتمد',
        'شركة الضياء,info@aldiya.sa,551234568,,Electrical works,كهرباء,,,',
        'بلا بريد,,,,,,,,',
        'فئة مجهولة,x@example.sa,,,unknown_category,,,,',
        'جوال خاطئ,y@example.sa,12345,,,,,,',
    ]);

    supplierImport($file(), ImportMode::Validate)->assertStatus(202);
    $job = ImportJob::query()->sole();

    expect($job->status)->toBe(JobStatus::Completed)
        ->and($job->valid_rows)->toBe(2)
        ->and($job->error_rows)->toBe(3)
        ->and(collect($job->errors_preview)->map(fn (array $e) => $e['row'].':'.$e['column'].':'.$e['code'])->all())->toBe([
            '4:email:required',
            '5:categories:unknown_category',
            '6:phone:invalid_format',
        ])
        ->and(Vendor::query()->count())->toBe(0);

    $this->getJson("/api/app/v1/vendors/imports/{$job->public_id}")->assertOk()->assertJsonPath('data.status', 'completed');

    supplierImport($file(), ImportMode::Commit)->assertStatus(202);

    $noor = Vendor::query()->where('email', 'sales@alnoor.sa')->sole();
    $diya = Vendor::query()->where('email', 'info@aldiya.sa')->sole();

    expect($noor->source)->toBe(VendorSource::Import)
        ->and($noor->phone)->toBe('+966551234567')
        ->and($noor->contact_name)->toBe('سلمان')
        ->and($noor->notes)->toBe('مورد معتمد')
        ->and($noor->categories()->pluck('code')->sort()->values()->all())->toBe(['electrical', 'it_hardware'])
        ->and($noor->tags()->pluck('name')->all())->toBe(['كهرباء', 'مقاولات'])
        ->and($diya->phone)->toBe('+966551234568')
        ->and($diya->categories()->pluck('code')->all())->toBe(['electrical'])
        ->and($diya->tags()->pluck('name')->all())->toBe(['كهرباء'])
        ->and(VendorTag::query()->where('organization_id', $this->organization->id)->count())->toBe(2);
});

it('accepts Arabic headers and updates existing suppliers by e-mail, adding tags', function () {
    $existing = Vendor::factory()->create(['organization_id' => $this->organization->id, 'email' => 'sales@alnoor.sa', 'name' => 'قديم']);
    $tag = VendorTag::query()->create(['organization_id' => $this->organization->id, 'name' => 'قديم']);
    $existing->tags()->attach($tag->id, ['created_at' => now()]);

    supplierImport(supplierCsv([
        'شركة النور المحدّثة,sales@alnoor.sa,+966551234567,تقنية',
    ], 'اسم المورد,البريد الإلكتروني,الجوال,الوسوم'), ImportMode::Commit)->assertStatus(202);

    $existing->refresh();

    expect(Vendor::query()->count())->toBe(1)
        ->and($existing->name)->toBe('شركة النور المحدّثة')
        ->and($existing->tags()->pluck('name')->all())->toBe(['تقنية', 'قديم'])
        ->and(ImportJob::query()->sole()->updated_rows)->toBe(1);
});

it('lets a member without integrations.manage import, and hides another organisation\'s job', function () {
    supplierImport(supplierCsv(['أ,a@example.sa,,,,,,,']), ImportMode::Validate)->assertStatus(202);
    $job = ImportJob::query()->sole();

    IntegrationsFixtures::signIn(OrgRole::Member);
    $this->getJson("/api/app/v1/vendors/imports/{$job->public_id}")->assertNotFound();
});

it('stays separate from the full ERP import of csv_import_export', function () {
    $this->get('/api/app/v1/integrations/imports/templates/vendors?format=csv')->assertNotFound()->assertJsonPath('details.feature', 'csv_import_export');
});
