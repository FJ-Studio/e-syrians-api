<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use App\Models\User;
use App\Services\ApiService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequirePromiseContributor
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User || (! $user->isCommunityVerified() && ! $user->hasRole('admin'))) {
            return ApiService::error(403, 'you_are_not_verified');
        }

        return $next($request);
    }
}
