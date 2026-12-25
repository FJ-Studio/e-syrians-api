<?php

declare(strict_types=1);

use App\Models\Poll;
use App\Models\User;
use Livewire\Livewire;
use App\Models\Audience;
use App\Models\PollVote;
use App\Models\PollOption;
use Illuminate\Http\Request;
use App\Services\PollService;
use App\Services\BigQueryService;
use Illuminate\Support\Facades\DB;
use App\Jobs\LogPollVoteToBigQuery;
use App\Services\FileUploadService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use App\Contracts\PollServiceContract;
use App\Exceptions\PollVotingException;
use Illuminate\Support\Facades\Storage;
use App\Exceptions\PollReactionException;
use App\Http\Resources\PollOptionResource;
use App\Jobs\HardDeleteExpiredAccountsJob;
use App\Services\PollResultSnapshotService;
use App\Contracts\FileUploadServiceContract;
use App\Exceptions\AccountDeletionException;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Contracts\AccountDeletionServiceContract;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Http\Resources\PublicUserReferenceResource;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->travelTo(now()->startOfSecond());
    Queue::fake();
    Http::preventStrayRequests();
});

function retentionUser(array $attributes = []): User
{
    $user = User::factory()->create(['verified_at' => now(), ...$attributes]);
    $user->assignRole('citizen');

    return $user;
}

function retentionPoll(User $owner, array $attributes = []): Poll
{
    $poll = Poll::forceCreate([
        'question' => 'Retained community poll', 'created_by' => $owner->id,
        'start_date' => now()->subDay(), 'end_date' => now()->addDay(),
        'max_selections' => 1, 'reveal_results' => 'before-voting',
        'voters_are_visible' => false, 'is_private' => false, 'audience_only' => false,
        ...$attributes,
    ]);
    foreach (['Yes', 'No'] as $text) {
        PollOption::forceCreate(['poll_id' => $poll->id, 'option_text' => $text, 'created_by' => $owner->id]);
    }

    return $poll->load('options');
}

function retentionVote(Poll $poll, User $user, int $option = 0): void
{
    PollVote::create(['poll_id' => $poll->id, 'poll_option_id' => $poll->options[$option]->id, 'user_id' => $user->id]);
}

function retentionStoredPollState(int $pollId): array
{
    return [
        'poll' => DB::table('polls')->where('id', $pollId)->first(),
        'options' => DB::table('poll_options')->where('poll_id', $pollId)->orderBy('id')->get()->all(),
        'audience_rules' => DB::table('poll_audience_rules')->where('poll_id', $pollId)->orderBy('id')->get()->all(),
    ];
}

it('withdraws only the deleted account engagement while its active poll continues to the same deadline', function (): void {
    $owner = retentionUser();
    $other = retentionUser();
    $next = retentionUser();
    $poll = retentionPoll($owner);
    $deadline = $poll->end_date->toISOString();
    retentionVote($poll, $owner);
    retentionVote($poll, $other, 1);
    $poll->reactions()->create(['user_id' => $owner->id, 'reaction' => 'up']);
    $poll->reactions()->create(['user_id' => $other->id, 'reaction' => 'up']);
    Cache::forever("poll_{$poll->id}_ups_count", 2);
    $foreignPoll = retentionPoll($other);
    $extra = PollOption::forceCreate(['poll_id' => $foreignPoll->id, 'option_text' => 'Contribution', 'created_by' => $owner->id]);

    resolve(AccountDeletionServiceContract::class)->hardDeleteAccount($owner);

    $this->assertDatabaseMissing('users', ['id' => $owner->id]);
    expect($poll->fresh()->created_by)->toBeNull()
        ->and($poll->fresh()->end_date->toISOString())->toBe($deadline)
        ->and($poll->fresh()->votes()->pluck('user_id')->all())->toBe([$other->id])
        ->and($poll->fresh()->reactions()->pluck('user_id')->all())->toBe([$other->id])
        ->and($poll->fresh()->options()->count())->toBe(2)
        ->and($extra->fresh()->created_by)->toBeNull()
        ->and($poll->fresh()->resultSnapshot)->toBeNull()
        ->and(Cache::has("poll_{$poll->id}_ups_count"))->toBeFalse();
    $this->getJson('/polls/'.$poll->id)->assertOk()
        ->assertJsonPath('data.user.is_deleted', true)->assertJsonPath('data.user.uuid', null)
        ->assertJsonPath('data.user.name', 'Deleted user')->assertJsonPath('data.unique_voters_count', 1);
    $this->app['auth']->forgetGuards();
    $this->getJson('/polls', authHeader($next))->assertOk()->assertJsonFragment(['id' => $poll->id]);
    resolve(PollService::class)->vote($poll->id, [$poll->options[0]->id], $next->id);
    expect($poll->votes()->count())->toBe(2);
    $this->travelTo($poll->end_date);
    expect(fn () => resolve(PollService::class)->vote($poll->id, [$poll->options[0]->id], retentionUser()->id))
        ->toThrow(PollVotingException::class, 'poll_has_expired');
    resolve(PollResultSnapshotService::class)->finalizeExpiredPoll($poll->id);
    expect($poll->fresh()->resultSnapshot->unique_voters_count)->toBe(2);
});

it('removes personal ballots without changing a finalized result', function (bool $deleteOwner): void {
    $owner = retentionUser();
    $other = retentionUser();
    $poll = retentionPoll($owner, ['end_date' => now()->subSecond()]);
    retentionVote($poll, $owner);
    retentionVote($poll, $other, 1);
    $snapshot = resolve(PollResultSnapshotService::class)->finalizeExpiredPoll($poll->id);
    $before = $snapshot->fresh()->getAttributes();

    resolve(AccountDeletionServiceContract::class)->hardDeleteAccount($deleteOwner ? $owner : $other);

    expect($snapshot->fresh()->getAttributes())->toBe($before)
        ->and($poll->votes()->count())->toBe(1)
        ->and($poll->fresh()->resultSnapshot->total_votes)->toBe(2);
    $this->getJson('/polls/'.$poll->id)->assertOk()
        ->assertJsonPath('data.unique_voters_count', 2)->assertJsonPath('data.options.0.votes_count', 1)
        ->assertJsonPath('data.options.1.votes_count', 1)->assertJsonPath('data.voters_are_visible', false);
})->with([true, false]);

it('defers deletion before provider erasure when an expired ballot has not been finalized', function (): void {
    $owner = retentionUser(['avatar' => 'avatars/keep-for-retry.jpg']);
    $poll = retentionPoll($owner, ['end_date' => now()]);
    retentionVote($poll, $owner);
    $owner->createToken('retained-on-deferral');
    $files = Mockery::mock(FileUploadServiceContract::class);
    $files->shouldNotReceive('delete');
    $this->app->instance(FileUploadServiceContract::class, $files);
    $service = resolve(AccountDeletionServiceContract::class);

    expect(fn () => $service->hardDeleteAccount($owner))
        ->toThrow(AccountDeletionException::class, 'poll_result_finalization_pending');
    expect($poll->fresh()->resultSnapshot)->toBeNull()
        ->and($poll->fresh()->created_by)->toBe($owner->id)
        ->and($poll->votes()->count())->toBe(1)
        ->and($owner->fresh()->tokens()->count())->toBe(1);
    Http::assertNothingSent();
});

it('retries deferred deletion after the independent finalization command runs', function (): void {
    $owner = retentionUser();
    $poll = retentionPoll($owner, ['end_date' => now()]);
    retentionVote($poll, $owner);
    $service = resolve(AccountDeletionServiceContract::class);
    expect(fn () => $service->hardDeleteAccount($owner))->toThrow(AccountDeletionException::class);

    $this->artisan('polls:finalize-results')->assertSuccessful();
    $service->hardDeleteAccount($owner);
    $service->hardDeleteAccount($owner); // Retry after a successful erasure is harmless.

    expect($poll->fresh()->resultSnapshot->total_votes)->toBe(1)->and($poll->votes()->count())->toBe(0);
    $this->assertDatabaseMissing('users', ['id' => $owner->id]);
});

it('preserves typed saved-list restrictions after removing the creator and raw contacts', function (string $type): void {
    $owner = retentionUser();
    $member = retentionUser(['national_id' => '99887766554']);
    $outsider = retentionUser();
    $audience = Audience::forceCreate(['name' => 'Private contact list', 'user_id' => $owner->id]);
    $identifier = $type === 'email' ? $member->email : $member->national_id;
    $audience->entries()->create(['identifier_type' => $type, 'identifier' => $identifier]);
    $poll = retentionPoll($owner, ['audience_id' => $audience->id, 'audience_only' => true, 'voters_are_visible' => true]);
    expect(Poll::visibleTo($member)->whereKey($poll->id)->exists())->toBeTrue()
        ->and(Poll::visibleTo($outsider)->whereKey($poll->id)->exists())->toBeFalse();

    resolve(AccountDeletionServiceContract::class)->hardDeleteAccount($owner);

    $stored = $poll->fresh();
    expect($stored->audience_id)->toBeNull()
        ->and($stored->matchesRetainedAudience($member))->toBeTrue()
        ->and($stored->matchesRetainedAudience($outsider))->toBeFalse()
        ->and($stored->toArray())->not->toHaveKey('retained_audience')
        ->and(json_encode($stored->retained_audience))->not->toContain($identifier)
        ->and(Poll::visibleTo($member)->whereKey($poll->id)->exists())->toBeTrue()
        ->and(Poll::visibleTo($outsider)->whereKey($poll->id)->exists())->toBeFalse();
    $this->assertDatabaseMissing('audiences', ['id' => $audience->id]);
    $this->assertDatabaseMissing('audience_entries', ['audience_id' => $audience->id]);
    $this->getJson('/polls/'.$poll->id, authHeader($member))->assertOk()
        ->assertJsonPath('data.is_in_audience', true)->assertJsonPath('data.audience.allowed_voters_count', 1)
        ->assertDontSee($identifier)->assertDontSee('retained_audience');
    $this->app['auth']->forgetGuards();
    $this->getJson('/polls/'.$poll->id, authHeader($outsider))->assertForbidden();
    expect(fn () => resolve(PollService::class)->vote($poll->id, [$poll->options[0]->id], $outsider->id))
        ->toThrow(PollVotingException::class, 'user_is_not_in_poll_audience');
    expect(fn () => resolve(PollService::class)->getOptionVoters($poll->options[0]->id, 20, $outsider->id))
        ->toThrow(HttpException::class);
    expect(fn () => resolve(PollService::class)->react($poll->id, 'up', $outsider->id))
        ->toThrow(PollReactionException::class, 'poll_visible_to_targeted_audience_only');
    resolve(PollService::class)->vote($poll->id, [$poll->options[0]->id], $member->id);
    expect($poll->votes()->count())->toBe(1);
})->with(['email', 'national_id']);

it('never opens an empty or already removed saved list to everyone', function (bool $trashed): void {
    $owner = retentionUser();
    $outsider = retentionUser();
    $audience = Audience::forceCreate(['name' => 'Removed list', 'user_id' => $owner->id]);
    if ($trashed) {
        $audience->entries()->create(['identifier_type' => 'email', 'identifier' => $outsider->email]);
        $audience->delete();
    }
    $poll = retentionPoll($owner, ['audience_id' => $audience->id, 'audience_only' => true]);
    resolve(AccountDeletionServiceContract::class)->hardDeleteAccount($owner);

    expect($poll->fresh()->retained_audience)->toBe(['email' => [], 'national_id' => []])
        ->and($poll->fresh()->isVisibleTo($outsider))->toBeFalse()
        ->and(Poll::visibleTo($outsider)->whereKey($poll->id)->exists())->toBeFalse();
    $this->getJson('/polls/'.$poll->id)->assertForbidden();
})->with([false, true]);

it('does not match an identifier hash in the wrong namespace', function (): void {
    $user = retentionUser();
    $poll = retentionPoll(retentionUser(), ['created_by' => null, 'audience_only' => true,
        'retained_audience' => ['email' => [$user->national_id_hashed], 'national_id' => [$user->email_hashed]],
    ]);
    expect($poll->matchesRetainedAudience($user))->toBeFalse()
        ->and($poll->isVisibleTo($user))->toBeFalse()
        ->and(Poll::visibleTo($user)->whereKey($poll->id)->exists())->toBeFalse();
});

it('does not expose a retained private or hidden poll', function (bool $private, bool $hidden): void {
    $owner = retentionUser();
    $outsider = retentionUser();
    $poll = retentionPoll($owner, ['is_private' => $private, 'deleted_at' => $hidden ? now() : null]);
    resolve(AccountDeletionServiceContract::class)->hardDeleteAccount($owner);

    $this->getJson('/polls/'.$poll->id)->assertNotFound();
    $this->app['auth']->forgetGuards();
    $this->getJson('/polls/'.$poll->id, authHeader($outsider))->assertNotFound();
    expect(Poll::withoutGlobalScopes()->findOrFail($poll->id)->end_date->equalTo($poll->end_date))->toBeTrue();
})->with(['private' => [true, false], 'hidden' => [false, true], 'both' => [true, true]]);

it('returns a minimal localized public placeholder with no profile or account identity', function (string $locale, string $name): void {
    $poll = retentionPoll(retentionUser(), ['created_by' => null]);
    $this->getJson('/polls/'.$poll->id, ['Accept-Language' => $locale])->assertOk()
        ->assertJsonPath('data.user.name', $name)->assertJsonPath('data.user.is_deleted', true)
        ->assertJsonPath('data.user.uuid', null)->assertJsonPath('data.user.avatar', null)
        ->assertJsonPath('data.user.created_at', null)->assertJsonPath('data.user.verified_at', null)
        ->assertJsonMissingPath('data.user.email')->assertJsonMissingPath('data.user.phone');
    $option = $poll->options[0];
    $option->forceFill(['created_by' => null])->save();
    $compact = (new PollOptionResource($option->fresh()->load('user')))->resolve(Request::create('/'));
    expect($compact['user']->resolve()['is_deleted'])->toBeTrue();
})->with(['en' => ['en', 'Deleted user'], 'ar' => ['ar', 'مستخدم محذوف'], 'ku' => ['ku', 'Bikarhênerê jêbirî']]);

it('keeps active public user references unchanged apart from the additive deletion flag', function (): void {
    $user = retentionUser();
    $data = (new PublicUserReferenceResource($user))->resolve(Request::create('/'));
    expect($data['uuid'])->toEqual($user->uuid)->and($data['name'])->toBe($user->name)
        ->and($data['is_deleted'])->toBeFalse();
    $compact = (new PublicUserReferenceResource($user, true))->resolve(Request::create('/'));
    expect(array_keys($compact))->toBe(['uuid', 'name', 'surname', 'avatar', 'is_deleted'])
        ->and($compact['avatar'])->toBeNull()->and($compact['is_deleted'])->toBeFalse();
});

it('cleans only the deleted account reset tokens and database sessions', function (): void {
    $owner = retentionUser();
    $other = retentionUser();
    foreach ([$owner, $other] as $user) {
        DB::table('password_reset_tokens')->insert(['email' => $user->email, 'token' => 'test-only', 'created_at' => now()]);
        DB::table('sessions')->insert(['id' => (string) $user->uuid, 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp]);
    }
    resolve(AccountDeletionServiceContract::class)->hardDeleteAccount($owner);
    $this->assertDatabaseMissing('password_reset_tokens', ['email' => $owner->email]);
    $this->assertDatabaseMissing('sessions', ['user_id' => $owner->id]);
    $this->assertDatabaseHas('password_reset_tokens', ['email' => $other->email]);
    $this->assertDatabaseHas('sessions', ['user_id' => $other->id]);
});

it('rolls back poll unlinking and ballots if local account erasure fails then retries cleanly', function (): void {
    $owner = retentionUser();
    $poll = retentionPoll($owner);
    retentionVote($poll, $owner);
    $owner->createToken('keep-on-failure');
    $fail = true;
    User::forceDeleting(function (User $user) use ($owner, &$fail): void {
        if ($user->id === $owner->id && $fail) {
            throw new RuntimeException('Local erasure failure');
        }
    });
    $service = resolve(AccountDeletionServiceContract::class);
    expect(fn () => $service->hardDeleteAccount($owner))->toThrow(RuntimeException::class);
    expect($poll->fresh()->created_by)->toBe($owner->id)
        ->and($poll->votes()->count())->toBe(1)->and($owner->tokens()->count())->toBe(1);
    $fail = false;
    $service->hardDeleteAccount($owner);
    expect($poll->fresh()->created_by)->toBeNull()->and($poll->votes()->count())->toBe(0);
});

it('keeps the avatar reference and local data available when remote erasure fails', function (): void {
    $owner = retentionUser(['avatar' => 'avatars/retry.jpg']);
    $poll = retentionPoll($owner);
    $files = Mockery::mock(FileUploadServiceContract::class);
    $files->shouldReceive('delete')->with('avatars/retry.jpg')->once()->andReturnFalse();
    $this->app->instance(FileUploadServiceContract::class, $files);
    expect(fn () => resolve(AccountDeletionServiceContract::class)->hardDeleteAccount($owner))->toThrow(RuntimeException::class);
    expect($owner->fresh()->avatar)->toBe('avatars/retry.jpg')->and($poll->fresh()->created_by)->toBe($owner->id);
});

it('treats an already erased avatar as success on retry', function (): void {
    Storage::fake('s3');
    expect(resolve(FileUploadService::class)->delete('avatars/already-removed.jpg'))->toBeTrue();
    $owner = retentionUser(['avatar' => 'avatars/already-removed.jpg']);
    resolve(AccountDeletionServiceContract::class)->hardDeleteAccount($owner);
    $this->assertDatabaseMissing('users', ['id' => $owner->id]);
});

it('keeps the legacy sweep off while explicit deletion deadlines continue and previews remain read only', function (): void {
    expect(config('e-syrians.account_deletion.legacy_sweep_enabled'))->toBeFalse();
    $legacy = retentionUser(['deleted_at' => now()->subDays(16)]);
    $activeScheduled = retentionUser(['deletion_scheduled_for' => now()->subDay()]);
    $trashedScheduled = retentionUser(['deletion_scheduled_for' => now()->subDay(), 'deleted_at' => now()->subDay()]);
    $this->artisan('accounts:preview-deletions')->expectsOutput('Eligible accounts: 3')
        ->expectsOutput('Legacy sweep: disabled')->assertSuccessful();
    expect(User::withTrashed()->whereKey([$legacy->id, $activeScheduled->id, $trashedScheduled->id])->count())->toBe(3);
    (new HardDeleteExpiredAccountsJob())->handle(resolve(AccountDeletionServiceContract::class));
    expect(User::withTrashed()->find($legacy->id))->not->toBeNull()
        ->and(User::withTrashed()->find($activeScheduled->id))->toBeNull()
        ->and(User::withTrashed()->find($trashedScheduled->id))->toBeNull();
});

it('rejects stale create vote and reaction requests once the actor is erased', function (): void {
    $owner = retentionUser();
    $actor = retentionUser();
    $poll = retentionPoll($owner);
    resolve(AccountDeletionServiceContract::class)->hardDeleteAccount($actor);
    $service = resolve(PollService::class);
    expect(fn () => $service->vote($poll->id, [$poll->options[0]->id], $actor->id))->toThrow(PollVotingException::class, 'account_unavailable');
    expect(fn () => $service->react($poll->id, 'up', $actor->id))->toThrow(PollReactionException::class, 'account_unavailable');
    expect(fn () => $service->createPoll([], $actor->id))->toThrow(PollVotingException::class, 'account_unavailable');
    expect($poll->votes()->count())->toBe(0)->and($poll->reactions()->count())->toBe(0);
});

it('rejects stale poll edits after the author becomes unavailable', function (string $state, bool $private): void {
    $owner = retentionUser();
    $poll = retentionPoll($owner, ['is_private' => $private, 'start_date' => now()->addDay(), 'end_date' => now()->addDays(8)]);
    if ($state === 'erased') {
        resolve(AccountDeletionServiceContract::class)->hardDeleteAccount($owner);
    } elseif ($state === 'soft-deleted') {
        $owner->delete();
    } else {
        $owner->forceFill(['deletion_requested_at' => now(), 'deletion_scheduled_for' => now()->addDays(15)])->save();
    }
    $before = retentionStoredPollState($poll->id);

    expect(fn () => resolve(PollService::class)->updatePoll($poll, [
        'question' => 'Stale edit', 'duration' => 30, 'options' => ['Changed', 'Replaced'],
        'audience_only' => true, 'voters_are_visible' => true, 'gender' => ['f'],
    ], $owner->id))->toThrow(PollVotingException::class, 'account_unavailable');

    expect(retentionStoredPollState($poll->id))->toEqual($before);
})->with(['erased', 'soft-deleted', 'pending'])->with(['public' => false, 'private' => true]);

it('rechecks poll ownership under the transaction lock rather than trusting a stale bound model', function (): void {
    $originalOwner = retentionUser();
    $currentOwner = retentionUser();
    $poll = retentionPoll($originalOwner);
    DB::table('polls')->where('id', $poll->id)->update(['created_by' => $currentOwner->id]);
    $before = retentionStoredPollState($poll->id);

    expect(fn () => resolve(PollService::class)->updatePoll($poll, [
        'question' => 'Former owner edit', 'options' => ['New', 'Options'],
    ], $originalOwner->id))->toThrow(PollVotingException::class, 'not_your_poll');

    expect(retentionStoredPollState($poll->id))->toEqual($before);
    $updated = resolve(PollService::class)->updatePoll($poll, ['question' => 'Current owner edit'], $currentOwner->id);
    expect($updated->question)->toBe('Current owner edit')->and($updated->created_by)->toBe($currentOwner->id);
});

it('rejects an edit author erased after request authorization and preserves the retained poll', function (bool $private): void {
    $owner = retentionUser();
    $poll = retentionPoll($owner, ['is_private' => $private, 'start_date' => now()->addDay(), 'end_date' => now()->addDays(8)]);
    $service = resolve(PollService::class);
    $retainedState = null;

    // The controller only calls this after FormRequest authorization and
    // validation. Complete deletion at that boundary, then run the real write.
    $this->mock(PollServiceContract::class)->shouldReceive('updatePoll')->once()
        ->andReturnUsing(function (Poll $boundPoll, array $data, int $actorId) use ($owner, $service, &$retainedState): Poll {
            expect($actorId)->toBe($owner->id);
            resolve(AccountDeletionServiceContract::class)->hardDeleteAccount($owner);
            $retainedState = retentionStoredPollState($boundPoll->id);

            return $service->updatePoll($boundPoll, $data, $actorId);
        });

    $this->patchJson('/polls/'.$poll->id, [
        'question' => 'Edit after deletion', 'start_date' => now()->addDays(2)->toDateString(),
        'duration' => 30, 'options' => ['Changed', 'Replaced'], 'audience_only' => true,
        'voters_are_visible' => true, 'recaptcha_token' => 'test',
    ], authHeader($owner))->assertForbidden()->assertJsonPath('messages.0', 'account_unavailable');

    expect($retainedState)->not->toBeNull()
        ->and(retentionStoredPollState($poll->id))->toEqual($retainedState)
        ->and(DB::table('polls')->where('id', $poll->id)->value('created_by'))->toBeNull();
})->with(['public' => false, 'private' => true]);

it('does not give a new account using the released email ownership of retained polls', function (): void {
    $owner = retentionUser();
    $poll = retentionPoll($owner);
    resolve(AccountDeletionServiceContract::class)->hardDeleteAccount($owner);
    $replacement = retentionUser(['email' => $owner->email]);
    expect($replacement->uuid)->not->toBe($owner->uuid);
    $this->getJson('/polls/'.$poll->id.'/edit', authHeader($replacement))->assertForbidden();
});

it('routes admin permanent deletion through the same retention workflow', function (): void {
    $admin = retentionUser();
    $admin->assignRole('admin');
    $owner = retentionUser(['deleted_at' => now()->subDay()]);
    $poll = retentionPoll($owner);
    $this->actingAs($admin);
    Livewire::test(EditUser::class, ['record' => (string) $owner->uuid])->callAction('forceDelete');
    $this->assertDatabaseMissing('users', ['id' => $owner->id]);
    expect($poll->fresh()->created_by)->toBeNull();
});

it('routes admin bulk permanent deletion through the same retention workflow', function (): void {
    $admin = retentionUser();
    $admin->assignRole('admin');
    $owners = [retentionUser(['deleted_at' => now()->subDay()]), retentionUser(['deleted_at' => now()->subDay()])];
    $polls = array_map(fn (User $owner): Poll => retentionPoll($owner), $owners);
    $this->actingAs($admin);
    Livewire::test(ListUsers::class)->filterTable('trashed', true)->callTableBulkAction('forceDelete', $owners);
    foreach ($owners as $owner) {
        $this->assertDatabaseMissing('users', ['id' => $owner->id]);
    }
    foreach ($polls as $poll) {
        expect($poll->fresh()->created_by)->toBeNull();
    }
});

it('does not re-export a removed or unavailable actor from a delayed vote job', function (string $state): void {
    $owner = retentionUser();
    $actor = retentionUser();
    $poll = retentionPoll($owner);
    $job = new LogPollVoteToBigQuery($actor->id, $poll->id, [$poll->options[0]->id], '127.0.0.1', 'test');
    if ($state === 'erased') {
        resolve(AccountDeletionServiceContract::class)->hardDeleteAccount($actor);
    } elseif ($state === 'soft-deleted') {
        $actor->delete();
    } else {
        $actor->forceFill(['deletion_requested_at' => now(), 'deletion_scheduled_for' => now()->addDays(15)])->save();
    }
    $warehouse = Mockery::mock(BigQueryService::class);
    $warehouse->shouldReceive('isEnabled')->once()->andReturnTrue();
    $warehouse->shouldNotReceive('insertBatch');
    $job->handle($warehouse);
})->with(['erased', 'soft-deleted', 'pending']);

it('continues to export votes for an active account', function (): void {
    $actor = retentionUser();
    $poll = retentionPoll($actor);
    $warehouse = Mockery::mock(BigQueryService::class);
    $warehouse->shouldReceive('isEnabled')->once()->andReturnTrue();
    $warehouse->shouldReceive('insertBatch')->once()->with('poll_votes', Mockery::on(
        fn (array $rows): bool => count($rows) === 1 && $rows[0]['user_id'] === $actor->id && $rows[0]['poll_id'] === $poll->id,
    ));
    (new LogPollVoteToBigQuery($actor->id, $poll->id, [$poll->options[0]->id], null, null))->handle($warehouse);
});

it('excludes absent and soft-deleted voters from authorless polls before and after finalization', function (bool $finalized): void {
    $owner = retentionUser();
    $active = retentionUser();
    $trashed = retentionUser();
    $missing = retentionUser();
    $poll = retentionPoll($owner, ['voters_are_visible' => true, 'end_date' => $finalized ? now()->subSecond() : now()->addDay()]);
    foreach ([$active, $trashed, $missing] as $voter) {
        retentionVote($poll, $voter);
    }
    if ($finalized) {
        resolve(PollResultSnapshotService::class)->finalizeExpiredPoll($poll->id);
    }
    $trashed->delete();
    $missing->forceDelete(); // Simulate pre-existing legacy dangling rows.
    resolve(AccountDeletionServiceContract::class)->hardDeleteAccount($owner);

    $this->getJson('/polls/option-voters?poll_option_id='.$poll->options[0]->id, authHeader($active))
        ->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.id', (string) $active->uuid);
})->with(['active' => [false], 'finalized' => [true]]);

it('serializes voter rows safely when a user disappears during eager loading', function (): void {
    $owner = retentionUser();
    $poll = retentionPoll($owner, ['voters_are_visible' => true]);
    $active = retentionUser();
    $trashed = retentionUser();
    $trashed->delete();
    $rows = collect([null, $active, $trashed])->map(function (?User $user): PollVote {
        return (new PollVote())->setRelation('user', $user);
    });
    $option = $poll->options[0];
    $option->setRelation('latestVoters', $rows);
    $preview = (new PollOptionResource($option))->resolve(Request::create('/'))['voters_preview'];
    expect($preview->all())->toHaveCount(1)
        ->and($preview[0]['id'])->toBe($active->uuid);

    $this->mock(PollServiceContract::class)->shouldReceive('getOptionVoters')->once()
        ->andReturn(new LengthAwarePaginator($rows, 3, 20));
    $this->getJson('/polls/option-voters?poll_option_id='.$option->id, authHeader($owner))
        ->assertOk()->assertJsonCount(1, 'data.data')
        ->assertJsonPath('data.data.0.id', (string) $active->uuid);
});

it('refuses migration rollback rather than inventing authors or dropping retained audience restrictions', function (): void {
    $owner = retentionUser();
    $poll = retentionPoll($owner);
    resolve(AccountDeletionServiceContract::class)->hardDeleteAccount($owner);
    $migration = require database_path('migrations/2026_11_25_000001_allow_retained_polls_without_authors.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'lossless rollback');
    expect($poll->fresh()->created_by)->toBeNull();
});
