<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Exception;
use App\Models\PollVote;
use App\Models\PollOption;
use Illuminate\Http\Request;
use App\Contracts\FileUploadServiceContract;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PollOption */
class PollOptionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $data = [
            'id' => $this->id,
            'poll_id' => $this->poll_id,
            'option_text' => $this->option_text,
            'created_at' => $this->created_at,
            'user' => $this->relationLoaded('user') ? new PublicUserReferenceResource($this->user, true) : null,
            'votes_count' => $this->votes_count ?? 0,
            'percentage' => $this->when(isset($this->percentage), $this->percentage),
        ];

        // Include voters_preview when the relationship is loaded
        if ($this->relationLoaded('latestVoters')) {
            $fileService = resolve(FileUploadServiceContract::class);
            // A deletion can commit between selecting votes and eager-loading
            // their users. Never serialize a missing/deleted public identity.
            $data['voters_preview'] = $this->latestVoters
                ->filter(fn (PollVote $vote): bool => $vote->user !== null && ! $vote->user->trashed())
                ->values()->map(function ($vote) use ($fileService) {
                    $user = $vote->user;
                    $avatarUrl = null;
                    if ($user->avatar) {
                        try {
                            $avatarUrl = $fileService->temporaryUrl(
                                $user->avatar,
                                (int) config('e-syrians.files.avatar.ttl', 60),
                            );
                        } catch (Exception $e) {
                            $avatarUrl = null;
                        }
                    }

                    return [
                        'id' => $user->uuid,
                        'name' => $user->name,
                        'surname' => $user->surname,
                        'avatar' => $avatarUrl,
                    ];
                });
        }

        return $data;
    }
}
