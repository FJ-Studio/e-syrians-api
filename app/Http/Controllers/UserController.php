<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\UserBlock;
use App\Services\ApiService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Http\Resources\UserResource;
use Illuminate\Support\Facades\Cache;
use App\Services\IdentityVerificationStatus;

class UserController extends Controller
{
    /**
     * Get the current authenticated user
     */
    public function me(Request $request): JsonResponse
    {
        return ApiService::success(new UserResource($request->user()));
    }

    /**
     * Session-bootstrap variant of `me()` that stays reachable during
     * the pending-deletion grace period.
     *
     * Motivation: the web NextAuth `Credentials` provider bootstraps a
     * session by exchanging an already-issued Sanctum token for the
     * user record. That's normally `/users/me`, but /users/me lives
     * behind `EnsureAccountNotPendingDeletion` — so a pending user
     * couldn't sign in and land on the reactivate screen. Rather than
     * hand-roll trust of a client-supplied user payload (which would
     * let a browser forge a session shape by pairing a random token
     * with arbitrary user JSON), we expose this endpoint outside the
     * pending gate but still behind `auth:sanctum`. The token itself
     * is the authority; the response body is a UserResource for the
     * authenticated user — regardless of deletion state.
     *
     * Kept explicitly separate from `me()` so the pending-deletion
     * contract on the normal endpoint stays intact for every other
     * consumer.
     */
    public function sessionBootstrap(Request $request): JsonResponse
    {
        return ApiService::success(new UserResource($request->user()));
    }

    /**
     * Display a specific user by UUID (public profile)
     */
    public function show(User $user): JsonResponse
    {
        abort_if(UserBlock::between(auth('sanctum')->id(), $user->id), 404);

        return ApiService::success(new UserResource($user->loadExists('approvedIdentityChecks')));
    }

    /**
     * Get the first verified registrants with social links.
     *
     * We cache only the matching user UUIDs (plain strings), NOT the full
     * Eloquent Collection. Two reasons:
     *
     *   1. Caching an `Eloquent\Collection` via the file driver serializes
     *      the model graph and, on retrieval, PHP can hand back a
     *      `__PHP_Incomplete_Class` (autoloader-ordering quirk that bit
     *      this endpoint with a `CollectsResources.php:42` fatal). Caching
     *      primitives sidesteps the whole problem.
     *   2. `UserResource::toArray` mints a fresh signed avatar URL each
     *      time it runs (TTL ~60 min from `e-syrians.files.avatar.ttl`).
     *      Caching the materialized response for 3 hours would serve
     *      stale URLs after the first hour. Re-fetching on every request
     *      keeps avatars fresh; what we're actually saving by caching is
     *      the expensive `WHERE … OR …` social-link scan, which is what
     *      the UUID list captures.
     */
    public function first(): JsonResponse
    {
        $uuids = Cache::remember('verified_first_registrant_uuids', now()->addHours(3), function () {
            $socials = [
                'facebook_link', 'github_link', 'twitter_link', 'linkedin_link',
                'instagram_link', 'youtube_link', 'tiktok_link', 'pinterest_link',
                'twitch_link', 'snapchat_link', 'website',
            ];

            return User::query()
                ->whereNotNull('verified_at')
                ->where('verification_reason', 'first_registrant')
                ->whereNotNull('avatar')
                ->where(function ($query) use ($socials): void {
                    $first = array_shift($socials);
                    $query->whereNotNull($first);
                    foreach ($socials as $column) {
                        $query->orWhereNotNull($column);
                    }
                })
                // Stable order so the cached list and the re-fetch agree —
                // and "first" actually means earliest-verified.
                ->oldest('verified_at')
                ->pluck('uuid')
                ->all();
        });

        if (empty($uuids)) {
            return ApiService::success([]);
        }

        $users = UserBlock::excludeFor(User::whereIn('uuid', $uuids), 'id', auth('sanctum')->id())
            ->withExists('approvedIdentityChecks')
            ->oldest('verified_at')
            ->get();

        resolve(IdentityVerificationStatus::class)->preload($users);

        return ApiService::success(UserResource::collection($users));
    }
}
