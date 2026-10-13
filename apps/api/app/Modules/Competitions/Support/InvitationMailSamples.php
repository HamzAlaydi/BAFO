<?php

declare(strict_types=1);

namespace App\Modules\Competitions\Support;

use App\Modules\Competitions\Data\InvitationMailData;
use App\Modules\Competitions\Enums\InvitationMailVariant;
use App\Modules\Competitions\Models\Competition;
use App\Modules\Competitions\Services\InvitationSender;
use App\Modules\Competitions\Services\RulesSummary;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * Sample invitation e-mails for `/dev/mail-previews` (FEEDBACK_R1 §12.3): an unsaved live tender
 * of «شركة المثال للتجارة», the fake token `preview-token`. Nothing is stored or sent.
 */
final class InvitationMailSamples
{
    public static function data(InvitationMailVariant $variant, string $locale): InvitationMailData
    {
        $competition = new Competition([
            'title' => 'توريد أجهزة حاسب محمول',
            'direction' => 'tender',
            'format' => 'live',
            'rank_visibility' => 'leading_flag',
            'show_prices' => false,
            'auto_extend_enabled' => true,
            'auto_extend_window_seconds' => 180,
            'auto_extend_by_seconds' => 180,
            'auto_extend_max' => 10,
            'min_step_bps' => 50,
            'start_price_minor' => 25_000_000,
            'issuer_live_visibility' => 'blind_until_close',
        ]);

        $opens = CarbonImmutable::parse('2026-11-09T09:00:00Z');
        $cta = match ($variant) {
            InvitationMailVariant::Subscriber => InvitationMailData::CTA_OPEN_COMPETITION,
            InvitationMailVariant::NonSubscriber => InvitationMailData::CTA_START_TRIAL,
            InvitationMailVariant::Sponsored => InvitationMailData::CTA_OPEN_INVITATION,
            InvitationMailVariant::UnknownEmail => InvitationMailData::CTA_CREATE_ACCOUNT,
        };

        return new InvitationMailData(
            plainToken: 'preview-token',
            locale: $locale,
            variant: $variant,
            cta: $cta,
            issuerName: 'شركة المثال للتجارة',
            issuerVerified: true,
            direction: 'tender',
            title: 'توريد أجهزة حاسب محمول',
            referenceNo: 'BAFO-T-2026-000123',
            categoryName: $locale === 'ar' ? 'أجهزة الحاسب والتقنية' : 'IT hardware',
            regionName: $locale === 'ar' ? 'منطقة الرياض' : 'Riyadh Region',
            opensAt: InvitationSender::riyadh($opens, $locale),
            closesAt: InvitationSender::riyadh($opens->addDays(2), $locale),
            startPrice: Money::format(25_000_000, $locale),
            minStep: RulesSummary::minStep($competition, $locale),
            ruleLines: RulesSummary::invitationLines($competition, $locale),
            contactName: $variant === InvitationMailVariant::UnknownEmail ? null : 'سارة العتيبي',
            support: ['email' => 'support@bafo.example', 'phone' => '+966500000000'],
        );
    }
}
