<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Enums\LeadStatus;
use App\Modules\Billing\Models\EnterpriseLead;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Actor;
use Illuminate\Support\Facades\DB;

/**
 * The ops panel's «تغيير الحالة» on an enterprise lead (FEEDBACK_R1 §16): status and admin notes;
 * the admin becomes `handled_by_admin_id`. Audited as `enterprise_lead.status_changed`.
 */
final class ChangeEnterpriseLeadStatus
{
    public function handle(EnterpriseLead $lead, LeadStatus $status, ?string $adminNotes, Actor $actor): EnterpriseLead
    {
        return DB::transaction(static function () use ($lead, $status, $adminNotes, $actor): EnterpriseLead {
            $locked = EnterpriseLead::query()->lockForUpdate()->findOrFail($lead->id);
            $notes = $adminNotes !== null && trim($adminNotes) !== '' ? trim($adminNotes) : null;

            $locked->forceFill([
                'status' => $status,
                'admin_notes' => $notes,
                'handled_by_admin_id' => $actor->adminId ?? $locked->handled_by_admin_id,
            ]);

            if ($locked->isDirty()) {
                $locked->save();
                AuditLogger::log('enterprise_lead.status_changed', $locked, AuditLogger::diff($locked), actor: $actor);
            }

            return $locked;
        });
    }
}
