<?php


declare(strict_types=1);

namespace App\Filament\Resources\Users\Pages;

use App\Models\User;
use Filament\Actions\ViewAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Resources\Pages\EditRecord;
use App\Filament\Resources\Users\UserResource;
use App\Contracts\AccountDeletionServiceContract;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
            ForceDeleteAction::make()->using(function (User $record): bool {
                resolve(AccountDeletionServiceContract::class)->hardDeleteAccount($record);

                return true;
            }),
            RestoreAction::make(),
        ];
    }
}
