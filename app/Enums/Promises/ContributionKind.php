<?php

declare(strict_types=1);

namespace App\Enums\Promises;

enum ContributionKind: string
{
    case Promise = 'promise';
    case Official = 'official';
    case Institution = 'institution';
    case OfficeTerm = 'office_term';
    case TimelineUpdate = 'timeline_update';
    case DeadlineRevision = 'deadline_revision';
    case Assessment = 'assessment';

    public function isEditorialProposal(): bool
    {
        return match ($this) {
            self::DeadlineRevision, self::Assessment => true,
            default => false,
        };
    }
}
