<?php

declare(strict_types=1);

namespace App\Modules\Bidding\Enums;

/**
 * What the issuer may see of the offers right now (FEEDBACK_R1 §5.2): `issuer_view` of the issuer
 * snapshot and projections. Decided only by `VisibilityProjector::issuerView()`.
 *
 *   full                 amounts, ranking and identities (after the close, or `live` visibility)
 *   sealed_until_close   a sealed competition before its offers are opened (no amounts or ranks)
 *   blind_until_close    `blind_until_close` before the close: counts and activity only
 */
enum IssuerView: string
{
    case Full = 'full';
    case SealedUntilClose = 'sealed_until_close';
    case BlindUntilClose = 'blind_until_close';

    /** Label in the given locale (default: the app locale). Key: `bidding.enums.issuer_view.<value>`. */
    public function label(?string $locale = null): string
    {
        $label = __('bidding.enums.issuer_view.'.$this->value, [], $locale);

        return is_string($label) ? $label : $this->value;
    }
}
