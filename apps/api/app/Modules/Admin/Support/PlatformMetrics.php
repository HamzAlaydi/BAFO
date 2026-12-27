<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Billing\Enums\EInvoiceStatus;
use App\Modules\Billing\Enums\LeadStatus;
use App\Modules\Billing\Enums\PaymentStatus;
use App\Modules\Billing\Enums\SponsorshipStatus;
use App\Modules\Billing\Enums\SubscriptionStatus;
use App\Modules\Billing\Models\CompetitionSponsorship;
use App\Modules\Billing\Models\EnterpriseLead;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\Payment;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Competitions\Enums\CompetitionStatus;
use App\Modules\Competitions\Models\Competition;
use App\Modules\Identity\Enums\OrganizationStatus;
use App\Modules\Identity\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The §16 dashboard counters (read-only queries over other modules' tables).
 */
final class PlatformMetrics
{
    /** Organizations that are not deleted (active or suspended). */
    public function organizations(): int
    {
        return Organization::query()->where('status', '!=', OrganizationStatus::Deleted->value)->count();
    }

    /** Current subscriptions: `status = active AND starts_at <= now < ends_at` (§5.7). */
    public function activeSubscriptions(): int
    {
        $now = CarbonImmutable::now();

        return Subscription::query()
            ->where('status', SubscriptionStatus::Active->value)
            ->where('starts_at', '<=', $now)
            ->where('ends_at', '>', $now)
            ->count();
    }

    /** FEEDBACK_R1 §16: request-a-quote leads nobody has worked yet. */
    public function newLeads(): int
    {
        return EnterpriseLead::query()->where('status', LeadStatus::New->value)->count();
    }

    public function liveCompetitions(): int
    {
        return Competition::query()->where('status', CompetitionStatus::Live->value)->count();
    }

    /**
     * Competitions published since the first day of the current Riyadh calendar month (drafts
     * are not counted; a later cancellation still counts).
     */
    public function competitionsThisMonth(): int
    {
        return Competition::query()
            ->whereNotNull('published_at')
            ->where('published_at', '>=', CarbonImmutable::now('Asia/Riyadh')->startOfMonth()->utc())
            ->count();
    }

    /**
     * Succeeded payments paid since midnight in Riyadh, and their total.
     *
     * CONTRACT-GAP: "payments today" is read as succeeded payments whose `paid_at` falls on the
     * current Riyadh calendar day (displays use Asia/Riyadh, §1).
     *
     * @return array{0: int, 1: int}
     */
    public function paymentsToday(): array
    {
        $query = Payment::query()
            ->where('status', PaymentStatus::Succeeded->value)
            ->where('paid_at', '>=', CarbonImmutable::now('Asia/Riyadh')->startOfDay()->utc());

        return [(clone $query)->count(), (int) (clone $query)->sum('total_minor')];
    }

    public function failedEInvoices(): int
    {
        return self::failedEInvoicesQuery()->count();
    }

    public function heldEInvoices(): int
    {
        return self::heldEInvoicesQuery()->count();
    }

    public function sponsorshipsAwaitingVoucher(): int
    {
        return self::awaitingVoucherQuery()->count();
    }

    /**
     * Tax invoices that are not issued and need ops: rejected by the provider, failed to clear,
     * or held (see heldEInvoicesQuery()).
     *
     * @return Builder<Invoice>
     */
    public static function failedEInvoicesQuery(): Builder
    {
        return Invoice::query()->where(static fn (Builder $query): Builder => $query
            ->whereIn('einvoice_status', [EInvoiceStatus::Rejected->value, EInvoiceStatus::Failed->value])
            ->orWhere(static fn (Builder $held): Builder => self::whereHeld($held)));
    }

    /**
     * Invoices held as `pending` because the e-invoicing driver or the seller settings (SELLER_*)
     * cannot issue them yet: pending with a recorded error (`billing:check-einvoicing` names the
     * cause; `billing:retry-einvoices` issues them once it is fixed).
     *
     * @return Builder<Invoice>
     */
    public static function heldEInvoicesQuery(): Builder
    {
        return self::whereHeld(Invoice::query());
    }

    /**
     * @param  Builder<Invoice>  $query
     * @return Builder<Invoice>
     */
    private static function whereHeld(Builder $query): Builder
    {
        return $query->where('einvoice_status', EInvoiceStatus::Pending->value)->whereNotNull('einvoice_last_error');
    }

    /**
     * Settled sponsorships with unused passes and no voucher yet (Billing handoff).
     *
     * @return Builder<CompetitionSponsorship>
     */
    public static function awaitingVoucherQuery(): Builder
    {
        return CompetitionSponsorship::query()
            ->where('status', SponsorshipStatus::Settled->value)
            ->where('unused_count', '>', 0)
            ->whereNull('voucher_coupon_id');
    }
}
