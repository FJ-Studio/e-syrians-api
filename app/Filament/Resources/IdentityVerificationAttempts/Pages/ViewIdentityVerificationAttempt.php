<?php

declare(strict_types=1);

namespace App\Filament\Resources\IdentityVerificationAttempts\Pages;

use Filament\Resources\Pages\ViewRecord;
use App\Filament\Resources\IdentityVerificationAttempts\IdentityVerificationAttemptResource;

class ViewIdentityVerificationAttempt extends ViewRecord
{
    protected static string $resource = IdentityVerificationAttemptResource::class;
}
