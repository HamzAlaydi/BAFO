<?php

declare(strict_types=1);

use App\Support\Files\FilePurpose;
use App\Support\Files\FileStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\Platform\EnvConfig;
use Tests\Support\Platform\InMemoryS3;

/*
|--------------------------------------------------------------------------
| FileStorage on S3 (BAFO_STORAGE=s3, infra/aws/ENV_CONTRACT.md)
|--------------------------------------------------------------------------
|
| The real disks of config/filesystems.php against an in-memory S3 (the AWS SDK handler is
| replaced, so requests are built, validated and signed but never leave the process).
|
*/

beforeEach(function () {
    $this->s3 = new InMemoryS3;

    $disks = EnvConfig::load('config/filesystems.php', [
        'BAFO_STORAGE' => 's3',
        'AWS_DEFAULT_REGION' => 'eu-central-1',
        'AWS_BUCKET' => 'bafo-prod-files',
        'AWS_URL' => 'https://api.bafo.test/public',
        'AWS_ENDPOINT' => null,
    ])['disks'];

    foreach (['local', 'private', 'public'] as $disk) {
        // Throw-away keys so requests are signed without looking for real credentials.
        config()->set("filesystems.disks.{$disk}", [...$disks[$disk], 'key' => 'test', 'secret' => 'test', 'handler' => $this->s3]);
    }

    Storage::forgetDisk(['local', 'private', 'public']);
    $this->travelTo(now()->setDate(2026, 11, 22));
});

it('writes generated files under private/ without a public ACL', function () {
    $file = app(FileStorage::class)->storeContents('%PDF-1.4 invoice', 'invoice.pdf', 'application/pdf', FilePurpose::InvoicePdf, 7);

    $put = $this->s3->calls('PutObject');

    expect($file->disk)->toBe('private')
        ->and($file->path)->toBe("invoice_pdf/2026/11/{$file->public_id}.pdf")
        ->and($put)->toHaveCount(1)
        ->and($put[0]['args']['Bucket'])->toBe('bafo-prod-files')
        ->and($put[0]['args']['Key'])->toBe("private/invoice_pdf/2026/11/{$file->public_id}.pdf")
        ->and($put[0]['args']['ACL'])->toBe('bucket-owner-full-control')
        ->and($put[0]['request']?->getHeaderLine('x-amz-acl'))->toBe('bucket-owner-full-control')
        ->and($this->s3->objects["private/invoice_pdf/2026/11/{$file->public_id}.pdf"])->toBe('%PDF-1.4 invoice');
});

it('uploads a public logo under public/ (still a private object) and links it through CloudFront', function () {
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', true);
    $upload = UploadedFile::fake()->createWithContent('logo.png', (string) $png);

    $file = app(FileStorage::class)->store($upload, FilePurpose::OrganizationLogo, 7, 3);
    $put = $this->s3->calls('PutObject');

    expect($file->disk)->toBe('public')
        ->and($put[0]['args']['Key'])->toBe("public/organization_logo/2026/11/{$file->public_id}.png")
        ->and($put[0]['args']['ACL'])->toBe('bucket-owner-full-control')
        ->and($put[0]['args']['ContentType'] ?? null)->toBe('image/png')
        ->and(app(FileStorage::class)->publicUrl($file))->toBe("https://api.bafo.test/public/organization_logo/2026/11/{$file->public_id}.png");
});

it('streams a private download from S3 with its name and headers', function () {
    $storage = app(FileStorage::class);
    $file = $storage->storeContents('a,b'."\n".'1,2', 'تقرير.csv', 'text/csv', FilePurpose::Export, 7);

    $response = $storage->download($file);

    ob_start();
    $response->sendContent();
    $body = (string) ob_get_clean();

    expect($body)->toBe("a,b\n1,2")
        ->and($response->headers->get('Content-Type'))->toBe('text/csv')
        ->and($response->headers->get('Content-Length'))->toBe('7')
        ->and($response->headers->get('Content-Disposition'))->toContain("filename*=utf-8''".rawurlencode('تقرير.csv'))
        ->and(collect($this->s3->calls('GetObject'))->pluck('args.Key')->all())->toBe(["private/export/2026/11/{$file->public_id}.csv"]);
});

it('answers 404 when the object is missing', function () {
    $storage = app(FileStorage::class);
    $file = $storage->storeContents('x', 'x.csv', 'text/csv', FilePurpose::Export, 7);
    $this->s3->objects = [];

    $storage->download($file);
})->throws(NotFoundHttpException::class);

it('reads a stored file back as a stream (imports copy it to a local temporary file)', function () {
    $file = app(FileStorage::class)->storeContents("name\nAcme", 'vendors.csv', 'text/csv', FilePurpose::ImportSource, 7);

    $stream = Storage::disk($file->disk)->readStream($file->path);

    expect(is_resource($stream))->toBeTrue()
        ->and(stream_get_contents($stream))->toBe("name\nAcme");
});

it('deletes the object with the row', function () {
    $storage = app(FileStorage::class);
    $file = $storage->storeContents('x', 'x.csv', 'text/csv', FilePurpose::Export, 7);

    $storage->delete($file);

    expect(collect($this->s3->calls('DeleteObject'))->pluck('args.Key')->all())->toBe(["private/export/2026/11/{$file->public_id}.csv"])
        ->and($this->s3->objects)->toBe([]);
});

it('keeps the default disk on S3 too', function () {
    Storage::put('probe.txt', 'ok');

    expect(collect($this->s3->calls('PutObject'))->pluck('args.Key')->all())->toBe(['private/probe.txt']);
});
