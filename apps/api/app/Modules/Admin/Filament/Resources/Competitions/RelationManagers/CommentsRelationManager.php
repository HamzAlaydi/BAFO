<?php

declare(strict_types=1);

namespace App\Modules\Admin\Filament\Resources\Competitions\RelationManagers;

use App\Modules\Admin\Enums\OpsSurface;
use App\Modules\Admin\Filament\Support\AdminRelationManager;
use App\Modules\Admin\Filament\Support\Display;
use App\Modules\Admin\Filament\Support\Lang;
use App\Modules\Competitions\Models\Comment;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * The competition's Q&A room (FEEDBACK_R1 §16), read-only: every question, answer and
 * announcement with its author organisation and visibility. Core.
 */
final class CommentsRelationManager extends AdminRelationManager
{
    protected static string $relationship = 'comments';

    protected static string $langKey = 'comments';

    protected static ?OpsSurface $opsSurface = OpsSurface::CompetitionComments;

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static fn ($query) => $query->with('authorOrganization'))
            ->columns([
                TextColumn::make('body')->label(Lang::get('fields.body'))->wrap()->limit(200),
                IconColumn::make('is_reply')->label(Lang::get('fields.is_reply'))->boolean()
                    ->state(static fn (Comment $record): bool => $record->parent_id !== null),
                IconColumn::make('is_issuer')->label(Lang::get('fields.is_issuer'))->boolean(),
                TextColumn::make('authorOrganization.name')->label(Lang::get('fields.organization'))->placeholder('—'),
                TextColumn::make('visibility')->label(Lang::get('fields.visibility'))->badge()
                    ->formatStateUsing(static fn (mixed $state): ?string => Display::enum($state)),
                TextColumn::make('created_at')->label(Lang::get('fields.created_at'))->dateTime(Display::DATE_TIME),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
