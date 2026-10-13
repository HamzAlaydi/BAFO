<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Http\Controllers\AppV1;

use App\Modules\Identity\Enums\Permission;
use App\Modules\Identity\Models\User;
use App\Modules\Integrations\Actions\Imports\StartVendorImport;
use App\Modules\Integrations\Enums\ExportFormat;
use App\Modules\Integrations\Enums\ImportMode;
use App\Modules\Integrations\Enums\ImportType;
use App\Modules\Integrations\Http\Concerns\ResolvesTenant;
use App\Modules\Integrations\Http\Resources\ImportJobResource;
use App\Modules\Integrations\Models\ImportJob;
use App\Modules\Integrations\Models\Vendor;
use App\Modules\Integrations\Services\Imports\SupplierBookTemplate;
use App\Support\Auth\CurrentActor;
use App\Support\Exceptions\ApiException;
use App\Support\Http\Controllers\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * The supplier book import (FEEDBACK_R1 §10.4, item 21's practical path), `feature:supplier_import`
 * and VendorPolicy `create` (`competitions.create`). It reuses the ImportJob machinery of
 * ARCHITECTURE §14.7 (`type = vendors`); the full ERP template stays under
 * `/integrations/imports` and `csv_import_export`.
 *
 *   GET  /vendors/imports/template?format=csv|xlsx
 *   POST /vendors/imports              multipart `file`, `mode = validate|commit` → 202 ImportJob
 *   GET  /vendors/imports/{job}
 */
final class SupplierImportController extends ApiController
{
    use ResolvesTenant;

    public function template(Request $request, SupplierBookTemplate $template): Response
    {
        $this->authorize('create', Vendor::class);

        $format = ExportFormat::from((string) ($request->validate([
            'format' => ['sometimes', 'string', Rule::enum(ExportFormat::class)],
        ])['format'] ?? ExportFormat::Csv->value));

        return new Response($template->build($format), 200, [
            'Content-Type' => $format === ExportFormat::Xlsx
                ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
                : 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="suppliers-import-template.'.$format->value.'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function store(Request $request, StartVendorImport $start): JsonResponse
    {
        $this->authorize('create', Vendor::class);

        $data = $request->validate([
            'file' => ['required', 'file'],
            'mode' => ['required', 'string', Rule::enum(ImportMode::class)],
        ], [], [
            'file' => self::trans('integrations.attributes.file'),
            'mode' => self::trans('integrations.attributes.mode'),
        ]);

        /** @var UploadedFile $file */
        $file = $data['file'];

        $job = $start->handle($this->organization($request), $file, ImportType::Vendors, ImportMode::from((string) $data['mode']), CurrentActor::get());

        return $this->ok(new ImportJobResource($job->refresh()), status: 202);
    }

    public function show(Request $request, ImportJob $job): JsonResponse
    {
        $user = $request->user();

        // Another organization's job does not exist for the caller (404).
        if (! $user instanceof User || $user->membership?->organization_id !== $job->organization_id) {
            throw new ApiException('not_found', status: 404);
        }

        if (! $user->hasPermission(Permission::CompetitionsCreate)) {
            throw new ApiException('forbidden', status: 403);
        }

        return $this->ok(new ImportJobResource($job));
    }

    private static function trans(string $key): string
    {
        $value = __($key);

        return is_string($value) ? $value : $key;
    }
}
