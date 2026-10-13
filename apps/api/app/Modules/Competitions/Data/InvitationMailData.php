<?php

declare(strict_types=1);

namespace App\Modules\Competitions\Data;

use App\Modules\Competitions\Enums\InvitationMailVariant;

/**
 * Everything the invitation e-mail shows (FEEDBACK_R1 §12.4), already localised. Built by
 * `InvitationSender::mailData()` at send and at resend, and by the mail preview with sample
 * values. No offer amount ever appears (D-R1-15): the start price and the minimum step are
 * published rules.
 *
 * `$cta` is one of `open_competition`, `start_trial`, `subscribe`, `create_account`,
 * `open_invitation`. Times are formatted in Asia/Riyadh with «بتوقيت الرياض» / "Riyadh time".
 */
final readonly class InvitationMailData
{
    public const string CTA_OPEN_COMPETITION = 'open_competition';

    public const string CTA_START_TRIAL = 'start_trial';

    public const string CTA_SUBSCRIBE = 'subscribe';

    public const string CTA_CREATE_ACCOUNT = 'create_account';

    public const string CTA_OPEN_INVITATION = 'open_invitation';

    /**
     * @param  list<string>  $ruleLines
     * @param  array{email: string, phone: string}  $support
     */
    public function __construct(
        public string $plainToken,
        public string $locale,
        public InvitationMailVariant $variant,
        public string $cta,
        public string $issuerName,
        public bool $issuerVerified,
        public string $direction,
        public string $title,
        public string $referenceNo,
        public string $categoryName,
        public string $regionName,
        public ?string $opensAt,
        public string $closesAt,
        public ?string $startPrice,
        public ?string $minStep,
        public array $ruleLines,
        public ?string $contactName,
        public array $support,
    ) {}
}
