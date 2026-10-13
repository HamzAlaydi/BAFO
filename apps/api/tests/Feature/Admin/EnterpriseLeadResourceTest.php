<?php

declare(strict_types=1);

use App\Modules\Admin\Filament\Resources\Competitions\Pages\ViewCompetition;
use App\Modules\Admin\Filament\Resources\Competitions\RelationManagers\CommentsRelationManager;
use App\Modules\Admin\Filament\Resources\EnterpriseLeads\EnterpriseLeadResource;
use App\Modules\Admin\Filament\Resources\EnterpriseLeads\Pages\ListEnterpriseLeads;
use App\Modules\Admin\Filament\Resources\EnterpriseLeads\Pages\ViewEnterpriseLead;
use App\Modules\Admin\Filament\Widgets\PlatformStatsOverview;
use App\Modules\Admin\Support\PlatformMetrics;
use App\Modules\Billing\Enums\ErpSystem;
use App\Modules\Billing\Enums\LeadSource;
use App\Modules\Billing\Enums\LeadStatus;
use App\Modules\Billing\Models\EnterpriseAssistantConversation;
use App\Modules\Billing\Models\EnterpriseLead;
use App\Modules\Competitions\Models\Comment;
use App\Modules\Competitions\Models\Competition;
use App\Modules\Competitions\Models\Participant;
use App\Support\Audit\AuditLog;
use App\Support\Features\ReleaseScope;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use Tests\Support\Admin\AdminPanel;

/*
|--------------------------------------------------------------------------
| Ops panel in core (FEEDBACK_R1 §16): Leads and the Q&A relation manager
|--------------------------------------------------------------------------
*/

beforeEach(function () {
    $this->admin = AdminPanel::signIn(AdminPanel::operator());
    $this->releaseScope(ReleaseScope::Core);
});

it('lists the leads in core with filters and a badge for the new ones', function () {
    $new = EnterpriseLead::factory()->create(['company_name' => 'الشركة الوطنية']);
    $contacted = EnterpriseLead::factory()->create(['status' => LeadStatus::Contacted, 'erp_system' => ErpSystem::Odoo]);

    Livewire::test(ListEnterpriseLeads::class)
        ->assertCanSeeTableRecords([$new, $contacted])
        ->filterTable('status', LeadStatus::New->value)
        ->assertCanSeeTableRecords([$new])
        ->assertCanNotSeeTableRecords([$contacted])
        ->removeTableFilters()
        ->filterTable('erp_system', ErpSystem::Odoo->value)
        ->assertCanSeeTableRecords([$contacted]);

    expect(EnterpriseLeadResource::getNavigationBadge())->toBe('1')
        ->and(EnterpriseLeadResource::canCreate())->toBeFalse();

    $this->actingAs(AdminPanel::superAdmin(), 'admin')->get('/admin/enterprise-leads')->assertOk()->assertSee('الشركة الوطنية');
});

it('shows every field and changes the status with notes, audited', function () {
    $lead = EnterpriseLead::factory()->create(['message' => 'نرغب في عرض تقديمي.']);

    Livewire::test(ViewEnterpriseLead::class, ['record' => $lead->public_id])
        ->assertSee('نرغب في عرض تقديمي.')
        ->assertSee($lead->email)
        ->callAction('changeStatus', data: ['status' => LeadStatus::Qualified->value, 'admin_notes' => 'اتصلنا وحددنا عرضاً.'])
        ->assertHasNoActionErrors();

    $lead->refresh();

    expect($lead->status)->toBe(LeadStatus::Qualified)
        ->and($lead->admin_notes)->toBe('اتصلنا وحددنا عرضاً.')
        ->and($lead->handled_by_admin_id)->toBe($this->admin->id)
        ->and(AuditLog::query()->where('action', 'enterprise_lead.status_changed')->sole()->changes)->toHaveKey('status');

    Livewire::test(ListEnterpriseLeads::class)
        ->callAction(TestAction::make('changeStatus')->table($lead), data: ['status' => LeadStatus::Won->value, 'admin_notes' => ''])
        ->assertHasNoActionErrors();

    expect($lead->refresh()->status)->toBe(LeadStatus::Won)->and($lead->admin_notes)->toBeNull();
});

it('counts the new leads on the dashboard', function () {
    EnterpriseLead::factory()->count(2)->create();
    EnterpriseLead::factory()->create(['status' => LeadStatus::Lost]);

    Livewire::test(PlatformStatsOverview::class)->assertSee(__('admin.dashboard.stats.new_leads'));
    expect(app(PlatformMetrics::class)->newLeads())->toBe(2);
});

it('shows the Q&A of a competition read-only in core', function () {
    $competition = Competition::factory()->withoutFinalWindow()->live()->create();
    $participant = Participant::factory()->create(['competition_id' => $competition->id]);
    $question = Comment::factory()->byParticipant($participant)->create(['body' => 'هل يشمل السعر التوصيل؟', 'visibility' => 'private']);

    expect(CommentsRelationManager::canViewForRecord($competition, ViewCompetition::class))->toBeTrue();

    Livewire::test(CommentsRelationManager::class, ['ownerRecord' => $competition, 'pageClass' => ViewCompetition::class])
        ->assertCanSeeTableRecords([$question])
        ->assertSee('هل يشمل السعر التوصيل؟')
        ->assertSee($participant->organization->name);
});

it('shows where a lead came from and the assistant conversation, read-only', function () {
    $form = EnterpriseLead::factory()->create(['company_name' => 'شركة النموذج']);
    $assistant = EnterpriseLead::factory()->create(['company_name' => 'شركة المساعد', 'source' => LeadSource::AiAssistant]);
    EnterpriseAssistantConversation::query()->create([
        'locale' => 'ar',
        'ip_hash' => str_repeat('a', 64),
        'lead_id' => $assistant->id,
        'stage' => 'confirmed',
        'turns' => 1,
        'messages' => [
            ['role' => 'user', 'content' => 'شركة المساعد', 'at' => '2026-10-14T09:00:00Z'],
            ['role' => 'assistant', 'content' => '{"reply":"شكراً. ما اسم مسؤول التواصل؟","fields":{},"stage":"collecting"}', 'reply' => 'شكراً. ما اسم مسؤول التواصل؟', 'stage' => 'collecting', 'model' => 'claude-opus-5-5', 'at' => '2026-10-14T09:00:02Z'],
        ],
    ]);

    Livewire::test(ListEnterpriseLeads::class)
        ->filterTable('source', LeadSource::AiAssistant->value)
        ->assertCanSeeTableRecords([$assistant])
        ->assertCanNotSeeTableRecords([$form]);

    Livewire::test(ViewEnterpriseLead::class, ['record' => $assistant->public_id])
        ->assertSee(__('admin.resources.leads.fields.section_transcript'))
        ->assertSee('مساعد بافو')
        ->assertSee('شكراً. ما اسم مسؤول التواصل؟')
        ->assertSee('2026-10-14 12:00')
        ->assertDontSee('"stage":"collecting"', escape: false);

    Livewire::test(ViewEnterpriseLead::class, ['record' => $form->public_id])
        ->assertDontSee(__('admin.resources.leads.fields.section_transcript'));
});
