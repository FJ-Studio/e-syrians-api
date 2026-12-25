<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Poll;
use App\Models\User;
use RuntimeException;
use App\Models\Audience;
use App\Models\PollOption;
use App\Models\FeatureRequest;
use App\Models\UserVerification;
use App\Models\FeatureRequestVote;
use Illuminate\Support\Facades\DB;
use App\Enums\AudienceEntryTypeEnum;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Cache;
use App\Contracts\FileUploadServiceContract;
use App\Exceptions\AccountDeletionException;
use App\Contracts\AccountDeletionServiceContract;

/**
 * Two-stage account-deletion workflow:
 *
 *  1) requestDeletion() — password-verified. Sets both timestamps
 *     (requested_at = now, scheduled_for = now + 15 days).
 *     Sessions/tokens are intentionally NOT revoked here — the
 *     user's session must survive so they can cancel or check
 *     status during the 15-day grace window. Every other
 *     authenticated route is blocked by
 *     `EnsureAccountNotPendingDeletion`; only cancel-deletion,
 *     deletion-status and logout remain reachable.
 *
 *  2) cancelDeletion() — password-verified. Clears both timestamps.
 *
 *  3) hardDeleteAccount() — invoked by the daily scheduled job
 *     once the scheduled_for timestamp has passed. Cascades
 *     cleanup of the user's personal rows (votes, reactions,
 *     verifications, audiences, notifications, devices, avatar)
 *     while retaining polls with unlinked authorship,
 *     and forceDeletes the User row (which finally cascades any
 *     lingering Sanctum tokens via HasApiTokens).
 */
final class AccountDeletionService implements AccountDeletionServiceContract
{
    /**
     * Grace period between request and hard delete. Kept as a class
     * constant so tests can reference it without hard-coding "15".
     */
    public const GRACE_DAYS = 15;

    public function __construct(
        private readonly FileUploadServiceContract $fileUploadService,
    ) {
    }

    public function requestDeletion(User $user, string $password): array
    {
        if (! is_string($user->password) || ! Hash::check($password, $user->password)) {
            throw new AccountDeletionException('invalid_password', 422);
        }

        if ($user->hasPendingDeletion()) {
            // Idempotency: rather than double-set the timestamps (and
            // reset the grace-period clock), surface the already-
            // pending state to the caller so they can render the
            // banner instead of a success toast.
            throw new AccountDeletionException(
                'account_deletion_already_pending',
                422,
                $this->getDeletionStatus($user),
            );
        }

        $user->forceFill([
            'deletion_requested_at' => now(),
            'deletion_scheduled_for' => now()->addDays(self::GRACE_DAYS),
        ])->save();

        // NOTE: we intentionally do NOT revoke Sanctum tokens here.
        // The whole purpose of the `EnsureAccountNotPendingDeletion`
        // middleware is to keep the user's session alive during the
        // 15-day grace window so they can cancel the deletion or
        // check status. Revoking tokens would sign the user out and
        // strand them at the login screen — killing the ability to
        // cancel. Tokens are cleaned up only when the user row is
        // forceDeleted by `HardDeleteExpiredAccountsJob` (cascades
        // via `HasApiTokens`).

        // TODO: hook up a Resend-backed AccountDeletionRequested
        // notification when the app grows a generic mail wiring.
        // Deferred: e-syrians currently only sends transactional
        // mail through `Mail::to($user->email)->queue(...)` from
        // PasswordService — no Notification-channel plumbing yet.
        // $user->notify(new AccountDeletionRequested($user->deletion_scheduled_for));

        return $this->getDeletionStatus($user->refresh());
    }

    public function cancelDeletion(User $user, string $password): array
    {
        if (! is_string($user->password) || ! Hash::check($password, $user->password)) {
            throw new AccountDeletionException('invalid_password', 422);
        }

        if (! $user->hasPendingDeletion()) {
            throw new AccountDeletionException(
                'account_deletion_not_pending',
                422,
                $this->getDeletionStatus($user),
            );
        }

        $user->forceFill([
            'deletion_requested_at' => null,
            'deletion_scheduled_for' => null,
        ])->save();

        // TODO: hook up a Resend-backed AccountDeletionCancelled
        // notification (see requestDeletion() for why this is deferred).
        // $user->notify(new AccountDeletionCancelled());

        return $this->getDeletionStatus($user->refresh());
    }

    public function getDeletionStatus(User $user): array
    {
        return [
            'deletion_requested_at' => $user->deletion_requested_at?->toIso8601String(),
            'deletion_scheduled_for' => $user->deletion_scheduled_for?->toIso8601String(),
            'is_pending' => $user->hasPendingDeletion(),
            // Surfaced so mobile + web can gate the destructive
            // form on whether the user actually has a password to
            // re-enter. Social-only signups (Google / Apple with
            // no password ever set) get a "set a password first"
            // CTA instead of a 422 dead-end from Hash::check().
            // The backend still enforces `Hash::check` on write;
            // this flag is purely for UX correctness.
            'requires_password' => is_string($user->password) && $user->password !== '',
        ];
    }

    /**
     * Retain public poll content, erase personal account data, then
     * hard-delete the user row. Some FKs have `cascadeOnDelete`
     * (devices, audiences, feature_request_votes) so they'd
     * disappear automatically on forceDelete — but we clear them
     * explicitly here so the account cleanup is auditable at one
     * boundary. All local writes roll back together on failure.
     * External provider erasure must be retry-safe independently.
     */
    public function hardDeleteAccount(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $current = User::withTrashed()->lockForUpdate()->find($user->id);
            if ($current === null) {
                return;
            }
            $pollIds = $this->prepareRetainedPolls($current);
            $this->eraseAccount($current);
            $this->forgetPollCaches($pollIds);
            DB::afterCommit(fn () => $this->forgetPollCaches($pollIds));
        });
    }

    /**
     * Serialize with poll voting/finalization before any provider erasure.
     * Deletion never creates snapshots; an incomplete expired result retries
     * only after the independent poll lifecycle has finalized it.
     *
     * @return list<int>
     */
    private function prepareRetainedPolls(User $user): array
    {
        $audiences = Audience::withTrashed()->where('user_id', $user->id)->select('id');
        $polls = Poll::withTrashed()->withoutGlobalScope('public_polls')
            ->where(function ($query) use ($user, $audiences): void {
                $query->where('created_by', $user->id)
                    ->orWhereHas('votes', fn ($votes) => $votes->where('user_id', $user->id))
                    ->orWhereHas('reactions', fn ($reactions) => $reactions->where('user_id', $user->id))
                    ->orWhereIn('id', PollOption::withTrashed()->where('created_by', $user->id)->select('poll_id'))
                    ->orWhereIn('audience_id', $audiences);
            })->orderBy('id')->lockForUpdate()->get();

        foreach ($polls as $poll) {
            if ($poll->end_date->lte(now()) && $poll->votes()->where('user_id', $user->id)->exists()
                && ! $poll->resultSnapshot()->exists()) {
                throw new AccountDeletionException('poll_result_finalization_pending', 409);
            }
            if ($poll->audience_id !== null) {
                $audience = Audience::withTrashed()->whereKey($poll->audience_id)->where('user_id', $user->id)->first();
                if ($audience !== null) {
                    $membership = [];
                    foreach (AudienceEntryTypeEnum::cases() as $type) {
                        $membership[$type->value] = $audience->trashed() ? [] : DB::table('audience_entries')
                            ->where('audience_id', $audience->id)->where('identifier_type', $type->value)
                            ->pluck('identifier_hashed')->all();
                    }
                    $poll->forceFill(['retained_audience' => $membership, 'audience_id' => null])->save();
                }
            }
            if ($poll->created_by === $user->id) {
                $poll->forceFill(['created_by' => null])->save();
            }
        }
        PollOption::withTrashed()->where('created_by', $user->id)->update(['created_by' => null]);

        return $polls->modelKeys();
    }

    /** @param list<int> $pollIds */
    private function forgetPollCaches(array $pollIds): void
    {
        foreach ($pollIds as $pollId) {
            Cache::forget("poll_{$pollId}_ups_count");
            Cache::forget("poll_{$pollId}_downs_count");
            Cache::forget("poll:v2:{$pollId}:audience");
        }
    }

    private function eraseAccount(User $user): void
    {
        // Revoke before deleting any data. A transient Apple/config failure
        // leaves the row + encrypted grant available to the next daily sweep.
        AppleAuthService::revokeForUser($user);

        // Keep the provider session IDs until erasure succeeds. The scheduled
        // deletion sweep retries failures; disabling the feature is not an exemption.
        resolve(IdentityVerificationService::class)->eraseSessions($user);

        // Keep the pointer and account for retry if avatar erasure fails.
        if ($user->avatar) {
            if (! $this->fileUploadService->delete($user->avatar)) {
                throw new RuntimeException('Account avatar erasure failed; deletion will be retried.');
            }
        }

        // Reactions, votes — hard-delete (personal engagement data,
        // no cascade on the users FK). Content and finalized
        // aggregates survive independently.
        // Neither model uses SoftDeletes so plain ->delete() is
        // already a hard delete.
        $user->reactions()->delete();
        $user->votes()->delete();

        // Verifications this user issued or received — hard-delete
        // (peer-verification history is personal data). UserVerification
        // uses SoftDeletes so we route through the query builder's
        // forceDelete() to bypass the soft-delete trait and actually
        // remove the rows. Both directions reference `users.id`
        // without cascade so we clear them explicitly.
        UserVerification::query()->where('user_id', $user->id)->forceDelete();
        UserVerification::query()->where('verifier_id', $user->id)->forceDelete();

        // Polls/options were unlinked above, not deleted. Active polls retain
        // their deadline and other people's votes; final snapshots stay intact.

        // Feature requests authored by this user — hard-delete
        // (personal content). FeatureRequest uses SoftDeletes so
        // ->delete() alone would only set deleted_at and leave a
        // ghost row behind. Go through the query builder to bypass
        // the SoftDeletes trait.
        FeatureRequest::query()->where('created_by', $user->id)->forceDelete();

        // Feature-request votes cast by this user — hard-delete
        // (engagement history tied to the user identity). The
        // feature_request_votes table has NO FK cascade on
        // user_id (only on feature_request_id), so without this
        // explicit cleanup these rows become orphans pointing at
        // a nonexistent user id.
        FeatureRequestVote::query()->where('user_id', $user->id)->delete();

        // Audit trail + profile-update history — hard-delete
        // (bound to the user id, no value once the user row is gone).
        $user->profileUpdates()->delete();

        // Notifications on this user (Laravel's built-in table) —
        // hard-delete (personal inbox).
        $user->notifications()->delete();

        // Devices — hard-delete (personal push-subscription rows).
        // FK cascades, but call explicitly so the Expo device
        // registrations are gone before the user id vanishes
        // (avoids orphaned records if the cascade races with an
        // in-flight push write).
        $user->devices()->delete();

        // Include trashed lists. FK cascades remove their entries/audits;
        // only the minimal retained poll access rules survive above.
        Audience::withTrashed()->where('user_id', $user->id)->forceDelete();

        DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        DB::table('sessions')->where('user_id', $user->id)->delete();

        // suspicious_activities: RETAINED for moderation history; the FK
        // is `ON DELETE SET NULL` (see the 2026_08_23 migration) so the
        // row survives the User forceDelete below with `user_id = NULL`.
        // Fraud-review pipeline still has the evidence + rule triggers;
        // we just lose the pointer to the (now-deleted) actor. This is
        // the deliberate product decision so a re-registered account
        // can't wipe its abuse trail by triggering account deletion.

        // Kill any lingering Sanctum tokens (belt-and-braces before
        // the User forceDelete cascades them via HasApiTokens).
        $user->tokens()->delete();

        // Finally, hard-delete the user row (bypasses SoftDeletes).
        $user->forceDelete();
    }
}
