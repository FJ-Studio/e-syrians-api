<?php

declare(strict_types=1);

namespace App\Enums\Promises;

enum PublicationEvent: string
{
    case PromisePublished = 'promise_published';
    case PromiseUnpublished = 'promise_unpublished';
    case UpdatePublished = 'update_published';
    case UpdateUnpublished = 'update_unpublished';
    case DeadlineCorrected = 'deadline_corrected';
    case DeadlineExtended = 'deadline_extended';
    case AssessmentPublished = 'assessment_published';
}
