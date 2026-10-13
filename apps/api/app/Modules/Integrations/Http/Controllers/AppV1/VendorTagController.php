<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Http\Controllers\AppV1;

use App\Modules\Integrations\Enums\VendorStatus;
use App\Modules\Integrations\Http\Concerns\ResolvesTenant;
use App\Modules\Integrations\Http\Resources\VendorTagResource;
use App\Modules\Integrations\Models\VendorTag;
use App\Modules\Integrations\Services\VendorTags;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\CurrentActor;
use App\Support\Http\Controllers\ApiController;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The supplier book's tags (FEEDBACK_R1 §10.2), `feature:vendor_directory`:
 *
 *   GET    /vendor-tags          [VendorTag] by name, at most 200
 *   POST   /vendor-tags          {name}: 201; 422 on a name taken (case-insensitive), 422 `vendor_tag_limit_reached`
 *   PATCH  /vendor-tags/{tag}    {name}
 *   DELETE /vendor-tags/{tag}    204, detaches it from every vendor
 */
final class VendorTagController extends ApiController
{
    use ResolvesTenant;

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', VendorTag::class);

        $tags = VendorTag::query()
            ->where('organization_id', $this->organization($request)->id)
            ->withCount(['vendors' => static fn (Builder $q) => $q->where('vendors.status', '!=', VendorStatus::Archived->value)])
            ->orderBy('name')
            ->limit(VendorTag::MAX_PER_ORGANIZATION)
            ->get();

        return $this->ok(VendorTagResource::collection($tags));
    }

    public function store(Request $request, VendorTags $tags): JsonResponse
    {
        $this->authorize('create', VendorTag::class);

        $name = $this->validatedName($request);
        $organizationId = $this->organization($request)->id;

        if ($tags->find($organizationId, $name) !== null) {
            throw VendorTags::nameTaken();
        }

        $tag = DB::transaction(static function () use ($tags, $organizationId, $name): VendorTag {
            $tag = $tags->findOrCreate($organizationId, $name);
            AuditLogger::log('vendor_tag.created', $tag, meta: ['name' => $tag->name], actor: CurrentActor::get(), organizationId: $organizationId);

            return $tag;
        });

        return $this->created(new VendorTagResource($tag));
    }

    public function update(Request $request, VendorTag $tag, VendorTags $tags): JsonResponse
    {
        $this->authorize('update', $tag);

        $name = $this->validatedName($request);
        $other = $tags->find($tag->organization_id, $name);

        if ($other !== null && $other->id !== $tag->id) {
            throw VendorTags::nameTaken();
        }

        $from = $tag->name;
        $tag->forceFill(['name' => $name])->save();
        AuditLogger::log('vendor_tag.updated', $tag, ['name' => ['from' => $from, 'to' => $name]], actor: CurrentActor::get(), organizationId: $tag->organization_id);

        return $this->ok(new VendorTagResource($tag));
    }

    public function destroy(VendorTag $tag): JsonResponse
    {
        $this->authorize('delete', $tag);

        DB::transaction(static function () use ($tag): void {
            AuditLogger::log('vendor_tag.deleted', $tag, meta: ['name' => $tag->name], actor: CurrentActor::get(), organizationId: $tag->organization_id);
            $tag->delete();
        });

        return $this->noContent();
    }

    private function validatedName(Request $request): string
    {
        $data = $request->validate(
            ['name' => ['required', 'string', 'min:1', 'max:60']],
            [],
            ['name' => self::trans('integrations.attributes.tag_name')],
        );

        $name = VendorTags::normalize((string) $data['name']);

        if ($name === '') {
            $message = __('validation.required', ['attribute' => self::trans('integrations.attributes.tag_name')]);

            throw ValidationException::withMessages(['name' => [is_string($message) ? $message : 'required']]);
        }

        return $name;
    }

    private static function trans(string $key): string
    {
        $value = __($key);

        return is_string($value) ? $value : $key;
    }
}
