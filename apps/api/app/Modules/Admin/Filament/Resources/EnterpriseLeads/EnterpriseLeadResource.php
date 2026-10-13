<?php

declare(strict_types=1);

namespace App\Modules\Admin\Filament\Resources\EnterpriseLeads;

use App\Modules\Admin\Enums\AdminNavigationGroup;
use App\Modules\Admin\Enums\OpsSurface;
use App\Modules\Admin\Filament\Resources\EnterpriseLeads\Pages\ListEnterpriseLeads;
use App\Modules\Admin\Filament\Resources\EnterpriseLeads\Pages\ViewEnterpriseLead;
use App\Modules\Admin\Filament\Support\AdminResource;
use App\Modules\Admin\Filament\Support\Display;
use App\Modules\Admin\Filament\Support\Lang;
use App\Modules\Admin\Filament\Support\ModuleAction;
use App\Modules\Admin\Support\AdminActor;
use App\Modules\Billing\Actions\ChangeEnterpriseLeadStatus;
use App\Modules\Billing\Enums\ErpSystem;
use App\Modules\Billing\Enums\LeadSource;
use App\Modules\Billing\Enums\LeadStatus;
use App\Modules\Billing\Enums\LeadTimeline;
use App\Modules\Billing\Models\EnterpriseLead;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/**
 * «العملاء المحتملون» / "Leads" (FEEDBACK_R1 §16): the enterprise plan's request-a-quote form and
 * «مساعد بافو», its AI assistant (`source`). List, view and change status (Billing
 * `ChangeEnterpriseLeadStatus`); an assistant lead shows its conversation, read-only. No create or
 * delete. Core.
 */
final class EnterpriseLeadResource extends AdminResource
{
    protected static ?string $model = EnterpriseLead::class;

    protected static string $langKey = 'leads';

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::Customers;

    protected static ?OpsSurface $opsSurface = OpsSurface::EnterpriseLeads;

    protected static ?int $navigationSort = 30;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static ?string $recordTitleAttribute = 'company_name';

    public static function getNavigationBadge(): ?string
    {
        $new = EnterpriseLead::query()->where('status', LeadStatus::New->value)->count();

        return $new > 0 ? (string) $new : null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->label(self::field('received_at'))->dateTime(Display::DATE_TIME)->sortable(),
                TextColumn::make('company_name')->label(self::field('company_name'))->searchable()->placeholder('—')
                    ->weight(static fn (EnterpriseLead $record): ?string => $record->status === LeadStatus::New ? 'bold' : null),
                TextColumn::make('contact_name')->label(self::field('contact_name'))->placeholder('—'),
                TextColumn::make('email')->label(self::field('email'))->searchable()->copyable(),
                TextColumn::make('phone')->label(self::field('phone'))->placeholder('—')->toggleable(),
                TextColumn::make('erp_system')->label(self::field('erp_system'))->placeholder('—')
                    ->formatStateUsing(static fn (mixed $state): ?string => Display::enum($state)),
                TextColumn::make('procurement_value_minor')->label(self::field('procurement_value'))->placeholder('—')
                    ->formatStateUsing(static fn (mixed $state, EnterpriseLead $record): ?string => is_int($state)
                        ? Display::money($state).($record->procurement_value_period !== null ? ' · '.$record->procurement_value_period->label() : '')
                        : null),
                TextColumn::make('timeline')->label(self::field('timeline'))->placeholder('—')
                    ->formatStateUsing(static fn (mixed $state): ?string => Display::enum($state)),
                TextColumn::make('source')->label(self::field('source'))->badge()->toggleable()
                    ->formatStateUsing(static fn (mixed $state): ?string => Display::enum($state))
                    ->color(static fn (mixed $state): string => $state === LeadSource::AiAssistant ? 'info' : 'gray'),
                TextColumn::make('status')->label(self::field('status'))->badge()
                    ->formatStateUsing(static fn (mixed $state): ?string => Display::enum($state))
                    ->color(static fn (mixed $state): string => Display::color($state)),
            ])
            ->filters([
                SelectFilter::make('status')->label(self::field('status'))->options(Display::options(LeadStatus::class)),
                SelectFilter::make('source')->label(self::field('source'))->options(Display::options(LeadSource::class)),
                SelectFilter::make('erp_system')->label(self::field('erp_system'))->options(Display::options(ErpSystem::class)),
                SelectFilter::make('timeline')->label(self::field('timeline'))->options(Display::options(LeadTimeline::class)),
            ])
            ->recordActions([ViewAction::make(), self::statusAction()])
            ->defaultSort('created_at', 'desc');
    }

    public static function statusAction(): Action
    {
        return Action::make('changeStatus')
            ->label(Lang::get('resources.leads.actions.change_status'))
            ->icon(Heroicon::OutlinedArrowPath)
            ->fillForm(static fn (EnterpriseLead $record): array => ['status' => $record->status->value, 'admin_notes' => $record->admin_notes])
            ->schema([
                Select::make('status')->label(self::field('status'))->required()->options(Display::options(LeadStatus::class)),
                Textarea::make('admin_notes')->label(self::field('admin_notes'))->maxLength(5000)->rows(4),
            ])
            ->action(static fn (EnterpriseLead $record, array $data) => ModuleAction::run(
                static fn () => app(ChangeEnterpriseLeadStatus::class)->handle(
                    $record,
                    LeadStatus::from((string) $data['status']),
                    is_string($data['admin_notes'] ?? null) ? $data['admin_notes'] : null,
                    AdminActor::current(),
                ),
                Lang::get('notifications.saved'),
            ));
    }

    public static function infolist(Schema $schema): Schema
    {
        $enum = static fn (mixed $state): ?string => Display::enum($state);

        return $schema->components([
            Section::make(self::field('section_contact'))->columns(3)->schema([
                TextEntry::make('company_name')->label(self::field('company_name'))->placeholder('—'),
                TextEntry::make('contact_name')->label(self::field('contact_name'))->placeholder('—'),
                TextEntry::make('email')->label(self::field('email'))->copyable(),
                TextEntry::make('phone')->label(self::field('phone'))->placeholder('—'),
                TextEntry::make('locale')->label(self::field('locale')),
                TextEntry::make('created_at')->label(self::field('received_at'))->dateTime(Display::DATE_TIME),
                TextEntry::make('source')->label(self::field('source'))->badge()->formatStateUsing($enum),
            ]),
            Section::make(self::field('section_volume'))->columns(3)->schema([
                TextEntry::make('procurement_staff_count')->label(self::field('procurement_staff_count'))->placeholder('—'),
                TextEntry::make('users_count')->label(self::field('users_count'))->placeholder('—'),
                TextEntry::make('procurement_value_minor')->label(self::field('procurement_value'))->placeholder('—')
                    ->formatStateUsing(static fn (mixed $state): ?string => is_int($state) ? Display::money($state) : null),
                TextEntry::make('procurement_value_period')->label(self::field('procurement_value_period'))->placeholder('—')->formatStateUsing($enum),
                TextEntry::make('active_suppliers_count')->label(self::field('active_suppliers_count'))->placeholder('—'),
                TextEntry::make('approved_suppliers_count')->label(self::field('approved_suppliers_count'))->placeholder('—'),
            ]),
            Section::make(self::field('section_systems'))->columns(3)->schema([
                TextEntry::make('erp_system')->label(self::field('erp_system'))->placeholder('—')->formatStateUsing($enum),
                TextEntry::make('erp_other')->label(self::field('erp_other'))->placeholder('—'),
                TextEntry::make('budget_minor')->label(self::field('budget'))->placeholder('—')
                    ->formatStateUsing(static fn (mixed $state): ?string => is_int($state) ? Display::money($state) : null),
                TextEntry::make('timeline')->label(self::field('timeline'))->placeholder('—')->formatStateUsing($enum),
                TextEntry::make('message')->label(self::field('message'))->placeholder('—')->columnSpanFull()->prose(),
            ]),
            Section::make(self::field('section_follow_up'))->columns(3)->schema([
                TextEntry::make('status')->label(self::field('status'))->badge()->formatStateUsing($enum)
                    ->color(static fn (mixed $state): string => Display::color($state)),
                TextEntry::make('admin_notes')->label(self::field('admin_notes'))->placeholder('—')->columnSpan(2),
                TextEntry::make('ip')->label(self::field('ip'))->placeholder('—'),
            ]),
            Section::make(self::field('section_transcript'))
                ->visible(static fn (EnterpriseLead $record): bool => $record->source === LeadSource::AiAssistant)
                ->collapsible()
                ->schema([self::transcript()]),
        ]);
    }

    /**
     * The «مساعد بافو» conversation that created the lead: the visitor's messages and the
     * assistant's replies as people read them (never the raw model output). Read-only.
     */
    public static function transcript(): RepeatableEntry
    {
        return RepeatableEntry::make('transcript')
            ->hiddenLabel()
            ->placeholder(self::field('transcript_empty'))
            ->state(static fn (EnterpriseLead $record): array => $record->assistantConversation?->displayMessages() ?? [])
            ->columns(6)
            ->schema([
                TextEntry::make('role')->label(self::field('transcript_role'))->badge()
                    ->formatStateUsing(static fn (mixed $state): string => is_string($state) ? Lang::get('resources.leads.transcript_roles.'.$state) : '—')
                    ->color(static fn (mixed $state): string => $state === 'assistant' ? 'info' : 'gray'),
                TextEntry::make('text')->label(self::field('transcript_text'))->columnSpan(4)
                    ->extraAttributes(['style' => 'white-space: pre-line']),
                TextEntry::make('at')->label(self::field('transcript_at'))->placeholder('—')
                    ->formatStateUsing(static fn (mixed $state): ?string => is_string($state) ? Display::dateTime(CarbonImmutable::parse($state)) : null),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEnterpriseLeads::route('/'),
            'view' => ViewEnterpriseLead::route('/{record}'),
        ];
    }
}
