<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Http\Resources;

use App\Modules\Integrations\Models\VendorTag;
use App\Support\Http\Iso;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * `VendorTag` (FEEDBACK_R1 §10.2): `{id, name, vendors_count, created_at}`. `vendors_count`
 * counts the vendors that are not archived.
 *
 * @mixin VendorTag
 */
final class VendorTagResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $count = $this->getAttribute('vendors_count');

        return [
            'id' => $this->public_id,
            'name' => $this->name,
            'vendors_count' => is_numeric($count) ? (int) $count : $this->vendors()->where('status', '!=', 'archived')->count(),
            'created_at' => Iso::format($this->created_at),
        ];
    }
}
