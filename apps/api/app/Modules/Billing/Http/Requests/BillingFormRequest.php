<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Requests;

use App\Modules\Billing\Enums\CouponKind;
use App\Modules\Billing\Models\Coupon;
use App\Modules\Identity\Models\User;
use App\Support\Features\Feature;
use App\Support\Features\FeatureFlags;
use App\Support\Features\FeatureRefusals;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Base of the Billing form requests: authorization happens in the route (`can:`) or the
 * controller (CONVENTIONS §2.3), and attribute names come from `billing.attributes.*`.
 */
abstract class BillingFormRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $attributes = [];

        foreach (array_keys($this->rules()) as $field) {
            $key = 'billing.attributes.'.str_replace('.*.', '.', (string) $field);
            $label = __($key);

            if (is_string($label) && $label !== $key) {
                $attributes[(string) $field] = $label;
            }
        }

        return $attributes;
    }

    /**
     * @return array<string, mixed>
     */
    abstract public function rules(): array;

    /**
     * A raw input that carries a value (a non-blank string), before validation.
     */
    /**
     * FEEDBACK_R1 D-R1-16: while `coupons` is hidden, a `coupon_code` is still accepted when it
     * resolves to a voucher of the caller's organisation (the credit of unused sponsored passes,
     * now core); any other code is 404 `feature_disabled`.
     */
    protected function refuseHiddenCouponCode(): void
    {
        $code = $this->input('coupon_code');

        if (app(FeatureFlags::class)->enabled(Feature::Coupons) || ! self::filledString($code)) {
            return;
        }

        $user = $this->user();
        $organizationId = $user instanceof User ? $user->membership?->organization_id : null;
        $voucher = $organizationId !== null && is_string($code) && Coupon::query()
            ->where('code', mb_strtoupper(trim($code)))
            ->where('kind', CouponKind::Voucher->value)
            ->where('organization_id', $organizationId)
            ->exists();

        if (! $voucher) {
            throw FeatureRefusals::disabled(Feature::Coupons);
        }
    }

    protected static function filledString(mixed $value): bool
    {
        return is_scalar($value) && trim((string) $value) !== '';
    }

    protected function stringOrNull(string $key): ?string
    {
        $value = $this->validated($key);

        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }
}
