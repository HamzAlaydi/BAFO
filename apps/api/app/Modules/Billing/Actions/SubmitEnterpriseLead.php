<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Enums\LeadStatus;
use App\Modules\Billing\Mail\EnterpriseLeadNotificationMail;
use App\Modules\Billing\Mail\EnterpriseLeadReceivedMail;
use App\Modules\Billing\Models\EnterpriseLead;
use App\Modules\Billing\Services\BillingSettings;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Actor;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * `POST /enterprise-leads` (FEEDBACK_R1 §11.2): stores the lead (status `new`), audits
 * `enterprise_lead.created`, queues the confirmation to the requester in the request language
 * and, when `sales.leads_notify_email` is set, the internal notification.
 *
 * CONTRACT-GAP: a conversational AI assistant that collects these fields is a later phase; it
 * will call this endpoint on the user's confirmation.
 */
final readonly class SubmitEnterpriseLead
{
    public function __construct(private BillingSettings $settings) {}

    /**
     * @param  array<string, mixed>  $data  validated StoreEnterpriseLeadRequest::leadData()
     */
    public function handle(array $data, Actor $actor): EnterpriseLead
    {
        return DB::transaction(function () use ($data, $actor): EnterpriseLead {
            $locale = App::getLocale() === 'en' ? 'en' : 'ar';

            $lead = EnterpriseLead::query()->create([
                ...$data,
                'locale' => $locale,
                'status' => LeadStatus::New,
                'ip' => $actor->ip,
                'user_agent' => $actor->userAgent !== null ? mb_substr($actor->userAgent, 0, 255) : null,
            ]);

            AuditLogger::log('enterprise_lead.created', $lead, meta: ['locale' => $locale], actor: $actor);

            Mail::to($lead->email)->queue(new EnterpriseLeadReceivedMail($lead, $locale));

            $internal = $this->settings->leadsNotifyEmail();

            if ($internal !== null) {
                Mail::to($internal)->queue(new EnterpriseLeadNotificationMail($lead, 'ar'));
            }

            return $lead;
        });
    }
}
