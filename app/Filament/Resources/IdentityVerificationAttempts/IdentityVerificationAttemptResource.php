<?php

declare(strict_types=1);

namespace App\Filament\Resources\IdentityVerificationAttempts;

use BackedEnum;
use App\Models\User;
use Filament\Tables\Table;
use Filament\Schemas\Schema;
use Filament\Facades\Filament;
use Filament\Actions\ViewAction;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;
use Filament\Schemas\Components\Section;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;
use App\Models\IdentityVerificationAttempt;
use Filament\Infolists\Components\TextEntry;
use App\Filament\Resources\Users\UserResource;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\Eloquent\Relations\Relation;
use App\Filament\Resources\IdentityVerificationAttempts\Pages\ViewIdentityVerificationAttempt;
use App\Filament\Resources\IdentityVerificationAttempts\Pages\ListIdentityVerificationAttempts;
use App\Filament\Resources\IdentityVerificationAttempts\RelationManagers\StatusChangesRelationManager;
use App\Filament\Resources\IdentityVerificationAttempts\RelationManagers\WebhookEventsRelationManager;

class IdentityVerificationAttemptResource extends Resource
{
    protected static ?string $model = IdentityVerificationAttempt::class;

    protected static ?string $recordRouteKeyName = 'uuid';

    protected static ?string $navigationLabel = 'Didit results';

    protected static ?string $modelLabel = 'Didit result';

    protected static ?string $pluralModelLabel = 'Didit results';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    public static function canViewAny(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->hasRole('admin');
    }

    public static function canView(Model $record): bool
    {
        return static::canViewAny();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function canForceDelete(Model $record): bool
    {
        return false;
    }

    public static function canForceDeleteAny(): bool
    {
        return false;
    }

    public static function canRestore(Model $record): bool
    {
        return false;
    }

    public static function canRestoreAny(): bool
    {
        return false;
    }

    public static function canReplicate(Model $record): bool
    {
        return false;
    }

    public static function canReorder(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'user' => fn (Relation $relation) => $relation->getQuery()->withoutGlobalScope(SoftDeletingScope::class)
                ->select(['id', 'uuid', 'name', 'surname', 'deleted_at']),
            'selectedBinding',
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('user.name')->label('Account')->searchable()->placeholder('Unavailable account'),
                TextColumn::make('uuid')->label('Attempt')->searchable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('provider_session_id')->label('Didit session')->searchable()->placeholder('Not created')->wrap(),
                TextColumn::make('provider_status')->label('Didit status')->badge()->searchable()->placeholder('Not observed'),
                TextColumn::make('selectedBinding.status')->label('Selected binding')->badge()->placeholder('Not selected'),
                TextColumn::make('selectedBinding.match_status')->label('Stored match')->badge()->placeholder('Not evaluated'),
                TextColumn::make('last_synced_at')->label('Last successful sync')->dateTime()->sortable()->placeholder('Never'),
                TextColumn::make('created_at')->dateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('provider_status')->label('Didit status')->options([
                    'Approved' => 'Approved', 'Declined' => 'Declined', 'Kyc Expired' => 'KYC expired',
                    'In Review' => 'In review', 'Not Started' => 'Not started', 'In Progress' => 'In progress',
                    'Awaiting User' => 'Awaiting user', 'Resubmitted' => 'Resubmitted',
                    'Expired' => 'Session expired', 'Abandoned' => 'Abandoned',
                ]),
            ])
            ->recordUrl(fn (IdentityVerificationAttempt $record): string => static::getUrl('view', ['record' => $record->uuid]))
            ->recordActions([ViewAction::make()->url(fn (IdentityVerificationAttempt $record): string => static::getUrl('view', ['record' => $record->uuid]))])
            ->toolbarActions([])
            ->emptyStateHeading('No Didit results yet')
            ->emptyStateDescription('Live verification attempts appear here. Console test webhooks do not create attempts or results.');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Didit decision')->description('Stored provider observations, not an account verification approval. This page never refreshes Didit or changes a badge.')
                ->schema([
                    TextEntry::make('user.name')->label('Account')->placeholder('Unavailable account')
                        ->url(fn (IdentityVerificationAttempt $record): ?string => $record->user === null ? null : UserResource::getUrl('view', ['record' => $record->user])),
                    TextEntry::make('uuid')->label('Attempt UUID'),
                    TextEntry::make('provider_session_id')->label('Didit session')->placeholder('Not created'),
                    TextEntry::make('provider_status')->label('Exact Didit status')->badge()->placeholder('Not observed'),
                    TextEntry::make('provider_decision')->label('Interpreted provider decision')
                        ->state(fn (IdentityVerificationAttempt $record): string => $record->providerDecision()->value)->badge(),
                    TextEntry::make('provider_updated_at')->label('Provider update time')->dateTime()->placeholder('Not recorded'),
                    TextEntry::make('last_synced_at')->label('Last successful sync')->dateTime()->placeholder('Never'),
                    TextEntry::make('approved_at')->label('Approval first observed')->dateTime()->placeholder('Not recorded'),
                    TextEntry::make('environment')->badge(),
                ])->columns(2)->columnSpanFull(),
            Section::make('Selected account binding')->description('Stored lifecycle and matching state for this attempt only. No binding means this attempt is not the account’s current selection. These values alone do not grant verification.')
                ->schema([
                    TextEntry::make('selectedBinding.status')->label('Binding status')->badge()->placeholder('Not selected'),
                    TextEntry::make('selectedBinding.match_status')->label('Stored matching outcome')->badge()->placeholder('Not evaluated'),
                    TextEntry::make('selectedBinding.reason_code')->label('Matching reason')->placeholder('Not recorded'),
                    TextEntry::make('selectedBinding.lifecycle_reason_code')->label('Lifecycle reason')->placeholder('Not recorded'),
                    TextEntry::make('selectedBinding.matched_at')->dateTime()->placeholder('Not matched'),
                    TextEntry::make('selectedBinding.lifecycle_evaluated_at')->label('Lifecycle evaluated')->dateTime()->placeholder('Not evaluated'),
                    TextEntry::make('selectedBinding.valid_until')->dateTime()->placeholder('No explicit deadline'),
                ])->columns(2)->columnSpanFull(),
            Section::make('Expiry and sync health')->schema([
                TextEntry::make('provider_expires_at')->label('Provider expiry')->dateTime()->placeholder('Not recorded'),
                TextEntry::make('provider_expiry_metadata_status')->label('Provider expiry metadata')->badge()->placeholder('Not recorded'),
                TextEntry::make('document_expires_on')->label('Document expiry')->date()->placeholder('Not recorded'),
                TextEntry::make('document_expiry_metadata_status')->label('Document expiry metadata')->badge()->placeholder('Not recorded'),
                TextEntry::make('reconciliation_due_at')->label('Reconciliation due')->dateTime()->placeholder('Not scheduled'),
                TextEntry::make('reconciliation_failures')->label('Consecutive sync failures')->numeric(),
                TextEntry::make('reconciliation_last_error_code')->label('Last sync error code')->placeholder('None'),
            ])->columns(2)->columnSpanFull(),
            Section::make('Stored verified identity')->description('Minimal saved claims only. They may be absent while matching is disabled. Full Didit reports, identity documents and biometric images are not shown or fetched.')
                ->schema([
                    TextEntry::make('identity_evidence_status')->label('Evidence availability')->badge()->placeholder('Not collected'),
                    TextEntry::make('verified_given_names')->label('Verified given names')
                        ->state(fn (IdentityVerificationAttempt $record): ?string => $record->verified_identity['given_names'] ?? null)->placeholder('Not collected'),
                    TextEntry::make('verified_family_name')->label('Verified family name')
                        ->state(fn (IdentityVerificationAttempt $record): ?string => $record->verified_identity['family_name'] ?? null)->placeholder('Not collected'),
                    TextEntry::make('verified_birth_date')->label('Verified birth date')
                        ->state(fn (IdentityVerificationAttempt $record): ?string => $record->verified_identity['birth_date'] ?? null)->placeholder('Not collected'),
                ])->columns(2)->collapsible()->collapsed()->columnSpanFull(),
        ]);
    }

    public static function getRelations(): array
    {
        return [StatusChangesRelationManager::class, WebhookEventsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListIdentityVerificationAttempts::route('/'),
            'view' => ViewIdentityVerificationAttempt::route('/{record}'),
        ];
    }
}
