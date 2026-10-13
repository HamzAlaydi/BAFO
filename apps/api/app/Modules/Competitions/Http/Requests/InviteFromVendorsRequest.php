<?php

declare(strict_types=1);

namespace App\Modules\Competitions\Http\Requests;

use App\Modules\Catalog\Models\Category;
use App\Modules\Competitions\Models\Competition;
use App\Modules\Integrations\Models\Vendor;
use App\Modules\Integrations\Models\VendorTag;
use App\Support\Features\Feature;
use App\Support\Features\FeatureFlags;
use App\Support\Features\FeatureRefusals;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * `POST /competitions/{competition}/invitations/from-vendors` (FEEDBACK_R1 §10.2): `vendor_ids[]`,
 * `tag_ids[]`, `category_ids[]` (public ids; at least one non-empty) and `sponsored` (only while
 * `sponsorship` is on). Ids that are not the issuer's own simply match nothing.
 */
final class InviteFromVendorsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'vendor_ids' => ['required_without_all:tag_ids,category_ids', 'array', 'max:200'],
            'vendor_ids.*' => ['string', 'max:26'],
            'tag_ids' => ['required_without_all:vendor_ids,category_ids', 'array', 'max:50'],
            'tag_ids.*' => ['string', 'max:26'],
            'category_ids' => ['required_without_all:vendor_ids,tag_ids', 'array', 'max:50'],
            'category_ids.*' => ['string', 'max:26'],
            'sponsored' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->boolean('sponsored') && ! app(FeatureFlags::class)->enabled(Feature::Sponsorship)) {
                    FeatureRefusals::refuseField($validator, 'sponsored');
                }
            },
        ];
    }

    /**
     * @return list<int>
     */
    public function vendorIds(Competition $competition): array
    {
        return self::internal(Vendor::query()->where('organization_id', $competition->organization_id), $this->list('vendor_ids'));
    }

    /**
     * @return list<int>
     */
    public function tagIds(Competition $competition): array
    {
        return self::internal(VendorTag::query()->where('organization_id', $competition->organization_id), $this->list('tag_ids'));
    }

    /**
     * @return list<int>
     */
    public function categoryIds(): array
    {
        return self::internal(Category::query(), $this->list('category_ids'));
    }

    public function sponsored(): bool
    {
        return $this->boolean('sponsored');
    }

    /**
     * @return list<string>
     */
    private function list(string $key): array
    {
        $values = $this->validated($key, []);

        return is_array($values) ? array_values(array_map(static fn (mixed $id): string => strtolower((string) $id), $values)) : [];
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<*>  $query
     * @param  list<string>  $publicIds
     * @return list<int>
     */
    private static function internal($query, array $publicIds): array
    {
        if ($publicIds === []) {
            return [];
        }

        return $query->whereIn('public_id', $publicIds)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->values()->all();
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $attributes = [];

        foreach (['vendor_ids' => 'vendor_id', 'tag_ids' => 'tag_ids', 'category_ids' => 'category_id', 'sponsored' => 'sponsored'] as $field => $key) {
            $value = __('competitions.attributes.'.$key);
            $attributes[$field] = is_string($value) ? $value : $field;
        }

        return $attributes;
    }
}
