<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users\RelationManagers;

use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Filament\Resources\RelationManagers\RelationManager;
use App\Filament\Resources\IdentityVerificationAttempts\IdentityVerificationAttemptResource;

class IdentityVerificationAttemptsRelationManager extends RelationManager
{
    protected static string $relationship = 'identityVerificationAttempts';

    protected static ?string $title = 'Didit results';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return IdentityVerificationAttemptResource::canViewAny();
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        abort_unless(IdentityVerificationAttemptResource::canViewAny(), 403);

        return IdentityVerificationAttemptResource::table($table)
            ->modifyQueryUsing(fn (Builder $query) => $query->with('user', 'selectedBinding'));
    }
}
