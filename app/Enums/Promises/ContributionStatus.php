<?php

declare(strict_types=1);

namespace App\Enums\Promises;

enum ContributionStatus: string
{
    case Draft = 'draft';
    case PendingReview = 'pending_review';
    case ChangesRequested = 'changes_requested';
    case Approved = 'approved';
    case Rejected = 'rejected';
}
