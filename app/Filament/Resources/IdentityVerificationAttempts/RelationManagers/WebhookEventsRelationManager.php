<?php

declare(strict_types=1);

namespace App\Filament\Resources\IdentityVerificationAttempts\RelationManagers;

use Filament\Tables\Table;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;
use Filament\Resources\RelationManagers\RelationManager;
use App\Filament\Resources\IdentityVerificationAttempts\IdentityVerificationAttemptResource;

class WebhookEventsRelationManager extends RelationManager
{
    protected static string $relationship = 'webhookEvents';

    protected static ?string $title = 'Webhook processing';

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
            ->defaultSort('received_at', 'desc')
            ->columns([
                TextColumn::make('event_type')->label('Event')->badge(),
                TextColumn::make('announced_status')->label('Announced Didit status')->badge(),
                TextColumn::make('status')->label('Processing status')->badge(),
                TextColumn::make('received_at')->dateTime()->sortable(),
                TextColumn::make('processed_at')->dateTime()->placeholder('Not processed'),
                TextColumn::make('last_error_code')->label('Error code')->placeholder('None')->wrap(),
            ])
            ->headerActions([])->recordActions([])->toolbarActions([])
            ->emptyStateHeading('No recorded webhooks for this attempt')
            ->emptyStateDescription('Console test events are acknowledged without storing an inbox record.');
    }
}
