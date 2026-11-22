<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Where the application disks live: BAFO_STORAGE
|--------------------------------------------------------------------------
|
| local (default)  storage/app/private and storage/app/public: development, the test suite and
|                  the hosted demo.
| s3               every application disk (the default, `local`, `private`, `public`) lives in the
|                  bucket AWS_BUCKET (infra/aws/ENV_CONTRACT.md): private files under the key
|                  prefix `private/`, reached only through the API (FileStorage::download()); public
|                  files (logos, avatars) under `public/`, served by CloudFront at AWS_URL
|                  (https://<api-host>/public). Temporary files (mPDF, imports, exports) stay on the
|                  container's local disk.
|
| Livewire temporary uploads (a Filament FileUpload in the ops panel; none exists today) go to
| LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK, else to the default disk, which is S3 with BAFO_STORAGE=s3.
| Livewire then uploads from the browser straight to the bucket with a presigned PUT: that needs a
| CORS rule on the files bucket for the api host (infra/aws/stacks/data.yml has none). A container
| local disk is no way out: with two or more API tasks and no sticky sessions the upload and the
| form submit land on different tasks. Add the bucket CORS rule before adding a FileUpload.
|
*/

$onS3 = env('BAFO_STORAGE') === 's3';

$s3 = [
    'driver' => 's3',
    // No keys in production: without AWS_ACCESS_KEY_ID and AWS_SECRET_ACCESS_KEY the AWS SDK uses
    // its default provider chain (the ECS task role). Laravel hands the keys to the client only
    // when both are set.
    'key' => env('AWS_ACCESS_KEY_ID'),
    'secret' => env('AWS_SECRET_ACCESS_KEY'),
    'region' => env('AWS_DEFAULT_REGION'),
    'bucket' => env('AWS_BUCKET'),
    'endpoint' => env('AWS_ENDPOINT'),
    'use_path_style_endpoint' => (bool) env('AWS_USE_PATH_STYLE_ENDPOINT', false),
    // The bucket blocks public ACLs and owns every object (ACLs disabled). Objects are never
    // written public: Flysystem always sends a canned ACL, so it is pinned to
    // `bucket-owner-full-control`, the one S3 accepts under every Object Ownership setting.
    // Visibility is never copied from a source object (that would read its ACL).
    'visibility' => 'private',
    'options' => ['ACL' => 'bucket-owner-full-control'],
    'retain_visibility' => false,
    // Downloads stream from S3 to the client instead of being buffered first.
    'stream_reads' => true,
    'throw' => false,
    // A failed S3 call is still answered as `false`, but its cause reaches the logs.
    'report' => true,
];

// Laravel's S3 url() appends the disk root (`public/…`) to the disk `url`. AWS_URL is the base of
// that prefix (https://<api-host>/public, where CloudFront serves `public/*`), so the disk `url`
// is AWS_URL without its trailing `/public`. Empty AWS_URL: `/public/…` on the API host.
$s3PublicUrl = (string) preg_replace('#/public$#', '', rtrim((string) env('AWS_URL', ''), '/'));

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        // No disk is served over signed URLs: private files are streamed by authenticated
        // endpoints only (ARCHITECTURE D11, §4.6).
        'local' => $onS3 ? [...$s3, 'root' => 'private'] : [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

        // Private uploads and generated files (FileStorage, ARCHITECTURE §4.6).
        'private' => $onS3 ? [...$s3, 'root' => 'private'] : [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

        // Logos and avatars under unguessable ULID paths (D11). On S3 they are private objects
        // too; only CloudFront (origin access control) reads the `public/` prefix.
        'public' => $onS3 ? [...$s3, 'root' => 'public', 'url' => $s3PublicUrl] : [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        // The whole bucket (operations only; the application uses the disks above).
        's3' => $s3,

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
