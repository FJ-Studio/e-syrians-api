<?php

declare(strict_types=1);

use Tests\TestCase;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use App\Enums\Promises\SummaryLocale;
use App\Enums\Promises\SummaryStatus;
use Illuminate\Support\Facades\Queue;
use App\Jobs\RefreshMockPromiseSummary;
use App\Enums\Promises\PublicationEvent;
use Tests\Support\PromiseFoundationFixture;
use App\Models\Promises\PromisePublicVersion;
use App\Services\Promises\PromiseSummaryInput;
use App\Services\Promises\PromiseSummaryResult;
use App\Services\Promises\PromiseSummaryProvider;
use App\Services\Promises\PromiseSummaryRefresher;
use App\Models\Promises\PromiseSummaryRefreshRequest;
use App\Services\Promises\MockPromiseSummaryProvider;

beforeEach(function (): void {
    Http::fake();
    Queue::fake();
    $this->freezeTime();
});

afterEach(function (): void {
    Http::assertNothingSent();
    $this->travelBack();
});

final class RecordingPromiseSummaryProvider implements PromiseSummaryProvider
{
    /** @var list<array{input: PromiseSummaryInput, locale: SummaryLocale}> */
    public array $calls = [];

    public function __construct(private readonly ?Closure $response = null)
    {
    }

    public function generate(PromiseSummaryInput $input, SummaryLocale $locale): PromiseSummaryResult
    {
        $this->calls[] = ['input' => $input, 'locale' => $locale];

        return $this->response === null
            ? new PromiseSummaryResult('Stub summary for '.$locale->value.' at version '.$input->content['public_version'].'.', 'test:stub')
            : ($this->response)($input, $locale);
    }
}

function summaryRefreshRequest(PromisePublicVersion $version): PromiseSummaryRefreshRequest
{
    return PromiseSummaryRefreshRequest::query()->create([
        'public_version_id' => $version->id, 'requested_at' => $version->getAttribute('published_at'),
    ]);
}

function summaryFixture(): array
{
    $author = User::factory()->create(['verified_at' => now()]);
    $reviewer = User::factory()->create()->assignRole('admin');
    $version = PromiseFoundationFixture::published($author, $reviewer);

    return [$version, $author, $reviewer, summaryRefreshRequest($version)];
}

function summaryUpdate(TestCase $test, User $author, string $promiseUuid, string $body): string
{
    Sanctum::actingAs($author);

    return $test->postJson("/promises/$promiseUuid/updates", [
        'body' => $body,
        'original_language' => 'en',
        'source' => ['url' => 'https://example.org/fictional-update?hidden=provider-token', 'publisher' => 'Fictional publisher', 'source_language' => 'en'],
    ])->assertCreated()->json('data.id');
}

it('dispatches only due current versions by explicit local opt-in and labels the persisted fixture as a preview', function (): void {
    [$base, , $reviewer] = summaryFixture();
    $version = PromiseFoundationFixture::advance($base->revision, 2, PublicationEvent::UpdatePublished, $reviewer);
    summaryRefreshRequest($version);
    summaryFixture(); // A second due promise is not included in this bounded batch.
    $this->artisan('promises:refresh-summaries')->assertFailed();
    $this->artisan('promises:refresh-summaries', ['--mock' => true, '--limit' => 26])->assertFailed();
    $this->artisan('promises:refresh-summaries', ['--mock' => true])->assertSuccessful();
    Queue::assertNothingPushed();
    $path = '/promises/'.$base->promise->uuid;
    $this->getJson($path)->assertOk()->assertJsonPath('data.current_summary.state', 'unavailable');

    $this->travel(2)->minutes();
    $this->artisan('promises:refresh-summaries', ['--mock' => true, '--limit' => 1])->assertSuccessful();
    Queue::assertPushed(RefreshMockPromiseSummary::class, 1);
    Queue::assertPushed(RefreshMockPromiseSummary::class, static fn (RefreshMockPromiseSummary $job): bool => $job->publicVersionId === $version->id);
    $job = new RefreshMockPromiseSummary($version->id);
    $refresher = resolve(PromiseSummaryRefresher::class);
    app()->instance('env', 'production');
    try {
        $this->artisan('promises:refresh-summaries', ['--mock' => true])->assertFailed();
        $job->handle($refresher);
        $this->assertDatabaseCount('promise_summaries', 0);
    } finally {
        app()->instance('env', 'testing');
    }
    $job->handle($refresher);
    $job->handle($refresher);
    $this->assertDatabaseCount('promise_summaries', 3);
    $this->assertDatabaseHas('promise_summary_refresh_requests', ['public_version_id' => $version->id, 'attempts' => 1]);
    $this->getJson($path, ['Accept-Language' => 'ar'])->assertOk()
        ->assertJsonPath('data.original.language', 'en')
        ->assertJsonPath('data.current_summary.language', 'ar')
        ->assertJsonPath('data.current_summary.state', 'current')
        ->assertJsonPath('data.current_summary.is_preview', true)
        ->assertJsonPath('data.current_summary.is_ai_generated', false)
        ->assertJsonPath('data.current_summary.based_on_version', 2)->assertDontSee(MockPromiseSummaryProvider::MODEL_IDENTIFIER);

    app()->instance('env', 'production');
    try {
        $this->getJson($path, ['Accept-Language' => 'ar'])->assertOk()
            ->assertJsonPath('data.current_summary.text', null)->assertJsonPath('data.current_summary.fallback', 'original');
    } finally {
        app()->instance('env', 'testing');
    }
});

it('refreshes all three languages from approved content only and exposes safe version and coverage metadata', function (): void {
    [$base, $author, $reviewer] = summaryFixture();
    $uuid = $base->promise->uuid;
    $path = '/promises/'.$uuid;
    $level = DB::transactionLevel();
    $provider = new RecordingPromiseSummaryProvider(function (PromiseSummaryInput $input, SummaryLocale $locale) use ($level): PromiseSummaryResult {
        expect(DB::transactionLevel())->toBe($level);

        return new PromiseSummaryResult('Summary for '.$locale->value.' at '.$input->content['public_version'].'.', 'test:fixture');
    });
    $worker = resolve(PromiseSummaryRefresher::class);
    $this->travel(2)->minutes();
    $worker->refresh($base->id, $provider);
    expect(count($provider->calls))->toBe(3);
    $oldHash = $base->summaries()->where('language', 'en')->sole()->getAttribute('input_fingerprint');

    $public = summaryUpdate($this, $author, $uuid, 'An approved fictional timeline update.');
    $rejected = summaryUpdate($this, $author, $uuid, 'A rejected private timeline update.');
    summaryUpdate($this, $author, $uuid, 'A pending private timeline update.');
    Sanctum::actingAs($reviewer);
    $this->postJson("/editorial/promise-contributions/$public/approve", ['expected_version' => 1, 'reason' => 'Private reviewer notes.'])->assertOk();
    $this->postJson("/editorial/promise-contributions/$rejected/reject", ['expected_version' => 1, 'reason' => 'A private moderation note.'])->assertOk();
    Sanctum::actingAs($author);
    $this->patchJson("/promise-contributions/$public", ['expected_version' => 1, 'body' => 'Pending replacement wording.'])->assertOk();
    auth()->forgetGuards();
    $head = $base->promise->latestPublicVersion()->firstOrFail();
    $this->getJson($path, ['Accept-Language' => 'en'])->assertOk()
        ->assertJsonPath('data.current_summary.state', 'stale')
        ->assertJsonPath('data.current_summary.based_on_version', 1)
        ->assertJsonPath('data.current_summary.coverage.updates_included', 0);
    $worker->refresh($head->id, $provider);
    expect(count($provider->calls))->toBe(3);
    $this->travel(2)->minutes();
    $worker->refresh($head->id, $provider);
    $worker->refresh($head->id, $provider);
    expect(array_map(static fn (array $call) => $call['locale']->value, array_slice($provider->calls, 3)))->toBe(['ar', 'en', 'ku']);
    $input = $provider->calls[3]['input'];
    expect($input->content['updates'][0]['text'])->toBe('An approved fictional timeline update.')
        ->and($input->content['promise']['language'])->toBe('en')
        ->and($input->updatesTotal)->toBe(1);
    $encoded = json_encode($input->content, JSON_THROW_ON_ERROR);
    foreach (['private timeline', 'Pending replacement', 'Private reviewer', 'provider-token', 'https://', $author->email, $reviewer->email] as $secret) {
        expect($encoded)->not->toContain($secret);
    }
    $newRows = $head->summaries()->get();
    expect($newRows->pluck('input_fingerprint')->unique()->count())->toBe(3)
        ->and($newRows->firstWhere('language', SummaryLocale::English)->getAttribute('input_fingerprint'))->not->toBe($oldHash)
        ->and($newRows->pluck('policy_version')->unique()->all())->toBe([PromiseSummaryInput::POLICY_VERSION]);
    $this->getJson($path, ['Accept-Language' => 'ku'])->assertOk()
        ->assertJsonPath('data.current_summary.text', 'Summary for ku at 2.')
        ->assertJsonPath('data.current_summary.based_on_version', 2)
        ->assertJsonPath('data.current_summary.coverage.updates_included', 1)
        ->assertJsonPath('data.current_summary.coverage.updates_total', 1)
        ->assertJsonPath('data.current_summary.is_ai_generated', true)
        ->assertJsonMissingPath('data.current_summary.input_fingerprint')->assertDontSee('test:fixture');
    Queue::assertNothingPushed();
});

it('bounds the snapshot to the latest approved updates and reports partial coverage', function (): void {
    [$head, $author, $reviewer] = summaryFixture();
    $promise = $head->promise;
    for ($i = 1; $i <= PromiseSummaryInput::UPDATE_LIMIT + 2; $i++) {
        PromiseFoundationFixture::timelineUpdate(
            $promise->updates()->create(['submitted_by' => $author->id]),
            $head,
            $author,
            $reviewer,
            1,
            "Fictional timeline update $i.",
        );
    }
    $this->travel(2)->minutes();
    $provider = new RecordingPromiseSummaryProvider();
    resolve(PromiseSummaryRefresher::class)->refresh($head->id, $provider);
    $snapshot = $provider->calls[0]['input'];
    expect($snapshot->updatesIncluded)->toBe(20)->and($snapshot->updatesTotal)->toBe(22)
        ->and($snapshot->content['updates'][0]['text'])->toBe('Fictional timeline update 3.')
        ->and($snapshot->content['updates'][19]['text'])->toBe('Fictional timeline update 22.');
    $this->getJson('/promises/'.$promise->uuid, ['Accept-Language' => 'en'])->assertOk()
        ->assertJsonPath('data.current_summary.coverage', ['updates_total' => 22, 'updates_included' => 20]);
});

it('retries only failed locales with bounded cooldown, saves no provider error, and leaves valid older text stale', function (): void {
    [$base, , $reviewer] = summaryFixture();
    $worker = resolve(PromiseSummaryRefresher::class);
    $this->travel(2)->minutes();
    $worker->refresh($base->id, new RecordingPromiseSummaryProvider());
    $head = PromiseFoundationFixture::advance($base->revision, 2, PublicationEvent::UpdatePublished, $reviewer);
    $request = summaryRefreshRequest($head);
    $provider = new RecordingPromiseSummaryProvider(static function (PromiseSummaryInput $input, SummaryLocale $locale): PromiseSummaryResult {
        return match ($locale) {
            SummaryLocale::English => throw new RuntimeException('Private provider error payload'),
            SummaryLocale::Kurdish => new PromiseSummaryResult(str_repeat('a', 2001), 'test:other'),
            SummaryLocale::Arabic => new PromiseSummaryResult('Successful Arabic fixture.', 'test:other'),
        };
    });
    $this->travel(2)->minutes();
    $worker->refresh($head->id, $provider);
    $worker->refresh($head->id, $provider);
    expect(count($provider->calls))->toBe(3)
        ->and($request->fresh()->getAttribute('attempts'))->toBe(1)
        ->and($request->fresh()->getAttribute('next_attempt_at'))->not->toBeNull();
    $arabic = $head->summaries()->where('language', 'ar')->sole();
    $this->travel(1)->minute();
    $worker->refresh($head->id, $provider);
    $this->travel(2)->minutes();
    $worker->refresh($head->id, $provider);
    $this->travel(1)->hour();
    $worker->refresh($head->id, $provider);

    expect(array_map(static fn (array $call) => $call['locale']->value, $provider->calls))->toBe(['ar', 'en', 'ku', 'en', 'ku', 'en', 'ku'])
        ->and($request->fresh()->getAttribute('attempts'))->toBe(3)
        ->and($request->fresh()->getAttribute('finished_at'))->not->toBeNull()
        ->and($arabic->fresh()->getAttribute('generated_at')->equalTo($arabic->getAttribute('generated_at')))->toBeTrue();
    $this->assertDatabaseHas('promise_summaries', [
        'public_version_id' => $head->id, 'language' => 'en', 'status' => 'failed', 'text' => null,
    ]);
    $this->getJson('/promises/'.$base->promise->uuid, ['Accept-Language' => 'en'])->assertOk()
        ->assertJsonPath('data.current_summary.text', 'Stub summary for en at version 1.')
        ->assertJsonPath('data.current_summary.state', 'stale')
        ->assertDontSee('Private provider error payload');
});

it('discards an in-flight result after a takedown and captures only the remaining public text', function (bool $wholePromise): void {
    [$base, $author, $reviewer] = summaryFixture();
    $promise = $base->promise;
    $removed = $promise->updates()->create(['submitted_by' => $author->id]);
    $kept = $promise->updates()->create(['submitted_by' => $author->id]);
    PromiseFoundationFixture::timelineUpdate($removed, $base, $author, $reviewer, 1, 'Fictional text to remove.');
    PromiseFoundationFixture::timelineUpdate($kept, $base, $author, $reviewer, 1, 'Fictional text that remains.');
    $this->travel(2)->minutes();
    $provider = new RecordingPromiseSummaryProvider(function (PromiseSummaryInput $input) use ($wholePromise, $removed, $promise, $reviewer): PromiseSummaryResult {
        expect($input->updatesTotal)->toBe(2);
        Sanctum::actingAs($reviewer);
        $route = $wholePromise ? '/editorial/promises/'.$promise->uuid : '/editorial/promise-updates/'.$removed->uuid;
        $this->postJson($route.'/unpublish', ['expected_public_version' => 1, 'reason' => 'Private takedown note.'])->assertOk();

        return new PromiseSummaryResult('A late result that includes removed text.', 'test:late');
    });
    $worker = resolve(PromiseSummaryRefresher::class);
    $worker->refresh($base->id, $provider);
    expect(count($provider->calls))->toBe(1);
    $this->assertDatabaseHas('promise_summary_refresh_requests', ['public_version_id' => $base->id, 'attempts' => 1]);
    expect($base->summaries()->whereNotNull('text')->exists())->toBeFalse()
        ->and($base->summaries()->where('status', SummaryStatus::Unavailable->value)->count())->toBe(3);
    auth()->forgetGuards();
    $path = '/promises/'.$promise->uuid;
    if ($wholePromise) {
        $this->getJson($path)->assertNotFound();
        expect(PromiseSummaryRefreshRequest::query()->ready()->exists())->toBeFalse();

        return;
    }
    $this->getJson($path, ['Accept-Language' => 'en'])->assertOk()
        ->assertJsonPath('data.current_summary.text', null)->assertDontSee('A late result');
    $this->travel(2)->minutes();
    $head = $promise->latestPublicVersion()->firstOrFail();
    $cleanProvider = new RecordingPromiseSummaryProvider();
    $worker->refresh($head->id, $cleanProvider);
    $input = $cleanProvider->calls[0]['input'];
    expect($input->updatesTotal)->toBe(1)
        ->and($input->content['updates'][0]['text'])->toBe('Fictional text that remains.');
    $this->getJson($path, ['Accept-Language' => 'en'])->assertOk()
        ->assertJsonPath('data.current_summary.based_on_version', 2)->assertDontSee('Private takedown note');
})->with(['promise takedown' => [true], 'update takedown' => [false]]);

it('does not save a superseded response even if a newer approval did not cancel the original request', function (): void {
    [$base, $author, $reviewer, $request] = summaryFixture();
    $uuid = $base->promise->uuid;
    $update = summaryUpdate($this, $author, $uuid, 'A newly approved fictional timeline update.');
    $this->travel(2)->minutes();
    $provider = new RecordingPromiseSummaryProvider(function () use ($update, $reviewer): PromiseSummaryResult {
        Sanctum::actingAs($reviewer);
        $this->postJson("/editorial/promise-contributions/$update/approve", ['expected_version' => 1])->assertOk();

        return new PromiseSummaryResult('A superseded result.', 'test:older');
    });
    resolve(PromiseSummaryRefresher::class)->refresh($base->id, $provider);
    expect($request->fresh()->getAttribute('cancelled_at'))->toBeNull()
        ->and($base->summaries()->whereNotNull('text')->exists())->toBeFalse()
        ->and(count($provider->calls))->toBe(1)
        ->and(PromiseSummaryRefreshRequest::query()->ready()->sole()->getKey())->toBe($base->promise->latestPublicVersion()->firstOrFail()->id);
});

it('deduplicates an active lease and prevents an expired worker from overwriting its replacement', function (): void {
    [$head, , , $request] = summaryFixture();
    $worker = resolve(PromiseSummaryRefresher::class);
    $replacement = new RecordingPromiseSummaryProvider();
    $superseded = new RecordingPromiseSummaryProvider(function () use ($worker, $head, $replacement): PromiseSummaryResult {
        $worker->refresh($head->id, $replacement);
        expect($replacement->calls)->toBe([]);
        $this->travel(3)->minutes();
        $worker->refresh($head->id, $replacement);

        return new PromiseSummaryResult('Result from the expired lease.', 'test:expired');
    });
    $this->travel(2)->minutes();
    $worker->refresh($head->id, $superseded);
    expect(count($replacement->calls))->toBe(3)
        ->and(count($superseded->calls))->toBe(1)
        ->and($request->fresh()->getAttribute('attempts'))->toBe(2)
        ->and($head->summaries()->where('model_identifier', 'test:stub')->count())->toBe(3);
});

it('settles an expired final lease without another provider call', function (): void {
    [$head, , , $request] = summaryFixture();
    $head->summaries()->create([
        'language' => 'en', 'status' => SummaryStatus::Pending,
        'input_fingerprint' => str_repeat('e', 64), 'policy_version' => PromiseSummaryInput::POLICY_VERSION,
    ]);
    $request->forceFill([
        'attempts' => PromiseSummaryRefresher::MAX_ATTEMPTS, 'lease_token' => (string) Str::uuid(), 'lease_expires_at' => now()->addMinutes(2),
    ])->saveOrFail();
    $this->travel(3)->minutes();
    $provider = new RecordingPromiseSummaryProvider();
    resolve(PromiseSummaryRefresher::class)->refresh($head->id, $provider);
    expect($provider->calls)->toBe([])
        ->and($request->fresh()->getAttribute('finished_at'))->not->toBeNull()
        ->and($head->summaries()->sole()->getAttribute('status'))->toBe(SummaryStatus::Failed);
});
