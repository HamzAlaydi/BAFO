<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Services;

use App\Modules\Integrations\Models\Vendor;
use App\Modules\Integrations\Models\VendorTag;
use App\Support\Exceptions\ApiException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The supplier book's tags (FEEDBACK_R1 §10.2): find-or-create by name (case-insensitive per
 * organisation), the limits (200 per organisation, 20 per vendor: 422 `vendor_tag_limit_reached`)
 * and the vendor ↔ tag sync.
 */
final class VendorTags
{
    public static function normalize(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }

    public function find(int $organizationId, string $name): ?VendorTag
    {
        return VendorTag::query()
            ->where('organization_id', $organizationId)
            ->whereRaw('lower(name) = lower(?)', [self::normalize($name)])
            ->first();
    }

    /**
     * The tag with this name, created when missing.
     *
     * @throws ApiException vendor_tag_limit_reached
     */
    public function findOrCreate(int $organizationId, string $name): VendorTag
    {
        $name = self::normalize($name);
        $existing = $this->find($organizationId, $name);

        if ($existing !== null) {
            return $existing;
        }

        $this->assertRoom($organizationId);

        return VendorTag::query()->create(['organization_id' => $organizationId, 'name' => $name]);
    }

    /**
     * @throws ApiException vendor_tag_limit_reached
     */
    public function assertRoom(int $organizationId, int $adding = 1): void
    {
        $count = VendorTag::query()->where('organization_id', $organizationId)->count();

        if ($count + $adding > VendorTag::MAX_PER_ORGANIZATION) {
            throw self::limitReached(VendorTag::MAX_PER_ORGANIZATION);
        }
    }

    /**
     * Replaces the vendor's tags with `$tagIds` (internal ids of the vendor's organisation) plus
     * `$newNames` (created when missing).
     *
     * @param  list<int>  $tagIds
     * @param  list<string>  $newNames
     * @return list<int> the tag ids now on the vendor
     */
    public function sync(Vendor $vendor, array $tagIds, array $newNames): array
    {
        $ids = $tagIds;

        foreach ($newNames as $name) {
            if (self::normalize($name) !== '') {
                $ids[] = $this->findOrCreate($vendor->organization_id, $name)->id;
            }
        }

        $ids = array_values(array_unique($ids));

        if (count($ids) > VendorTag::MAX_PER_VENDOR) {
            throw self::limitReached(VendorTag::MAX_PER_VENDOR);
        }

        DB::table('vendor_tag')->where('vendor_id', $vendor->id)->whereNotIn('vendor_tag_id', $ids)->delete();
        $present = DB::table('vendor_tag')->where('vendor_id', $vendor->id)->pluck('vendor_tag_id')->map(static fn (mixed $id): int => (int) $id)->all();
        $now = now();

        foreach (array_diff($ids, $present) as $id) {
            DB::table('vendor_tag')->insert(['vendor_id' => $vendor->id, 'vendor_tag_id' => $id, 'created_at' => $now]);
        }

        $vendor->unsetRelation('tags');

        return $ids;
    }

    public static function limitReached(int $max): ApiException
    {
        $message = __('integrations.errors.vendor_tag_limit_reached', ['max' => $max]);

        return new ApiException(
            errorCode: 'vendor_tag_limit_reached',
            messageKey: 'integrations.errors.vendor_tag_limit_reached',
            status: 422,
            errors: ['tags' => [is_string($message) ? $message : 'vendor_tag_limit_reached']],
            replace: ['max' => $max],
            details: ['max' => $max],
        );
    }

    /**
     * A name already used by another tag of the organisation (422 on `name`).
     */
    public static function nameTaken(): ValidationException
    {
        $message = __('integrations.validation.tag_name_taken');

        return ValidationException::withMessages(['name' => [is_string($message) ? $message : 'tag_name_taken']]);
    }
}
