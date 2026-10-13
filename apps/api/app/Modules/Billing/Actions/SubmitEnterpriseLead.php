<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Enums\LeadSource;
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
 * «مساعد بافو» (SendEnterpriseAssistantMessage) calls the same action when the visitor confirms
 * the summary: `source = ai_assistant`, the conversation's language.
 */
final readonly class SubmitEnterpriseLead
{
    public function __construct(private BillingSettings $settings) {}

    /**
     * @param  array<string, mixed>  $data  validated lead fields (EnterpriseLeadRules::leadData())
     * @param  string|null  $locale  `ar` or `en`; default: the request language
     */
    public function handle(array $data, Actor $actor, LeadSource $source = LeadSource::Form, ?string $locale = null): EnterpriseLead
    {
        return DB::transaction(function () use ($data, $actor, $source, $locale): EnterpriseLead {
            $locale = ($locale ?? App::getLocale()) === 'en' ? 'en' : 'ar';

            $lead = EnterpriseLead::query()->create([
                ...$data,
                'locale' => $locale,
                'status' => LeadStatus::New,
                'source' => $source,
                'ip' => $actor->ip,
                'user_agent' => $actor->userAgent !== null ? mb_substr($actor->userAgent, 0, 255) : null,
            ]);

            AuditLogger::log('enterprise_lead.created', $lead, meta: ['locale' => $locale, 'source' => $source->value], actor: $actor);

            Mail::to($lead->email)->queue(new EnterpriseLeadReceivedMail($lead, $locale));

            $internal = $this->settings->leadsNotifyEmail();

            if ($internal !== null) {
                Mail::to($internal)->queue(new EnterpriseLeadNotificationMail($lead, 'ar'));
            }

            return $lead;
        });
    }
}
