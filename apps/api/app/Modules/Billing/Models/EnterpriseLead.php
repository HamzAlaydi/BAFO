<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use App\Modules\Billing\Database\Factories\EnterpriseLeadFactory;
use App\Modules\Billing\Enums\ErpSystem;
use App\Modules\Billing\Enums\LeadSource;
use App\Modules\Billing\Enums\LeadStatus;
use App\Modules\Billing\Enums\LeadTimeline;
use App\Modules\Billing\Enums\ProcurementValuePeriod;
use App\Support\Database\Concerns\HasPublicId;
use App\Support\Money\Casts\MinorAmount;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A request-a-quote lead of the enterprise plan (FEEDBACK_R1 §11.2, `enterprise_leads`). Only the
 * e-mail is required; ops work the lead in the panel through `status` and `admin_notes`. `source`
 * says whether it came from the form or from «مساعد بافو» (then `assistantConversation` holds the
 * transcript).
 *
 * @property int $id
 * @property string $public_id
 * @property string|null $company_name
 * @property string|null $contact_name
 * @property string $email
 * @property string|null $phone
 * @property int|null $procurement_staff_count
 * @property int|null $users_count
 * @property int|null $procurement_value_minor
 * @property ProcurementValuePeriod|null $procurement_value_period
 * @property ErpSystem|null $erp_system
 * @property string|null $erp_other
 * @property int|null $active_suppliers_count
 * @property int|null $approved_suppliers_count
 * @property int|null $budget_minor
 * @property LeadTimeline|null $timeline
 * @property string|null $message
 * @property string $locale
 * @property LeadStatus $status
 * @property LeadSource $source
 * @property string|null $admin_notes
 * @property int|null $handled_by_admin_id
 * @property string|null $ip
 * @property string|null $user_agent
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read EnterpriseAssistantConversation|null $assistantConversation
 */
class EnterpriseLead extends Model
{
    /** @use HasFactory<EnterpriseLeadFactory> */
    use HasFactory, HasPublicId;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_name',
        'contact_name',
        'email',
        'phone',
        'procurement_staff_count',
        'users_count',
        'procurement_value_minor',
        'procurement_value_period',
        'erp_system',
        'erp_other',
        'active_suppliers_count',
        'approved_suppliers_count',
        'budget_minor',
        'timeline',
        'message',
        'locale',
        'status',
        'source',
        'admin_notes',
        'handled_by_admin_id',
        'ip',
        'user_agent',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'new',
        'source' => 'form',
    ];

    /**
     * The «مساعد بافو» conversation that created this lead (source `ai_assistant`).
     *
     * @return HasOne<EnterpriseAssistantConversation, $this>
     */
    public function assistantConversation(): HasOne
    {
        return $this->hasOne(EnterpriseAssistantConversation::class, 'lead_id');
    }

    protected static function newFactory(): EnterpriseLeadFactory
    {
        return EnterpriseLeadFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'procurement_staff_count' => 'integer',
            'users_count' => 'integer',
            'procurement_value_minor' => MinorAmount::class,
            'procurement_value_period' => ProcurementValuePeriod::class,
            'erp_system' => ErpSystem::class,
            'active_suppliers_count' => 'integer',
            'approved_suppliers_count' => 'integer',
            'budget_minor' => MinorAmount::class,
            'timeline' => LeadTimeline::class,
            'status' => LeadStatus::class,
            'source' => LeadSource::class,
            'handled_by_admin_id' => 'integer',
        ];
    }
}
