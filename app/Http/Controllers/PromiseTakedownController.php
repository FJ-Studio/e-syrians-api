<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\ApiService;
use Illuminate\Http\JsonResponse;
use App\Models\Promises\PromisePublicVersion;
use App\Services\Promises\PromiseTakedownService;
use App\Http\Requests\Promises\UnpublishPromiseContentRequest;

final class PromiseTakedownController extends Controller
{
    public function __construct(private readonly PromiseTakedownService $takedowns)
    {
    }

    public function promise(UnpublishPromiseContentRequest $request, string $uuid): JsonResponse
    {
        $editor = $request->user();
        abort_unless($editor instanceof User, 401);

        return $this->respond($this->takedowns->unpublishPromise(
            $editor,
            $uuid,
            (int) $request->validated('expected_public_version'),
            $request->validated('reason'),
        ));
    }

    public function timelineUpdate(UnpublishPromiseContentRequest $request, string $uuid): JsonResponse
    {
        $editor = $request->user();
        abort_unless($editor instanceof User, 401);

        return $this->respond($this->takedowns->unpublishUpdate(
            $editor,
            $uuid,
            (int) $request->validated('expected_public_version'),
            $request->validated('reason'),
        ), $uuid);
    }

    private function respond(PromisePublicVersion $version, ?string $updateUuid = null): JsonResponse
    {
        return ApiService::success([
            'promise_id' => $version->promise?->getAttribute('uuid'),
            'update_id' => $updateUuid,
            'public_version' => $version->getAttribute('version'),
            'event' => $version->getAttribute('event')->value,
        ]);
    }
}
