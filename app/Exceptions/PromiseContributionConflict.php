<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;
use App\Services\ApiService;
use Illuminate\Http\JsonResponse;

final class PromiseContributionConflict extends RuntimeException
{
    public function render(): JsonResponse
    {
        return ApiService::error(409, $this->getMessage(), ['code' => $this->getMessage()]);
    }
}
