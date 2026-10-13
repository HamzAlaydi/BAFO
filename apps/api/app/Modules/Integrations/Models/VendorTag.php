<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Models;

use App\Modules\Identity\Models\Organization;
use App\Support\Database\Concerns\HasPublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * An issuer's own free tag for its supplier book (FEEDBACK_R1 §10, `vendor_tags`): «مقاولات
 * كهربائية», «تقنية». Unique per organisation regardless of case; at most 200 per organisation
 * and 20 per vendor.
 *
 * @property int $id
 * @property string $public_id
 * @property int $organization_id
 * @property string $name
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class VendorTag extends Model
{
    use HasPublicId;

    public const int MAX_PER_ORGANIZATION = 200;

    public const int MAX_PER_VENDOR = 20;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'organization_id',
        'name',
    ];

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return BelongsToMany<Vendor, $this>
     */
    public function vendors(): BelongsToMany
    {
        return $this->belongsToMany(Vendor::class, 'vendor_tag');
    }
}
