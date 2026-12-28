<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use App\Models\Promises\Promise;
use Illuminate\Support\Facades\Http;
use App\Enums\Promises\SummaryStatus;
use Illuminate\Support\Facades\Queue;
use App\Models\Promises\PromiseUpdate;
use App\Models\Promises\PromiseSummary;
use Illuminate\Database\QueryException;
use App\Enums\Promises\PublicationEvent;
use App\Enums\Promises\PublicationStatus;
use Tests\Support\PromiseFoundationFixture;
use App\Models\Promises\PromisePublicVersion;
use App\Models\Promises\PromiseUpdateRevision;
use App\Models\Promises\PromiseSummaryRefreshRequest;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Queue::fake();
});

function takedownEditor(): User
{
    return User::factory()->create()->assignRole('admin');
}

function takedownUpdate(
    PromisePublicVersion $version,
    User $author,
    User $editor,
    string $body = 'A fictional report about the centre.',
): PromiseUpdateRevision {
    $update = $version->promise->updates()->create(['submitted_by' => $author->id]);

    return PromiseFoundationFixture::timelineUpdate($update, $version, $author, $editor, 1, $body);
}

function takedownSummary(PromisePublicVersion $version, string $locale = 'en', SummaryStatus $status = SummaryStatus::Current): PromiseSummary
{
    return $version->summaries()->create([
        'language' => $locale,
        'status' => $status,
        'text' => 'A fictional summary of the material visible at that version.',
        'input_fingerprint' => str_repeat('a', 64),
        'policy_version' => 'fixture-1',
        'generated_at' => now(),
    ]);
}

function takedownRefresh(PromisePublicVersion $version): PromiseSummaryRefreshRequest
{
    return PromiseSummaryRefreshRequest::query()->create([
        'public_version_id' => $version->id,
        'requested_at' => now(),
    ]);
}

it('requires admin access, a private reason, and the exact parent public version for takedowns', function (bool $wholePromise): void {
    $author = User::factory()->create(['verified_at' => now()]);
    $editor = takedownEditor();
    $version = PromiseFoundationFixture::published($author, $editor);
    $update = takedownUpdate($version, $author, $editor)->timelineUpdate;
    $prefix = $wholePromise ? '/editorial/promises/' : '/editorial/promise-updates/';
    $uuid = $wholePromise ? $version->promise->uuid : $update->uuid;
    $path = $prefix.$uuid.'/unpublish';
    $input = ['expected_public_version' => 1, 'reason' => 'Remove confidential information.'];

    $this->postJson($path, $input)->assertUnauthorized();
    Sanctum::actingAs($author);
    $this->postJson($path, $input)->assertForbidden();
    Sanctum::actingAs($editor);
    $this->postJson($prefix.Str::uuid().'/unpublish', $input)->assertNotFound();
    $this->postJson($path, ['expected_public_version' => 1, 'reason' => '  '])->assertUnprocessable()
        ->assertJsonValidationErrors('reason', 'messages');
    $this->postJson($path, ['reason' => 'Missing version.'])->assertUnprocessable()
        ->assertJsonValidationErrors('expected_public_version', 'messages');
    $this->postJson($path, [...$input, 'changed_by' => $author->id])->assertUnprocessable();
    $this->postJson($path, [...$input, 'expected_public_version' => 2])->assertConflict()
        ->assertJsonPath('data.code', 'promise_publication_conflict');

    $editor->forceFill(['deletion_requested_at' => now(), 'deletion_scheduled_for' => now()->addDays(15)])->save();
    $this->postJson($path, $input)->assertForbidden();
    $this->assertDatabaseCount('promise_public_versions', 1);
    expect($version->promise->fresh()->getAttribute('publication_status'))->toBe(PublicationStatus::Published)
        ->and($update->takedown()->exists())->toBeFalse();
})->with(['whole promise' => [true], 'timeline update' => [false]]);

it('unpublishes a promise and all public history without deleting its audit or changing another promise', function (): void {
    $author = User::factory()->create(['verified_at' => now()]);
    $editor = takedownEditor();
    $first = PromiseFoundationFixture::published($author, $editor);
    $head = PromiseFoundationFixture::advance($first->revision, 2, PublicationEvent::UpdatePublished, $editor);
    $update = takedownUpdate($head, $author, $editor);
    $promise = $first->promise;
    $other = PromiseFoundationFixture::published($author, $editor);
    $otherSummary = takedownSummary($other);
    $otherRefresh = takedownRefresh($other);
    $olderSummary = takedownSummary($first, status: SummaryStatus::Stale);
    $currentSummary = takedownSummary($head);
    $oldRefresh = takedownRefresh($first);
    $inFlight = takedownRefresh($head);
    expect($head->timeline()->count())->toBe(1);

    Sanctum::actingAs($editor);
    $path = '/editorial/promises/'.$promise->uuid.'/unpublish';
    $reason = 'A private whole-promise takedown reason.';
    $this->postJson($path, ['expected_public_version' => 2, 'reason' => $reason])
        ->assertOk()->assertJsonPath('data.promise_id', $promise->uuid)->assertJsonPath('data.update_id', null)
        ->assertJsonPath('data.public_version', 3)->assertJsonPath('data.event', 'promise_unpublished')->assertDontSee($reason);

    $event = $promise->latestPublicVersion()->firstOrFail();
    expect($event->getAttribute('changed_by'))->toBe($editor->id)
        ->and($event->getAttribute('private_reason'))->toBe($reason)
        ->and($event->getAttribute('promise_revision_id'))->toBe($first->revision->id)
        ->and($event->toArray())->not->toHaveKey('private_reason')
        ->and($promise->fresh()->getAttribute('publication_status'))->toBe(PublicationStatus::Unpublished);
    expect(Promise::query()->publiclyVisible()->whereKey($promise)->exists())->toBeFalse()
        ->and(PromisePublicVersion::query()->publiclyVisible()->whereKey([$first->id, $head->id, $event->id])->count())->toBe(0)
        ->and(PromiseUpdate::query()->publiclyVisible()->whereKey($update->timelineUpdate)->exists())->toBeFalse()
        ->and($head->timeline()->exists())->toBeFalse()
        ->and($head->timelineForAudit()->sole()->id)->toBe($update->id)
        ->and($update->fresh()->getAttribute('visible_until_version'))->toBeNull();
    foreach ([$olderSummary, $currentSummary] as $summary) {
        expect($summary->fresh()->status)->toBe(SummaryStatus::Unavailable)
            ->and($summary->fresh()->text)->toBeNull()
            ->and($summary->fresh()->invalidated_at)->not->toBeNull();
    }
    expect($oldRefresh->fresh()->cancelled_at)->not->toBeNull()
        ->and($inFlight->fresh()->cancelled_at)->not->toBeNull()
        ->and($inFlight->withCurrentPublication(fn () => throw new LogicException('A cancelled job must not write.')))->toBeFalse()
        ->and($otherRefresh->fresh()->cancelled_at)->toBeNull()
        ->and(PromiseSummaryRefreshRequest::query()->ready()->pluck('public_version_id')->all())->toBe([$other->id])
        ->and(PromiseSummary::query()->publiclyDisplayable()->pluck('id')->all())->toBe([$otherSummary->id]);
    $this->assertDatabaseMissing('promise_summary_refresh_requests', ['public_version_id' => $event->id]);
    $this->postJson($path, ['expected_public_version' => 3, 'reason' => $reason])->assertConflict();
    $this->postJson('/editorial/promise-updates/'.$update->timelineUpdate->uuid.'/unpublish', [
        'expected_public_version' => 3, 'reason' => $reason,
    ])->assertConflict();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('hides every revision of a taken-down update from public history while retaining unrelated updates', function (): void {
    $author = User::factory()->create();
    $editor = takedownEditor();
    $first = PromiseFoundationFixture::published($author, $editor);
    $promise = $first->promise;
    $old = takedownUpdate($first, $author, $editor, 'First fictional wording.');
    $next = PromiseFoundationFixture::advance($first->revision, 2, PublicationEvent::UpdatePublished, $editor);
    $old->update(['visible_until_version' => 2]);
    $replacement = PromiseFoundationFixture::timelineUpdate($old->timelineUpdate, $next, $author, $editor, 2, 'Second fictional wording.');
    $kept = takedownUpdate($first, $author, $editor, 'An unrelated timeline update.');
    $summary = takedownSummary($next);
    $inFlight = takedownRefresh($next);
    $update = $old->timelineUpdate;
    expect($first->timeline()->whereKey($old)->exists())->toBeTrue()
        ->and($next->timeline()->whereKey($replacement)->exists())->toBeTrue()
        ->and(PromiseSummaryRefreshRequest::query()->ready()->sole()->getKey())->toBe($next->id);

    Sanctum::actingAs($editor);
    $path = '/editorial/promise-updates/'.$update->uuid.'/unpublish';
    $reason = 'Private timeline moderation reason.';
    $this->postJson($path, ['expected_public_version' => 2, 'reason' => $reason])->assertOk()
        ->assertJsonPath('data.promise_id', $promise->uuid)->assertJsonPath('data.update_id', $update->uuid)
        ->assertJsonPath('data.public_version', 3)->assertJsonPath('data.event', 'update_unpublished')->assertDontSee($reason);

    $removed = $promise->latestPublicVersion()->firstOrFail();
    expect($removed->takenDownUpdate->id)->toBe($update->id)
        ->and($update->takedown()->sole()->id)->toBe($removed->id)
        ->and($removed->getAttribute('private_reason'))->toBe($reason)
        ->and($replacement->fresh()->getAttribute('visible_until_version'))->toBe(3)
        ->and($kept->fresh()->getAttribute('visible_until_version'))->toBeNull()
        ->and($promise->fresh()->getAttribute('publication_status'))->toBe(PublicationStatus::Published);
    foreach ([$first, $next, $removed] as $version) {
        expect($version->timeline()->sole()->id)->toBe($kept->id);
    }
    expect($first->timelineForAudit()->whereKey($old)->exists())->toBeTrue()
        ->and($next->timelineForAudit()->whereKey($replacement)->exists())->toBeTrue()
        ->and(PromiseUpdateRevision::query()->publiclyVisible()->whereKey([$old->id, $replacement->id])->count())->toBe(0)
        ->and(PromiseUpdate::query()->publiclyVisible()->whereKey($update)->exists())->toBeFalse()
        ->and($summary->fresh()->text)->toBeNull()
        ->and($inFlight->withCurrentPublication(fn () => throw new LogicException('An old worker must not persist.')))->toBeFalse();

    // A legacy or incorrectly written late row still cannot pass the public selector.
    $late = takedownSummary($next, 'ar');
    expect(PromiseSummary::query()->publiclyDisplayable()->whereKey($late)->exists())->toBeFalse();
    $refresh = PromiseSummaryRefreshRequest::query()->ready()->sole();
    expect($refresh->getKey())->toBe($removed->id)
        ->and($refresh->withCurrentPublication(function (PromisePublicVersion $sanitized) use ($kept): void {
            expect($sanitized->timeline()->sole()->id)->toBe($kept->id);
            takedownSummary($sanitized);
        }))->toBeTrue()
        ->and(PromiseSummary::query()->publiclyDisplayable()->sole()->publicVersion->id)->toBe($removed->id);

    $this->postJson($path, ['expected_public_version' => 3, 'reason' => $reason])->assertConflict();
    $this->assertDatabaseCount('promise_public_versions', 3);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('does not let an approved replacement bring back a taken-down update', function (): void {
    $author = User::factory()->create(['verified_at' => now()]);
    $editor = takedownEditor();
    $first = PromiseFoundationFixture::published($author, $editor);
    $promise = $first->promise;
    Sanctum::actingAs($author);
    $input = $this->postJson('/promises/'.$promise->uuid.'/updates', [
        'body' => 'A fictional timeline report submitted for review.', 'original_language' => 'en',
    ])->assertCreated()->json('data.id');

    Sanctum::actingAs($editor);
    $path = "/editorial/promise-contributions/$input/approve";
    $update = $this->postJson($path, ['expected_version' => 1])->assertOk()->json('data.update_id');
    Sanctum::actingAs($author);
    $this->patchJson("/promise-contributions/$input", [
        'expected_version' => 1, 'body' => 'A replacement fictional timeline report.',
    ])->assertOk();
    Sanctum::actingAs($editor);
    $this->postJson("/editorial/promise-updates/$update/unpublish", [
        'expected_public_version' => 2, 'reason' => 'Remove the published update.',
    ])->assertOk();
    $this->postJson($path, ['expected_version' => 2])->assertConflict()
        ->assertJsonPath('data.code', 'promise_publication_conflict');
    $this->assertDatabaseCount('promise_update_revisions', 1);
    expect($promise->latestPublicVersion()->firstOrFail()->timeline()->count())->toBe(0);
});

it('rolls back the audit, visibility, summary invalidation and cancellation when the clean refresh write fails', function (): void {
    $author = User::factory()->create();
    $editor = takedownEditor();
    $head = PromiseFoundationFixture::published($author, $editor);
    $update = takedownUpdate($head, $author, $editor);
    $summary = takedownSummary($head);
    $refresh = takedownRefresh($head);
    Sanctum::actingAs($editor);

    PromiseSummaryRefreshRequest::creating(fn () => throw new RuntimeException('Fictional refresh storage failure.'));
    $this->postJson('/editorial/promise-updates/'.$update->timelineUpdate->uuid.'/unpublish', [
        'expected_public_version' => 1, 'reason' => 'This write must roll back.',
    ])->assertServerError();

    $this->assertDatabaseCount('promise_public_versions', 1);
    $this->assertDatabaseCount('promise_summary_refresh_requests', 1);
    expect($update->timelineUpdate->takedown()->exists())->toBeFalse()
        ->and($update->fresh()->getAttribute('visible_until_version'))->toBeNull()
        ->and($head->timeline()->sole()->id)->toBe($update->id)
        ->and($summary->fresh()->invalidated_at)->toBeNull()
        ->and($summary->fresh()->text)->not->toBeNull()
        ->and($refresh->fresh()->cancelled_at)->toBeNull();
});

it('rejects a takedown audit pointing to an update on a different promise at the database level', function (): void {
    $author = User::factory()->create();
    $editor = takedownEditor();
    $one = PromiseFoundationFixture::published($author, $editor);
    $other = PromiseFoundationFixture::published($author, $editor);
    $update = takedownUpdate($other, $author, $editor);

    expect(fn () => $one->promise->publicVersions()->create([
        'version' => 2,
        'promise_revision_id' => $one->revision->id,
        'event' => PublicationEvent::UpdateUnpublished,
        'takedown_update_id' => $update->timelineUpdate->id,
        'published_at' => now(),
    ]))->toThrow(QueryException::class);
});
