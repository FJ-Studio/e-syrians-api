<?php

declare(strict_types=1);

use App\Models\User;
use App\Jobs\RefreshPromiseSummary;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use App\Models\Promises\PromiseSummary;
use Tests\Support\PromiseFoundationFixture;
use App\Services\Promises\PromiseSummaryRefresher;
use App\Models\Promises\PromiseSummaryRefreshRequest;

const PROMISE_OPENAI_ENDPOINT = 'https://api.openai.com/v1/responses';
const PROMISE_OPENAI_TEXTS = ['ar' => 'ملخص تجريبي للوعد.', 'en' => 'Fictional commitment summary.', 'ku' => 'Kurtasiya soza xeyalî.'];

/** @return array<string, mixed> */
function promiseOpenAiResponse(string $detected, ?string $sourceSummary = null): array
{
    return [
        'status' => 'completed',
        'model' => 'fixture-model-2026',
        'output' => [
            ['type' => 'reasoning', 'summary' => []],
            ['type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [
                ['type' => 'output_text', 'text' => json_encode([
                    'detected_language' => $detected, 'summaries' => PROMISE_OPENAI_TEXTS, 'original_summary' => $sourceSummary,
                ], JSON_THROW_ON_ERROR)],
            ]],
        ],
    ];
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    config([
        'promise-summaries.openai.enabled' => false,
        'promise-summaries.openai.api_key' => 'unit-test-key',
        'promise-summaries.openai.model' => 'fixture-model',
    ]);
    $this->freezeTime();
});

afterEach(fn () => $this->travelBack());

it('only dispatches and runs queued OpenAI summaries when explicitly enabled and configured', function (): void {
    Http::fake([PROMISE_OPENAI_ENDPOINT => Http::response(promiseOpenAiResponse('en'))]);
    Queue::fake();
    $head = PromiseFoundationFixture::published(User::factory()->create(), User::factory()->create());
    $head->summaryRefreshRequest()->create(['requested_at' => now()]);
    $job = new RefreshPromiseSummary($head->id);
    $refresher = resolve(PromiseSummaryRefresher::class);
    $this->travel(2)->minutes();

    $this->artisan('promises:refresh-summaries')->assertFailed();
    $job->handle($refresher);
    config(['promise-summaries.openai.enabled' => true, 'promise-summaries.openai.api_key' => null]);
    $this->artisan('promises:refresh-summaries')->assertFailed();
    $job->handle($refresher);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
    expect($head->summaryRefreshRequest()->sole()->getAttribute('attempts'))->toBe(0);

    config(['promise-summaries.openai.api_key' => 'unit-test-key']);
    $this->artisan('promises:refresh-summaries', ['--mock' => true])->assertFailed();
    $this->artisan('promises:refresh-summaries', ['--limit' => 1])->assertSuccessful();
    Queue::assertPushed(RefreshPromiseSummary::class, 1);
    Queue::assertPushed(RefreshPromiseSummary::class, static fn (RefreshPromiseSummary $queued): bool => $queued->publicVersionId === $head->id && ! $queued->mock);
    Http::assertNothingSent();

    config(['promise-summaries.openai.enabled' => false]);
    $job->handle($refresher); // Disablement takes effect even after dispatch.
    Http::assertNothingSent();
    expect($head->summaryRefreshRequest()->sole()->getAttribute('attempts'))->toBe(0);
});

it('makes a single structured request and saves all app languages plus the original when distinct', function (string $detected, string $statement, ?string $sourceSummary): void {
    config(['promise-summaries.openai.enabled' => true]);
    Http::fake([PROMISE_OPENAI_ENDPOINT => Http::response(promiseOpenAiResponse($detected, $sourceSummary))]);
    $author = User::factory()->create();
    $reviewer = User::factory()->create();
    $head = PromiseFoundationFixture::published($author, $reviewer, [
        'original_title' => $statement,
        'original_text' => $statement,
        'original_language' => 'und',
    ]);
    $head->summaryRefreshRequest()->create(['requested_at' => now()]);
    PromiseFoundationFixture::timelineUpdate(
        $head->promise->updates()->create(['submitted_by' => $author->id]),
        $head,
        $author,
        $reviewer,
        1,
        'Fictional English-language update.',
    );
    $path = '/promises/'.$head->promise->uuid;
    $this->getJson($path)->assertOk()->assertJsonPath('data.original.detected_language', null);
    $this->travel(2)->minutes();
    $job = new RefreshPromiseSummary($head->id);
    $job->handle(resolve(PromiseSummaryRefresher::class));
    $job->handle(resolve(PromiseSummaryRefresher::class));

    Http::assertSent(static function (Request $request) use ($author, $reviewer, $statement): bool {
        $data = $request->data();
        $source = json_decode($data['input'][1]['content'], true, 32, JSON_THROW_ON_ERROR);
        $schema = $data['text']['format'];
        $encoded = $data['input'][1]['content'];

        return $request->method() === 'POST' && $request->url() === PROMISE_OPENAI_ENDPOINT
            && $request->hasHeader('Authorization', 'Bearer unit-test-key')
            && $data['model'] === 'fixture-model' && $data['store'] === false
            && $data['input'][0]['role'] === 'developer' && $data['input'][1]['role'] === 'user'
            && $schema['strict'] === true && $schema['type'] === 'json_schema'
            && $schema['schema']['properties']['summaries']['required'] === ['ar', 'en', 'ku']
            && $source['promise']['text'] === $statement && ! array_key_exists('language', $source['promise'])
            && $source['updates'][0]['text'] === 'Fictional English-language update.'
            && ! str_contains($encoded, 'https://example.org')
            && ! str_contains($encoded, $author->email) && ! str_contains($encoded, $reviewer->email);
    });
    $expected = PROMISE_OPENAI_TEXTS;
    if ($sourceSummary !== null) {
        $expected[$detected] = $sourceSummary;
    }
    expect($head->summaries()->pluck('text', 'language')->all())->toEqual($expected)
        ->and($head->summaries()->pluck('model_identifier')->unique()->all())->toBe(['openai:fixture-model-2026'])
        ->and($head->summaryRefreshRequest()->sole()->getAttribute('detected_language'))->toBe($detected);
    foreach (PROMISE_OPENAI_TEXTS as $locale => $text) {
        $this->getJson($path, ['Accept-Language' => $locale])->assertOk()
            ->assertJsonPath('data.original.text', $statement)
            ->assertJsonPath('data.original.language', 'und')
            ->assertJsonPath('data.original.detected_language', $detected)
            ->assertJsonPath('data.current_summary.language', $locale)
            ->assertJsonPath('data.current_summary.text', $text)
            ->assertJsonPath('data.current_summary.is_ai_generated', true)
            ->assertJsonPath('data.current_summary.coverage.updates_included', 1)
            ->assertDontSee('fixture-model');
    }
    Http::assertSentCount(1);
})->with([
    'French gets a fourth summary' => ['fr', 'Un engagement fictif à rénover le centre.', 'Résumé de cet engagement fictif.'],
    'Arabic is not duplicated' => ['ar', 'وعد تجريبي بتجديد المركز.', null],
    'undetermined language gets no extra summary' => ['und', 'ABC 123', null],
]);

it('fails the whole attempt without saving detection or partial output then retries once after cooldown', function (string $failure): void {
    config(['promise-summaries.openai.enabled' => true]);
    $valid = promiseOpenAiResponse('fr', 'Résumé de cet engagement fictif.');
    $invalid = $valid;
    $status = $failure === 'server error' ? 503 : 200;
    if ($failure === 'incomplete') {
        $invalid['status'] = 'incomplete';
    } elseif ($failure === 'refusal') {
        $invalid['output'][1]['content'] = [['type' => 'refusal', 'refusal' => 'Private provider response']];
    } elseif (in_array($failure, ['missing language', 'invalid code', 'missing original', 'oversized locale', 'duplicate original', 'wrong type'], true)) {
        $data = json_decode($valid['output'][1]['content'][0]['text'], true, 16, JSON_THROW_ON_ERROR);
        match ($failure) {
            'missing language' => $data['summaries'] = ['ar' => 'ملخص', 'en' => 'Summary'],
            'invalid code' => $data['detected_language'] = 'french',
            'missing original' => $data['original_summary'] = null,
            'oversized locale' => $data['summaries']['ku'] = str_repeat('û', 2001),
            'duplicate original' => $data['detected_language'] = 'en',
            'wrong type' => $data['original_summary'] = ['unexpected'],
        };
        $invalid['output'][1]['content'][0]['text'] = json_encode($data, JSON_THROW_ON_ERROR);
    } elseif ($failure === 'invalid JSON') {
        $invalid['output'][1]['content'][0]['text'] = 'Private provider response';
    }
    Http::fake([PROMISE_OPENAI_ENDPOINT => Http::sequence()->push($invalid, $status)->push($valid)]);
    $head = PromiseFoundationFixture::published(User::factory()->create(), User::factory()->create());
    $head->summaryRefreshRequest()->create(['requested_at' => now()]);
    $job = new RefreshPromiseSummary($head->id);
    $refresher = resolve(PromiseSummaryRefresher::class);
    $this->travel(2)->minutes();
    $job->handle($refresher);
    $job->handle($refresher);
    Http::assertSentCount(1);
    expect($head->summaryRefreshRequest()->sole()->getAttribute('detected_language'))->toBeNull()
        ->and($head->summaries()->where('status', 'failed')->count())->toBe(3)
        ->and($head->summaries()->whereNotNull('text')->exists())->toBeFalse();
    $this->getJson('/promises/'.$head->promise->uuid, ['Accept-Language' => 'en'])->assertOk()
        ->assertJsonPath('data.current_summary.state', 'failed')->assertDontSee('Private provider response');

    $this->travel(1)->minute();
    $job->handle($refresher);
    Http::assertSentCount(2);
    expect($head->summaryRefreshRequest()->sole()->getAttribute('detected_language'))->toBe('fr')
        ->and($head->summaries()->where('status', 'current')->count())->toBe(4);
})->with(['incomplete', 'refusal', 'missing language', 'invalid code', 'missing original', 'oversized locale', 'duplicate original', 'wrong type', 'invalid JSON', 'server error']);

it('rolls back the entire multilingual result if a summary row fails to save', function (): void {
    config(['promise-summaries.openai.enabled' => true]);
    Http::fake([PROMISE_OPENAI_ENDPOINT => Http::response(promiseOpenAiResponse('fr', 'Résumé fictif.'))]);
    $head = PromiseFoundationFixture::published(User::factory()->create(), User::factory()->create());
    $head->summaryRefreshRequest()->create(['requested_at' => now()]);
    PromiseSummary::creating(static function (PromiseSummary $summary): void {
        if ($summary->getAttribute('language') === 'fr') {
            throw new RuntimeException('Fictional write failure');
        }
    });
    $this->travel(2)->minutes();
    $job = new RefreshPromiseSummary($head->id);
    expect(fn () => $job->handle(resolve(PromiseSummaryRefresher::class)))->toThrow(RuntimeException::class, 'Fictional write failure');
    Http::assertSentCount(1);
    $request = PromiseSummaryRefreshRequest::query()->findOrFail($head->id);
    expect($request->getAttribute('detected_language'))->toBeNull()
        ->and($request->getAttribute('finished_at'))->toBeNull()
        ->and($head->summaries()->where('status', 'pending')->count())->toBe(3)
        ->and($head->summaries()->whereNotNull('text')->exists())->toBeFalse();
});
