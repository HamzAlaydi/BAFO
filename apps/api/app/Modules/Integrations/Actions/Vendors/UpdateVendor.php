<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Actions\Vendors;

use App\Modules\Integrations\Models\Vendor;
use App\Modules\Integrations\Services\ExternalRefs;
use App\Modules\Integrations\Services\VendorDirectory;
use App\Modules\Integrations\Services\VendorTags;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Actor;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Changes a vendor (app and public `PATCH /vendors/{vendor}`, the public upsert, the import).
 * Only the keys present in `$data` change; `category_ids` and `external_refs`, when present,
 * replace the whole list. The organization link is re-matched when the e-mail or CR changes.
 */
final readonly class UpdateVendor
{
    public function __construct(
        private ExternalRefs $externalRefs,
        private VendorDirectory $directory,
        private VendorTags $tags,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(Vendor $vendor, array $data, Actor $actor): Vendor
    {
        if (isset($data['email']) && is_string($data['email'])) {
            $data['email'] = mb_strtolower(trim($data['email']));
            VendorAttributes::assertEmailFree($vendor->organization_id, $data['email'], $vendor->id);
        }

        try {
            return DB::transaction(function () use ($vendor, $data, $actor): Vendor {
                $vendor = Vendor::query()->lockForUpdate()->findOrFail($vendor->id);
                $vendor->fill(VendorAttributes::only($data));

                if ($vendor->isDirty(['email', 'cr_number'])) {
                    $vendor->linked_organization_id = $this->directory
                        ->matchOrganization($vendor->organization_id, $vendor->email, $vendor->cr_number)?->id;
                }

                $vendor->save();
                $changes = AuditLogger::diff($vendor);

                if (array_key_exists('category_ids', $data) && is_array($data['category_ids'])) {
                    $sync = $vendor->categories()->sync($data['category_ids']);

                    if ($sync['attached'] !== [] || $sync['detached'] !== []) {
                        $changes['categories'] = ['from' => null, 'to' => $data['category_ids']];
                    }
                }

                if (array_key_exists('external_refs', $data) && is_array($data['external_refs'])) {
                    /** @var list<array{system: string, type: string, id: string, number?: string|null, url?: string|null}> $refs */
                    $refs = $data['external_refs'];
                    $this->externalRefs->sync($vendor, $vendor->organization_id, $refs, $actor->apiClientId);
                }

                // FEEDBACK_R1 §10.2: `tag_ids` replaces the tags; `new_tags` adds to them.
                if (array_key_exists('tag_ids', $data) || array_key_exists('new_tags', $data)) {
                    $ids = array_key_exists('tag_ids', $data)
                        ? self::ints($data['tag_ids'])
                        : $vendor->tags()->pluck('vendor_tags.id')->map(static fn (mixed $id): int => (int) $id)->all();
                    $before = $vendor->tags()->pluck('vendor_tags.id')->map(static fn (mixed $id): int => (int) $id)->sort()->values()->all();
                    $after = $this->tags->sync($vendor, $ids, self::strings($data['new_tags'] ?? []));
                    sort($after);

                    if ($before !== $after) {
                        $changes['tags'] = ['from' => $before, 'to' => $after];
                    }
                }

                if ($changes !== []) {
                    AuditLogger::log('vendor.updated', $vendor, $changes, actor: $actor);
                }

                return $vendor;
            });
        } catch (UniqueConstraintViolationException) {
            throw VendorAttributes::emailTaken(null);
        }
    }

    /**
     * @return list<int>
     */
    private static function ints(mixed $values): array
    {
        return is_array($values) ? array_values(array_map(static fn (mixed $id): int => (int) $id, $values)) : [];
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $values): array
    {
        return is_array($values) ? array_values(array_filter($values, 'is_string')) : [];
    }
}
