<?php

declare(strict_types=1);

namespace App\Filament\Resources\IdentityVerificationAttempts\RelationManagers;

use Filament\Tables\Table;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Filament\Resources\RelationManagers\RelationManager;
use App\Filament\Resources\IdentityVerificationAttempts\IdentityVerificationAttemptResource;

class StatusChangesRelationManager extends RelationManager
{
    protected static string $relationship = 'statusChanges';

    protected static ?string $title = 'Provider status history';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return IdentityVerificationAttemptResource::canView($ownerRecord);
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        abort_unless(IdentityVerificationAttemptResource::canViewAny(), 403);

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->reorder())
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('provider_status')->label('Exact Didit status')->badge(),
                TextColumn::make('provider_decision')->label('Interpreted decision')->badge()->placeholder('Not recorded'),
                TextColumn::make('source')->badge(),
                TextColumn::make('provider_updated_at')->label('Provider time')->dateTime()->placeholder('Not recorded'),
                TextColumn::make('observed_at')->label('Observed locally')->dateTime()->sortable(),
                TextColumn::make('provider_expires_at')->dateTime()->placeholder('Not recorded')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('document_expires_on')->date()->placeholder('Not recorded')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([])->recordActions([])->toolbarActions([])
            ->emptyStateHeading('No provider observations yet');
    }
}
