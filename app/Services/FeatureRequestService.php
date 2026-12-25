<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\UserBlock;
use App\Models\FeatureRequest;
use App\Models\FeatureRequestVote;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use App\Enums\FeatureRequestStatusEnum;
use Illuminate\Database\Eloquent\Builder;
use App\Exceptions\FeatureRequestException;
use App\Contracts\FeatureRequestServiceContract;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;

class FeatureRequestService implements FeatureRequestServiceContract
{
    private const PER_PAGE = 20;

    public function getPaginatedFeatureRequests(string $sort, ?string $status, ?int $userId): LengthAwarePaginator
    {
        $query = $this->buildQuery($userId);

        // Unknown / null status → no filter. Valid enum value → apply the
        // corresponding timeline-column filter. This preserves the existing
        // "ignore invalid input silently" behaviour.
        $stage = $status !== null ? FeatureRequestStatusEnum::tryFrom($status) : null;
        if ($stage !== null) {
            $this->applyStatusFilter($query, $stage);
        }

        $this->applySort($query, $sort);

        $features = $query->paginate(self::PER_PAGE);
        resolve(IdentityVerificationStatus::class)->preload($features->getCollection()->pluck('user')->filter());

        return $features;
    }

    public function getFeatureRequestById(int $id, ?int $userId): FeatureRequest
    {
        /** @var FeatureRequest */
        return $this->buildQuery($userId)->findOrFail($id);
    }

    public function createFeatureRequest(array $data, int $userId): FeatureRequest
    {
        $feature = new FeatureRequest([
            'title' => $data['title'],
            'description' => $data['description'],
        ]);
        $feature->created_by = $userId;
        $feature->save();

        return $feature->fresh();
    }

    public function vote(int $featureId, string $direction, int $userId): string
    {
        if (! in_array($direction, ['up', 'down'], true)) {
            throw new FeatureRequestException('invalid_vote_direction', 400);
        }

        $feature = UserBlock::excludeFor(FeatureRequest::query(), 'feature_requests.created_by', $userId)->findOrFail($featureId);

        // We treat a soft-deleted feature as gone for voting purposes.
        if ($feature->trashed()) {
            throw new FeatureRequestException('feature_request_unavailable', 404);
        }

        // Wrap in a transaction so the read-then-write is atomic against
        // concurrent double-clicks. The unique (feature_request_id, user_id)
        // index provides a last-resort safety net. If two concurrent requests
        // both see null and race to insert, the loser hits the unique
        // constraint — we catch that and retry once, which will then find
        // the winning row via lockForUpdate and proceed normally.
        try {
            $result = $this->executeVote($feature, $direction, $userId);
        } catch (UniqueConstraintViolationException) {
            // Retry once — the second attempt will find the row inserted
            // by the concurrent winner and handle it as an existing vote.
            $result = $this->executeVote($feature, $direction, $userId);
        }

        $this->forgetVoteCaches($feature->id);

        return $result;
    }

    public function unvote(int $featureId, int $userId): void
    {
        $feature = UserBlock::excludeFor(FeatureRequest::query(), 'feature_requests.created_by', $userId)->findOrFail($featureId);

        $deleted = FeatureRequestVote::where('feature_request_id', $feature->id)
            ->where('user_id', $userId)
            ->delete();

        if ($deleted > 0) {
            $this->forgetVoteCaches($feature->id);
        }
    }

    /**
     * Admin: set or clear timeline stamps. Only keys present in `$stamps` are
     * touched. The plan explicitly keeps ordering invariants (coded ≤ tested ≤
     * deployed) as soft advisories surfaced in the UI, not as hard DB/service
     * constraints — admins sometimes need to correct mistakes by stamping
     * out-of-order on purpose.
     */
    public function setTimeline(int $featureId, array $stamps): FeatureRequest
    {
        $allowed = ['coded_at', 'tested_at', 'deployed_at'];
        $updates = [];

        foreach ($allowed as $col) {
            if (array_key_exists($col, $stamps)) {
                $updates[$col] = $stamps[$col];
            }
        }

        $feature = FeatureRequest::findOrFail($featureId);

        if ($feature->trashed()) {
            throw new FeatureRequestException('feature_request_unavailable', 404);
        }

        if ($updates !== []) {
            $feature->forceFill($updates)->save();
        }

        // Reload with the same eager shape callers of getFeatureRequestById use
        // so the resource renders the same envelope (score, counts, status).
        return $this->getFeatureRequestById($feature->id, null);
    }

    /**
     * Admin: soft-delete with a required reason for the audit trail.
     */
    public function softDelete(int $featureId, string $reason): void
    {
        $feature = FeatureRequest::findOrFail($featureId);

        // Save the reason separately so it's still available on the row after
        // the soft-delete write (doing both in a single save() would still work
        // but this order makes the intent obvious).
        $feature->forceFill(['deletion_reason' => $reason])->save();
        $feature->delete();

        $this->forgetVoteCaches($feature->id);
    }

    /**
     * Admin: restore a soft-deleted feature and clear the deletion_reason.
     * Idempotent — a restore on a live feature is a no-op.
     */
    public function restore(int $featureId): void
    {
        $feature = FeatureRequest::withTrashed()->findOrFail($featureId);

        if (! $feature->trashed()) {
            return;
        }

        $feature->restore();
        $feature->forceFill(['deletion_reason' => null])->save();

        $this->forgetVoteCaches($feature->id);
    }

    /**
     * Execute the vote transaction. Extracted so the caller can retry on
     * unique-constraint races.
     */
    private function executeVote(FeatureRequest $feature, string $direction, int $userId): string
    {
        return DB::transaction(function () use ($feature, $direction, $userId): string {
            $existing = FeatureRequestVote::where('feature_request_id', $feature->id)
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->first();

            if ($existing === null) {
                FeatureRequestVote::create([
                    'feature_request_id' => $feature->id,
                    'user_id' => $userId,
                    'vote' => $direction,
                ]);

                return 'added';
            }

            if ($existing->vote === $direction) {
                $existing->delete();

                return 'removed';
            }

            $existing->update(['vote' => $direction]);

            return 'switched';
        });
    }

    /**
     * Bust the up/down count caches for a feature. Called on every write.
     */
    private function forgetVoteCaches(int $featureId): void
    {
        Cache::forget("feature_request_{$featureId}_ups_count");
        Cache::forget("feature_request_{$featureId}_downs_count");
    }

    /**
     * Base query with aggregate counts and — when authenticated — the
     * current user's vote direction pulled in a single round trip.
     * Mirrors PollService::buildPollQuery.
     *
     * @return Builder<FeatureRequest>
     */
    private function buildQuery(?int $userId): Builder
    {
        return UserBlock::excludeFor(FeatureRequest::query(), 'feature_requests.created_by', $userId)
            ->with(['user' => fn (Relation $relation) => $relation->getQuery()->withExists('approvedIdentityChecks')])
            ->withCount([
                'ups as ups_aggregate_count',
                'downs as downs_aggregate_count',
            ])
            ->when($userId !== null, function (Builder $query) use ($userId): void {
                $query->withExists([
                    'ups as has_upvoted' => fn ($q) => $q->where('user_id', $userId),
                    'downs as has_downvoted' => fn ($q) => $q->where('user_id', $userId),
                ]);
            });
    }

    /**
     * Delegate to the `atStage` scope on the model — single source of
     * truth shared with the Filament admin filter.
     *
     * @param  Builder<FeatureRequest>  $query
     */
    private function applyStatusFilter(Builder $query, FeatureRequestStatusEnum $stage): void
    {
        $query->atStage($stage);
    }

    private function applySort(Builder $query, string $sort): void
    {
        match ($sort) {
            'shipped' => $query
                ->whereNotNull('deployed_at')
                ->latest('deployed_at')->latest(),
            'popular' => $query
                ->orderByRaw('(ups_aggregate_count - downs_aggregate_count) DESC')->latest(),
            // 'newest' and any unknown value
            default => $query->latest(),
        };
    }
}
