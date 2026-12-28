<?php

declare(strict_types=1);

namespace App\Filament\Resources\IdentityVerificationAttempts\Pages;

use Filament\Resources\Pages\ListRecords;
use App\Filament\Resources\IdentityVerificationAttempts\IdentityVerificationAttemptResource;

class ListIdentityVerificationAttempts extends ListRecords
{
    protected static string $resource = IdentityVerificationAttemptResource::class;
}
