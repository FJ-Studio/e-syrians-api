<?php

declare(strict_types=1);

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

class DiditDecisionDeferred extends HttpException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct(503, 'identity_verification_provider_backoff', null, ['Retry-After' => (string) $retryAfter]);
    }
}
