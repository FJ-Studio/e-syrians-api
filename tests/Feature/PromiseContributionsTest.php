<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use App\Models\Promises\Promise;
use Illuminate\Support\Facades\Http;
use App\Enums\Promises\ReviewOutcome;
use Illuminate\Support\Facades\Queue;
use App\Models\Promises\PromiseOfficial;
use App\Enums\Promises\ContributionEvent;
use App\Enums\Promises\PublicationStatus;
use App\Enums\Promises\ContributionStatus;
use App\Models\IdentityVerificationCredit;
use Tests\Support\PromiseFoundationFixture;
use App\Models\Promises\PromiseContribution;
use App\Models\Promises\PromiseReviewDecision;
use App\Models\Promises\PromiseContributionEvent;

beforeEach(function (): void {
    Queue::fake();
    Http::preventStrayRequests();
});

function promiseMember(): User
{
    return User::factory()->create(['verified_at' => now()]);
}

function promiseEditor(): User
{
    return User::factory()->create(['verified_at' => null])->assignRole('admin');
}

function promiseSubmission(): array
{
    return [
        'original_language' => 'es',
        'original_title' => 'Equip a demonstration service centre',
        'original_text' => 'A fictional institution promises to equip a demonstration service centre by June 2027.',
        'statement_on' => '2026-12-01',
        'deadline' => [
            'type' => 'month',
            'value' => '2027-06',
            'source_text' => 'by the end of June 2027',
            'source_language' => 'en',
        ],
        'directory_proposals' => [
            ['ref' => 'office-1', 'type' => 'office_term', 'role' => 'Director', 'language' => 'en',
                'official_proposal_ref' => 'official-1', 'institution_proposal_ref' => 'institution-1'],
            ['ref' => 'official-1', 'type' => 'official', 'name' => 'Fictional programme director', 'language' => 'en'],
            ['ref' => 'institution-1', 'type' => 'institution', 'name' => 'Fictional institution', 'language' => 'en'],
        ],
        'responsibles' => [['office_term_proposal_ref' => 'office-1', 'institution_proposal_ref' => 'institution-1']],
        'sources' => [[
            'url' => 'https://example.org/fictional-announcement',
            'publisher' => 'Fictional reporting outlet',
            'source_language' => 'en',
            'excerpt' => 'The demonstration centre will be equipped by the end of June 2027.',
        ]],
    ];
}

it('keeps community authoring and editorial access separate from ID approval', function (): void {
    $user = User::factory()->create(['verified_at' => null])->assignRole('citizen');
    $this->postJson('/promise-submissions', promiseSubmission())->assertUnauthorized();
    $this->postJson('/promise-directory-submissions')->assertUnauthorized();
    $this->postJson('/promises/'.Str::uuid().'/updates')->assertUnauthorized();
    $this->getJson('/editorial/promise-contributions')->assertUnauthorized();

    Sanctum::actingAs($user);
    $this->postJson('/promise-submissions', promiseSubmission())->assertForbidden();
    IdentityVerificationCredit::query()->forceCreate([
        'uuid' => (string) Str::uuid(),
        'owner_id' => $user->id,
        'source' => IdentityVerificationCredit::SOURCE_PURCHASE,
        'status' => 'approved',
        'provider_session_id' => (string) Str::uuid(),
    ]);
    expect($user->approvedIdentityChecks()->exists())->toBeTrue();
    $this->postJson('/promise-submissions', promiseSubmission())->assertForbidden()
        ->assertJsonPath('messages.0', 'you_are_not_verified');
    $this->postJson('/promise-directory-submissions')->assertForbidden();
    $this->postJson('/promises/'.Str::uuid().'/updates')->assertForbidden();
    $this->getJson('/editorial/promise-contributions')->assertForbidden();
    $this->assertDatabaseCount('promise_contributions', 0);

    Sanctum::actingAs(promiseMember());
    $this->postJson('/promise-submissions', promiseSubmission())->assertCreated();
    $this->getJson('/editorial/promise-contributions')->assertForbidden();
    $this->postJson('/editorial/promises')->assertForbidden();

    Sanctum::actingAs(promiseEditor());
    $this->getJson('/editorial/promise-contributions')->assertOk();
    $this->postJson('/editorial/promises', ['original_title' => 'Private editorial draft'])->assertCreated();
});

it('audits a private bundled draft, edit, submission and pending replacement without publishing', function (): void {
    $author = promiseMember();
    Sanctum::actingAs($author);
    $payload = promiseSubmission();
    $id = $this->postJson('/promise-submissions', [...$payload, 'recaptcha_token' => 'fictional-protection-token'])
        ->assertCreated()->assertJsonPath('data.state', 'draft')
        ->assertJsonPath('data.version', 1)->assertJsonPath('data.author.id', (string) $author->uuid)
        ->assertJsonPath('data.payload.original_language', 'es')
        ->assertJsonMissingPath('data.payload.recaptcha_token')->json('data.id');

    $this->patchJson("/promise-contributions/$id", ['expected_version' => 1, 'statement_on' => null])
        ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.payload.statement_on', null)
        ->assertJsonPath('data.payload.original_title', $payload['original_title']);

    $this->postJson("/promise-contributions/$id/submit", ['expected_version' => 1])
        ->assertConflict()->assertJsonPath('data.code', 'promise_revision_conflict');
    $this->postJson("/promise-contributions/$id/submit", ['expected_version' => 2])
        ->assertOk()->assertJsonPath('data.state', 'pending_review')->assertJsonPath('data.version', 2);
    $this->postJson("/promise-contributions/$id/submit", ['expected_version' => 2])
        ->assertConflict()->assertJsonPath('data.code', 'promise_invalid_review_transition');

    $this->patchJson("/promise-contributions/$id", ['expected_version' => 2, 'original_title' => 'A revised fictional promise'])
        ->assertOk()->assertJsonPath('data.state', 'pending_review')->assertJsonPath('data.version', 3);

    $stored = PromiseContribution::query()->where('uuid', $id)->firstOrFail();
    $v1 = $stored->revisions()->where('version', 1)->firstOrFail();
    $v2 = $stored->revisions()->where('version', 2)->firstOrFail();
    // MySQL's JSON storage can reorder object keys; the content and list order must remain unchanged.
    expect($v1->getAttribute('payload'))->toEqual($payload)
        ->and($v1->getAttribute('submitted_at'))->toBeNull()
        ->and($v2->getAttribute('payload')['original_title'])->toBe($payload['original_title'])
        ->and($v2->getAttribute('submitted_at'))->not->toBeNull()
        ->and($stored->revisions()->count())->toBe(3);
    $this->assertDatabaseCount('promise_contribution_events', 5);
    $this->assertDatabaseHas('promise_contribution_events', [
        'contribution_revision_id' => $v2->id, 'actor_id' => $author->id, 'event' => 'submitted',
    ]);
    foreach (['promises', 'promise_revisions', 'promise_public_versions', 'promise_sources', 'promise_responsibilities',
        'promise_officials', 'promise_institutions', 'promise_office_terms', 'promise_summaries', 'promise_review_decisions'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
    $this->getJson('/promises')->assertOk()->assertJsonPath('data.total', 0);
    Http::assertNothingSent();
});

it('allows incomplete promise drafts but refuses submission until required fields are filled', function (): void {
    Sanctum::actingAs(promiseMember());
    $id = $this->postJson('/promise-submissions')->assertCreated()->json('data.id');
    $this->postJson("/promise-contributions/$id/submit", ['expected_version' => 1])
        ->assertUnprocessable()->assertJsonValidationErrors(
            ['original_language', 'original_title', 'original_text', 'deadline', 'sources', 'responsibles'],
            'messages',
        );
    $this->postJson("/promise-contributions/$id/submit", ['expected_version' => 1, 'state' => null])
        ->assertUnprocessable();
    $this->getJson("/promise-contributions/$id")->assertJsonPath('data.state', 'draft')->assertJsonPath('data.submitted_at', null);
    $this->assertDatabaseCount('promise_contribution_revisions', 1);
    $this->assertDatabaseCount('promise_contribution_events', 1);
    $this->patchJson("/promise-contributions/$id", [
        ...promiseSubmission(), 'expected_version' => 1, 'deadline' => ['type' => 'none'],
    ])->assertOk();
    $this->postJson("/promise-contributions/$id/submit", ['expected_version' => 2])
        ->assertOk()->assertJsonPath('data.state', 'pending_review');
});

it('allows own reads, isolates other owners and exposes only private reviewer summaries in the queue', function (): void {
    $author = promiseMember();
    Sanctum::actingAs($author);
    $id = $this->postJson('/promise-submissions', promiseSubmission())->assertCreated()->json('data.id');
    $this->postJson("/promise-contributions/$id/submit", ['expected_version' => 1])->assertOk();
    $this->getJson("/promise-contributions/$id")->assertOk()->assertJsonPath('data.id', $id)
        ->assertJsonMissingPath('data.author.email');
    $this->getJson('/users/promise-contributions')->assertOk()->assertJsonPath('data.total', 1);

    Sanctum::actingAs(promiseMember());
    $missing = $this->getJson('/promise-contributions/'.Str::uuid())->assertNotFound()->json();
    expect($this->getJson("/promise-contributions/$id")->assertNotFound()->json())->toBe($missing);
    $this->patchJson("/promise-contributions/$id", ['expected_version' => 1, 'original_title' => 'Someone else’s draft'])->assertNotFound();
    $this->postJson("/promise-contributions/$id/submit", ['expected_version' => 1])->assertNotFound();
    $this->getJson('/users/promise-contributions')->assertOk()->assertJsonPath('data.total', 0);
    $this->getJson("/editorial/promise-contributions/$id")->assertForbidden();

    $admin = promiseEditor();
    Sanctum::actingAs($admin);
    $working = $this->postJson('/editorial/promises', ['original_title' => 'Editor’s private working draft'])
        ->assertCreated()->json('data.id');
    $this->getJson("/editorial/promises/$working")->assertOk();
    $this->patchJson("/editorial/promises/$working", ['expected_version' => 1, 'original_title' => 'Revised private draft'])
        ->assertOk()->assertJsonPath('data.version', 2);
    $this->patchJson("/editorial/promises/$id", ['expected_version' => 1, 'original_title' => 'Not my working draft'])->assertNotFound();
    $this->getJson("/promise-contributions/$id")->assertOk()->assertJsonPath('data.id', $id);
    $detail = $this->getJson("/editorial/promise-contributions/$id")->assertOk()
        ->assertJsonPath('data.payload.original_title', promiseSubmission()['original_title']);
    expect($detail->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    $this->getJson('/editorial/promise-contributions?kind=promise&per_page=1')->assertOk()
        ->assertJsonPath('data.contributions.0.id', $id)->assertJsonPath('data.total', 1)
        ->assertJsonMissingPath('data.contributions.0.payload');
    $this->getJson('/editorial/promise-contributions?state=draft')->assertOk()
        ->assertJsonPath('data.contributions.0.id', $working);
    $this->getJson('/editorial/promise-contributions?per_page=101')->assertUnprocessable();
    $this->postJson("/editorial/promise-contributions/$id/unpublish", ['expected_version' => 1])->assertNotFound();
});

it('preserves prior version decisions when changes are requested and requires a new version before resubmission', function (): void {
    Sanctum::actingAs(promiseMember());
    $id = $this->postJson('/promise-submissions', promiseSubmission())->assertCreated()->json('data.id');
    $this->postJson("/promise-contributions/$id/submit", ['expected_version' => 1])->assertOk();

    $item = PromiseContribution::query()->where('uuid', $id)->firstOrFail();
    $v1 = $item->latestRevision()->firstOrFail();
    PromiseReviewDecision::factory()->for($v1, 'revision')->for(promiseEditor(), 'reviewer')->create([
        'outcome' => ReviewOutcome::RequestChanges,
        'private_reason' => 'Please clarify the wording used in the announcement.',
    ]);
    $item->update(['status' => ContributionStatus::ChangesRequested]);

    $this->getJson("/promise-contributions/$id")->assertOk()
        ->assertJsonPath('data.review.reason', 'Please clarify the wording used in the announcement.');
    $this->postJson("/promise-contributions/$id/submit", ['expected_version' => 1])->assertConflict();
    $this->patchJson("/promise-contributions/$id", ['expected_version' => 1, 'original_title' => 'Clarify a fictional commitment'])
        ->assertOk()->assertJsonPath('data.state', 'changes_requested')->assertJsonPath('data.version', 2)
        ->assertJsonPath('data.review', null);
    $this->postJson("/promise-contributions/$id/submit", ['expected_version' => 2])
        ->assertOk()->assertJsonPath('data.state', 'pending_review');
    expect($v1->decision()->exists())->toBeTrue()
        ->and($item->latestRevision()->firstOrFail()->decision()->exists())->toBeFalse();
});

it('accepts private directory proposals and references approved directory UUIDs without modifying the directory', function (): void {
    $author = promiseMember();
    $version = PromiseFoundationFixture::published($author, promiseEditor());
    $existing = $version->revision->responsibilities()->firstOrFail()->institution;
    $official = PromiseOfficial::query()->create([
        'name' => 'Fictional official',
        'language' => 'en',
        'approved_review_id' => $version->revision->getAttribute('approved_review_id'),
    ]);
    Sanctum::actingAs($author);

    foreach (['official' => 'A fictional official', 'institution' => 'A fictional school'] as $type => $name) {
        $id = $this->postJson('/promise-directory-submissions', [
            'type' => $type, 'name' => $name, 'language' => 'ar',
        ])->assertCreated()->assertJsonPath('data.kind', $type)->json('data.id');
        $this->postJson("/promise-contributions/$id/submit", ['expected_version' => 1])
            ->assertOk()->assertJsonPath('data.state', 'pending_review');
    }

    $office = $this->postJson('/promise-directory-submissions', [
        'type' => 'office_term', 'role' => 'Director', 'language' => 'en',
        'official_id' => $official->uuid, 'institution_id' => $existing->uuid,
        'starts_on' => '2025-01-01', 'ends_on' => '2026-01-01',
    ])->assertCreated()->assertJsonPath('data.kind', 'office_term')->json('data.id');
    $this->postJson("/promise-contributions/$office/submit", ['expected_version' => 1])
        ->assertOk()->assertJsonPath('data.state', 'pending_review');

    $input = promiseSubmission();
    unset($input['directory_proposals']);
    $input['responsibles'] = [['institution_id' => $existing->uuid]];
    $this->postJson('/promise-submissions', $input)->assertCreated();
    $input['responsibles'] = [['official_id' => $existing->uuid]];
    $this->postJson('/promise-submissions', $input)->assertUnprocessable();
    $this->assertDatabaseCount('promise_officials', 1);
    $this->assertDatabaseCount('promise_institutions', 1);
    $this->assertDatabaseCount('promise_office_terms', 0);
});

it('starts text updates in private review and does not advance the public record', function (): void {
    $author = promiseMember();
    $public = PromiseFoundationFixture::published($author, promiseEditor());
    $promise = $public->promise;
    $draft = Promise::factory()->create();
    $notReallyPublished = Promise::factory()->create(['publication_status' => PublicationStatus::Published]);
    Sanctum::actingAs($author);

    $payload = ['body' => 'A member reports that preparation has begun.', 'original_language' => 'ku-Latn'];
    foreach ([$draft->uuid, $notReallyPublished->uuid, (string) Str::uuid()] as $uuid) {
        $this->postJson("/promises/$uuid/updates", $payload)->assertNotFound();
    }

    $url = "/promises/$promise->uuid/updates";
    $id = $this->postJson($url, $payload)->assertCreated()
        ->assertJsonPath('data.kind', 'timeline_update')->assertJsonPath('data.state', 'pending_review')
        ->assertJsonPath('data.body', $payload['body'])->assertJsonPath('data.original_language', 'ku-Latn')
        ->assertJsonPath('data.published_at', null)->assertJsonPath('data.promise_id', $promise->uuid)
        ->assertJsonPath('data.version', 1)->json('data.id');

    $this->patchJson("/promise-contributions/$id", ['expected_version' => 1, 'body' => 'A revised fictional report.'])
        ->assertOk()->assertJsonPath('data.state', 'pending_review')->assertJsonPath('data.version', 2);
    $source = promiseSubmission()['sources'][0];
    $this->postJson($url, [...$payload, 'source' => $source])->assertCreated()->assertJsonPath('data.payload.source.url', $source['url']);
    $this->postJson($url, [...$payload, 'source' => ['url' => $source['url']]])->assertUnprocessable();
    $this->postJson($url, [...$payload, 'body' => '<strong>A formatted member report</strong>'])->assertUnprocessable();
    $this->postJson($url, [...$payload, 'assessment' => 'fulfilled'])->assertUnprocessable();

    $this->assertDatabaseCount('promise_public_versions', 1);
    $this->assertDatabaseCount('promise_updates', 0);
    $this->assertDatabaseCount('promise_update_revisions', 0);
    expect($promise->latestPublicVersion()->firstOrFail()->getKey())->toBe($public->getKey());
    $promise->update(['publication_status' => PublicationStatus::Unpublished]);
    $this->postJson($url, $payload)->assertNotFound();
    $this->patchJson("/promise-contributions/$id", ['expected_version' => 2, 'body' => 'This is no longer visible.'])->assertNotFound();
    $this->getJson("/promise-contributions/$id")->assertOk();
});

it('does not replace or republish an approved promise when its author submits an edit', function (): void {
    $author = promiseMember();
    $published = PromiseFoundationFixture::published($author, promiseEditor());
    $contribution = $published->revision->approvedReview->revision->contribution;
    Sanctum::actingAs($author);
    $this->patchJson('/promise-contributions/'.$contribution->uuid, [
        ...promiseSubmission(), 'expected_version' => 1,
    ])->assertOk()->assertJsonPath('data.state', 'pending_review')->assertJsonPath('data.version', 2);
    expect($published->fresh()->revision->getAttribute('original_title'))->toBe('Fictional demonstration centre');
    $this->assertDatabaseCount('promise_public_versions', 1);
    $this->assertDatabaseCount('promise_review_decisions', 1);
});

it('rejects protected fields, oversized fields or collections, and invalid shape or references', function (Closure $change, string $field): void {
    Sanctum::actingAs(promiseMember());
    $data = promiseSubmission();
    $change($data);
    $this->postJson('/promise-submissions', $data)->assertUnprocessable()->assertJsonValidationErrors($field, 'messages');
    $this->assertDatabaseCount('promise_contributions', 0);
    $this->assertDatabaseCount('promise_contribution_events', 0);
})->with([
    'protected null' => [fn (&$p) => $p['approved_by'] = null, 'payload'],
    'unexpected revision on create' => [fn (&$p) => $p['expected_version'] = 1, 'payload'],
    'protected nested source field' => [fn (&$p) => $p['sources'][0]['captured_at'] = now()->toISOString(), 'sources.0'],
    'forged normalized deadline' => [fn (&$p) => $p['deadline']['end_on'] = '2027-06-30', 'deadline'],
    'bad language' => [fn (&$p) => $p['original_language'] = 'English US', 'original_language'],
    'incomplete language tag' => [fn (&$p) => $p['original_language'] = 'en-x', 'original_language'],
    'oversized text' => [fn (&$p) => $p['original_text'] = str_repeat('س', 10001), 'original_text'],
    'oversized source list' => [fn (&$p) => $p['sources'] = array_fill(0, 21, $p['sources'][0]), 'sources'],
    'non-http source' => [fn (&$p) => $p['sources'][0]['url'] = 'ftp://example.org/statement', 'sources.0.url'],
    'missing proposal' => [fn (&$p) => $p['responsibles'][0]['office_term_proposal_ref'] = 'missing', 'responsibles.0.office_term_proposal_ref'],
    'empty responsibility' => [fn (&$p) => $p['responsibles'][0] = [], 'responsibles.0'],
    'unknown UUID' => [fn (&$p) => $p['responsibles'][0]['official_id'] = (string) Str::uuid(), 'responsibles.0.official_id'],
    'duplicate ref' => [fn (&$p) => $p['directory_proposals'][1]['ref'] = 'office-1', 'directory_proposals.1.ref'],
    'wrong proposal type' => [fn (&$p) => $p['directory_proposals'][0]['official_proposal_ref'] = 'institution-1', 'directory_proposals.0.official_proposal_ref'],
    'backwards dates' => [fn (&$p) => $p['deadline'] = ['type' => 'range', 'value' => ['from' => '2027-06-08', 'to' => '2027-06-01']], 'deadline.value.to'],
    'unanchored relative deadline' => [fn (&$p) => $p['deadline'] = ['type' => 'relative', 'value' => ['amount' => 100, 'unit' => 'day']], 'deadline.value.anchor_on'],
    'missing deadline type' => [fn (&$p) => $p['deadline'] = [], 'deadline'],
]);

it('validates cross-field references and explicit nulls against the whole replacement', function (): void {
    Sanctum::actingAs(promiseMember());
    $id = $this->postJson('/promise-submissions', promiseSubmission())->assertCreated()->json('data.id');
    $this->patchJson("/promise-contributions/$id", ['expected_version' => 1, 'directory_proposals' => []])
        ->assertUnprocessable()->assertJsonValidationErrors('responsibles.0.institution_proposal_ref', 'messages');
    $this->patchJson("/promise-contributions/$id", ['expected_version' => 1, 'original_title' => null])
        ->assertUnprocessable()->assertJsonValidationErrors('original_title', 'messages');
    $this->patchJson("/promise-contributions/$id", ['expected_version' => 1, 'ai_review' => null])
        ->assertUnprocessable();
    $this->assertDatabaseCount('promise_contribution_revisions', 1);
});

it('blocks private reads and writes for a pending-deletion account even when it is an administrator', function (): void {
    $admin = promiseEditor();
    $admin->update(['deletion_requested_at' => now(), 'deletion_scheduled_for' => now()->addDays(15)]);
    Sanctum::actingAs($admin);

    $this->getJson('/users/promise-contributions')->assertForbidden()->assertJsonPath('messages.0', 'you_are_pending_deletion');
    $this->getJson('/editorial/promise-contributions')->assertForbidden();
    $this->postJson('/editorial/promises')->assertForbidden();
    $this->postJson('/promise-submissions', promiseSubmission())->assertForbidden();
    $this->assertDatabaseCount('promise_contributions', 0);
});

it('rolls back the draft, revision or submission state when its audit fails', function (): void {
    Sanctum::actingAs(promiseMember());
    $failEvent = ContributionEvent::Created;
    PromiseContributionEvent::creating(function (PromiseContributionEvent $event) use (&$failEvent): void {
        if ($event->getAttribute('event') === $failEvent) {
            throw new RuntimeException('Fictional audit storage failure');
        }
    });

    $this->postJson('/promise-submissions', promiseSubmission())->assertServerError();
    $this->assertDatabaseCount('promise_contributions', 0);
    $this->assertDatabaseCount('promise_contribution_revisions', 0);

    $failEvent = ContributionEvent::Edited;
    $uuid = $this->postJson('/promise-submissions', promiseSubmission())->assertCreated()->json('data.id');
    $this->patchJson("/promise-contributions/$uuid", ['expected_version' => 1, 'original_title' => 'An edit that must roll back'])
        ->assertServerError();
    $this->assertDatabaseCount('promise_contribution_revisions', 1);

    $failEvent = ContributionEvent::Submitted;
    $this->postJson("/promise-contributions/$uuid/submit", ['expected_version' => 1])->assertServerError();
    $this->getJson("/promise-contributions/$uuid")->assertOk()
        ->assertJsonPath('data.state', 'draft')->assertJsonPath('data.submitted_at', null)
        ->assertJsonPath('data.payload.original_title', promiseSubmission()['original_title']);
    $this->assertDatabaseCount('promise_contribution_events', 1);
});

it('rate limits contribution writes per account', function (): void {
    Sanctum::actingAs(promiseMember());
    for ($i = 0; $i < 20; $i++) {
        $this->postJson('/promise-submissions')->assertCreated();
    }
    $this->postJson('/promise-submissions')->assertTooManyRequests();
    $this->assertDatabaseCount('promise_contributions', 20);
    Sanctum::actingAs(promiseMember());
    $this->postJson('/promise-submissions')->assertCreated();
});
