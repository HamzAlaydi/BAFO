<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Requests;

use App\Modules\Billing\Enums\SponsorshipMode;
use App\Support\Features\Feature;
use App\Support\Features\FeatureFlags;
use App\Support\Features\FeatureRefusals;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * `PUT /competitions/{competition}/sponsorship` (API.md §1.7): `mode` (none, all, selected) and
 * an optional `max_passes` cap (1–200). While `sponsorship` is off (the Billing switch) only
 * `mode: none` is accepted (turning covered fees off stays possible on an existing record); `all`
 * or `selected` is 404 `feature_disabled`.
 *
 * FEEDBACK_R1 §14: sponsorship is core as the single switch `all` ↔ `none`; mode `selected` and
 * a non-null `max_passes` need `advanced_rules` (422 `errors.feature_disabled_field`).
 */
final class UpdateSponsorshipRequest extends BillingFormRequest
{
    protected function prepareForValidation(): void
    {
        $mode = $this->input('mode');

        if (is_string($mode) && SponsorshipMode::tryFrom($mode) !== null
            && ! app(FeatureFlags::class)->enabled(Feature::Sponsorship)) {
            throw FeatureRefusals::disabled(Feature::Sponsorship);
        }
    }

    public function rules(): array
    {
        return [
            'mode' => ['required', 'string', Rule::in(['none', 'all', 'selected'])],
            'max_passes' => ['nullable', 'integer', 'min:1', 'max:200'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (app(FeatureFlags::class)->enabled(Feature::AdvancedRules)) {
                    return;
                }

                if ($this->input('mode') === SponsorshipMode::Selected->value) {
                    FeatureRefusals::refuseField($validator, 'mode');
                }

                if ($this->input('max_passes') !== null) {
                    FeatureRefusals::refuseField($validator, 'max_passes');
                }
            },
        ];
    }

    /**
     * The mode, or null for none.
     */
    public function mode(): ?SponsorshipMode
    {
        return SponsorshipMode::tryFrom((string) $this->validated('mode'));
    }

    public function maxPasses(): ?int
    {
        $max = $this->validated('max_passes');

        return is_numeric($max) ? (int) $max : null;
    }
}
