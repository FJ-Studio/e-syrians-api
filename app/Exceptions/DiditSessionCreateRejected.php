<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

class DiditSessionCreateRejected extends RuntimeException
{
    public function __construct(public readonly int $httpStatus, public readonly ?int $retryAfter = null)
    {
        parent::__construct('Didit definitively rejected session creation.');
    }
}
