<?php

declare(strict_types=1);

namespace App\Modules\Competitions\Actions;

use App\Modules\Competitions\Models\Competition;
use App\Modules\Competitions\Models\Invitation;
use App\Modules\Integrations\Enums\VendorStatus;
use App\Modules\Integrations\Models\Vendor;
use App\Support\Auth\Actor;
use App\Support\Exceptions\ApiException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * `POST /competitions/{competition}/invitations/from-vendors` (FEEDBACK_R1 §10.2, items 10 and
 * 23): "invite this group" in one click.
 *
 * - Expansion: the union of the issuer's vendors (not archived) matching any given vendor, tag
 *   or category, by name, at most 200.
 * - Skipping: unlike `POST …/invitations`, rows that would fail (`invitation_duplicate`,
 *   `vendor_blocked`, `cannot_invite_own_organization`) are skipped and reported, not fatal.
 * - Creation: through InviteParticipants with `vendor_id` rows, so every other rule (cutoff,
 *   participant cap, sponsorship) applies unchanged.
 *
 * Nothing left to invite is 422 `no_vendors_matched`.
 */
final readonly class InviteFromVendors
{
    private const int MAX_VENDORS = 200;

    /**
     * Item codes that skip a vendor instead of failing the call.
     *
     * @var list<string>
     */
    private const array SKIPPABLE = ['invitation_duplicate', 'vendor_blocked', 'cannot_invite_own_organization', 'vendor_not_found'];

    public function __construct(private InviteParticipants $invite) {}

    /**
     * @param  list<int>  $vendorIds
     * @param  list<int>  $tagIds
     * @param  list<int>  $categoryIds
     * @return array{invitations: Collection<int, Invitation>, skipped: list<array{vendor_id: string, email: string, code: string}>}
     */
    public function handle(Competition $competition, array $vendorIds, array $tagIds, array $categoryIds, bool $sponsored, Actor $actor): array
    {
        $vendors = $this->expand($competition->organization_id, $vendorIds, $tagIds, $categoryIds);
        $skipped = [];

        // InviteParticipants is all or nothing: drop the rows it reports and try again. Every
        // pass removes at least one row, and a row-free pass ends the loop.
        while ($vendors->isNotEmpty()) {
            $rows = $vendors->values()->map(static fn (Vendor $vendor): array => [
                'vendor_id' => $vendor->id,
                'sponsored' => $sponsored,
            ])->all();

            try {
                return ['invitations' => $this->invite->handle($competition, $rows, $actor), 'skipped' => $skipped];
            } catch (ApiException $exception) {
                $codes = $exception->details['item_codes'] ?? null;

                if ($exception->errorCode !== 'validation_failed' || ! is_array($codes) || $codes === []) {
                    throw $exception;
                }

                $ordered = $vendors->values();
                $drop = [];

                foreach ($codes as $path => $code) {
                    if (! is_string($code) || ! in_array($code, self::SKIPPABLE, true)
                        || preg_match('/^invitations\.(\d+)\./', (string) $path, $match) !== 1) {
                        throw $exception;
                    }

                    $vendor = $ordered->get((int) $match[1]);

                    if ($vendor instanceof Vendor) {
                        $skipped[] = ['vendor_id' => $vendor->public_id, 'email' => $vendor->email, 'code' => $code];
                        $drop[] = $vendor->id;
                    }
                }

                $vendors = $vendors->reject(static fn (Vendor $vendor): bool => in_array($vendor->id, $drop, true));
            }
        }

        throw new ApiException(
            errorCode: 'no_vendors_matched',
            messageKey: 'competitions.errors.no_vendors_matched',
            status: 422,
            details: ['skipped' => $skipped],
        );
    }

    /**
     * @param  list<int>  $vendorIds
     * @param  list<int>  $tagIds
     * @param  list<int>  $categoryIds
     * @return Collection<int, Vendor>
     */
    private function expand(int $organizationId, array $vendorIds, array $tagIds, array $categoryIds): Collection
    {
        return Vendor::query()
            ->where('organization_id', $organizationId)
            ->where('status', '!=', VendorStatus::Archived->value)
            ->where(static function (Builder $query) use ($vendorIds, $tagIds, $categoryIds): void {
                $query->whereRaw('false');

                if ($vendorIds !== []) {
                    $query->orWhereIn('id', $vendorIds);
                }

                if ($tagIds !== []) {
                    $query->orWhereHas('tags', static fn (Builder $q) => $q->whereIn('vendor_tags.id', $tagIds));
                }

                if ($categoryIds !== []) {
                    $query->orWhereHas('categories', static fn (Builder $q) => $q->whereIn('categories.id', $categoryIds));
                }
            })
            ->orderBy('name')
            ->orderBy('id')
            ->limit(self::MAX_VENDORS)
            ->get();
    }
}
