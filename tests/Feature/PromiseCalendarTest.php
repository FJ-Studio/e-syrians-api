<?php

declare(strict_types=1);

use Tests\TestCase;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use App\Models\Promises\Promise;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Queue::fake();
});

afterEach(function (): void {
    $this->travelBack();
});

function calendarSource(): array
{
    return ['url' => 'https://example.org/fictional-calendar-source', 'publisher' => 'Fictional archive', 'source_language' => 'en'];
}

function calendarApprove(TestCase $test, User $reviewer, string $input): array
{
    Sanctum::actingAs($reviewer);

    return $test->postJson("/editorial/promise-contributions/$input/approve", ['expected_version' => 1])
        ->assertOk()->json('data');
}

function calendarPublish(TestCase $test, User $author, User $reviewer, string $title, array $deadline): Promise
{
    Sanctum::actingAs($author);
    $input = $test->postJson('/promise-submissions', [
        'original_title' => $title,
        'original_text' => 'A fictional public commitment with a cited announcement.',
        'original_language' => 'en',
        'statement_on' => '2027-05-01',
        'deadline' => $deadline,
        'sources' => [calendarSource()],
        'directory_proposals' => [
            ['ref' => 'office', 'type' => 'institution', 'name' => 'Fictional calendar office', 'language' => 'en',
                'name_translations' => ['ar' => 'مكتب التقويم الخيالي', 'ku' => 'Ofîsa salnameyê ya xeyalî']],
        ],
        'responsibles' => [['institution_proposal_ref' => 'office']],
    ])->assertCreated()->json('data.id');
    $test->postJson("/promise-contributions/$input/submit", ['expected_version' => 1])->assertOk();
    $published = calendarApprove($test, $reviewer, $input);

    return Promise::query()->where('uuid', $published['promise_id'])->firstOrFail();
}

it('matches inclusive deadline-period overlaps on list and calendar with stable, complete pagination', function (): void {
    $this->travelTo(Date::parse('2028-02-28T21:30:00Z'));
    $author = User::factory()->create(['verified_at' => now()]);
    $reviewer = User::factory()->create()->assignRole('admin');
    $records = [];
    foreach ([
        'Year' => ['type' => 'year', 'value' => '2028'],
        'Month' => ['type' => 'month', 'value' => '2028-02', 'source_text' => 'By the end of February', 'source_language' => 'en'],
        'Range' => ['type' => 'range', 'value' => ['from' => '2028-02-28', 'to' => '2028-03-02']],
        'Leap day' => ['type' => 'exact', 'value' => '2028-02-29'],
        'Relative' => ['type' => 'relative', 'value' => ['amount' => 1, 'unit' => 'month', 'anchor_on' => '2028-01-31']],
        'Previous day' => ['type' => 'exact', 'value' => '2028-02-28'],
        'Next day' => ['type' => 'exact', 'value' => '2028-03-01'],
        'Vague' => ['type' => 'none', 'source_text' => 'Soon'],
    ] as $key => $deadline) {
        $records[$key] = calendarPublish($this, $author, $reviewer, 'Fictional '.$key, $deadline)->uuid;
    }
    auth()->forgetGuards();
    $window = 'from=2028-02-29&to=2028-02-29';
    $first = $this->getJson('/promises/calendar?'.$window.'&per_page=2', ['Accept-Language' => 'ar'])
        ->assertOk()->assertJsonPath('data.total', 5)->assertJsonPath('data.last_page', 3)
        ->assertJsonPath('data.timezone', 'Asia/Damascus')->assertJsonPath('data.as_of_on', '2028-02-29')
        ->assertJsonPath('data.window.from', '2028-02-29')
        ->assertJsonPath('data.entries.0.id', $records['Year'])
        ->assertJsonPath('data.entries.0.deadline.period.end_on', '2028-12-31')
        ->assertJsonPath('data.entries.1.id', $records['Month'])
        ->assertJsonPath('data.entries.1.statement_on', '2027-05-01')
        ->assertJsonPath('data.entries.1.deadline.type', 'month')
        ->assertJsonPath('data.entries.1.deadline.source_text', 'By the end of February')
        ->assertJsonPath('data.entries.1.deadline.period.end_on', '2028-02-29')
        ->assertJsonPath('data.entries.1.deadline_state', 'in_window');
    $second = $this->getJson('/promises/calendar?'.$window.'&per_page=2&page=2')->assertOk()->assertJsonPath('data.total', 5)
        ->assertJsonPath('data.entries.0.id', $records['Range']);
    $third = $this->getJson('/promises/calendar?'.$window.'&per_page=2&page=3')->assertOk()->assertJsonCount(1, 'data.entries');
    $tied = [$records['Leap day'], $records['Relative']];
    sort($tied);
    expect([$second->json('data.entries.1.id'), $third->json('data.entries.0.id')])->toBe($tied);
    $list = $this->getJson('/promises?'.$window)->assertOk()->assertJsonPath('data.total', 5);
    $entries = [...$first->json('data.entries'), ...$second->json('data.entries'), ...$third->json('data.entries')];
    expect(array_column($entries, 'id'))->toEqualCanonicalizing(array_column($list->json('data.promises'), 'id'));
    $this->getJson('/promises/calendar?'.$window.'&q=Relative&deadline_state=in_window')->assertOk()->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.entries.0.deadline.value.anchor_on', '2028-01-31')
        ->assertJsonPath('data.entries.0.deadline.period.start_on', '2028-02-29');
    $this->getJson('/promises/calendar?'.$window.'&deadline_state=undated')->assertOk()->assertJsonPath('data.total', 0);
    $this->getJson('/promises?deadline_state=undated')->assertOk()->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.promises.0.id', $records['Vague'])->assertJsonPath('data.promises.0.deadline.period', null);
    $this->getJson('/promises?deadline_state=dated')->assertOk()->assertJsonPath('data.total', 7);
    $this->getJson('/promises?deadline_state=upcoming')->assertOk()->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.promises.0.id', $records['Next day']);
    Http::assertNothingSent();
    Queue::assertNothingPushed();
});

it('marks a deadline overdue only after midnight in Damascus and keeps formal decisions independent', function (): void {
    $this->travelTo(Date::parse('2028-03-01T20:59:59Z'));
    $author = User::factory()->create(['verified_at' => now()]);
    $reviewer = User::factory()->create()->assignRole('admin');
    $people = [];
    foreach (['not_assessed', 'fulfilled', 'withdrawn', 'not_fulfilled'] as $status) {
        $promise = calendarPublish($this, $author, $reviewer, 'Fictional status '.$status, ['type' => 'exact', 'value' => '2028-03-01']);
        $people[$status] = $promise->uuid;
        if ($status !== 'not_assessed') {
            $input = $this->postJson('/editorial/promises/'.$promise->uuid.'/assessments', [
                'expected_public_version' => 1,
                'status' => $status, 'rationale' => 'A public finding with fictional evidence.',
                'new_sources' => [calendarSource()],
            ])->assertCreated()->json('data.id');
            calendarApprove($this, $reviewer, $input);
        }
    }
    auth()->forgetGuards();
    $this->getJson('/promises?deadline_state=in_window')->assertOk()->assertJsonPath('data.as_of_on', '2028-03-01')
        ->assertJsonPath('data.total', 4);
    $this->getJson('/promises?deadline_state=overdue')->assertOk()->assertJsonPath('data.total', 0);

    $this->travelTo(Date::parse('2028-03-01T21:00:00Z'));
    $this->getJson('/promises?deadline_state=overdue&assessment=not_assessed')->assertOk()
        ->assertJsonPath('data.as_of_on', '2028-03-02')->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.promises.0.id', $people['not_assessed'])
        ->assertJsonPath('data.promises.0.assessment_status', 'not_assessed');
    $this->getJson('/promises?deadline_state=overdue')->assertOk()->assertJsonPath('data.total', 2);
    $this->getJson('/promises?deadline_state=past')->assertOk()->assertJsonPath('data.total', 2);
    $this->getJson('/promises/calendar?from=2028-03-01&to=2028-03-01&assessment=fulfilled')->assertOk()
        ->assertJsonPath('data.total', 1)->assertJsonPath('data.entries.0.id', $people['fulfilled'])
        ->assertJsonPath('data.entries.0.deadline_state', 'past');
    $this->getJson('/promises/'.$people['withdrawn'])->assertOk()
        ->assertJsonPath('data.deadline_state', 'past')->assertJsonPath('data.assessment.status', 'withdrawn');
    $this->assertDatabaseCount('promise_formal_assessments', 3);
});

it('uses only the current approved deadline for browsing while keeping original and corrected periods in history', function (): void {
    $this->travelTo(Date::parse('2028-07-01T00:00:00Z'));
    $author = User::factory()->create(['verified_at' => now()]);
    $reviewer = User::factory()->create()->assignRole('admin');
    $promise = calendarPublish($this, $author, $reviewer, 'Fictional reopening', ['type' => 'month', 'value' => '2028-06']);
    $path = '/promises/'.$promise->uuid;
    $original = '/promises/calendar?from=2028-06-30&to=2028-06-30';
    $extended = '/promises/calendar?from=2028-08-31&to=2028-08-31';
    $input = $this->postJson('/editorial'.$path.'/deadline-revisions', [
        'expected_public_version' => 1, 'kind' => 'extension', 'announced_on' => '2028-07-01',
        'deadline' => ['type' => 'month', 'value' => '2028-08'], 'source' => calendarSource(), 'reason' => 'Private deadline note.',
    ])->assertCreated()->json('data.id');
    auth()->forgetGuards();
    $this->getJson($original)->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.entries.0.deadline_state', 'overdue');
    $this->getJson($extended)->assertOk()->assertJsonPath('data.total', 0);

    calendarApprove($this, $reviewer, $input);
    auth()->forgetGuards();
    $this->getJson($original)->assertOk()->assertJsonPath('data.total', 0);
    $this->getJson($extended)->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.entries.0.deadline_state', 'upcoming');
    $this->getJson($path)->assertOk()->assertJsonPath('data.deadlines.original.period.end_on', '2028-06-30')
        ->assertJsonPath('data.deadlines.current.period.end_on', '2028-08-31');
    $this->getJson($path.'/history')->assertOk()
        ->assertJsonPath('data.history.0.event', 'deadline_extended')
        ->assertJsonPath('data.history.0.deadline_change.evidence.url', calendarSource()['url'])
        ->assertJsonPath('data.history.1.deadline.period.end_on', '2028-06-30')->assertDontSee('Private deadline note.');

    Sanctum::actingAs($reviewer);
    $corrected = $this->postJson('/editorial'.$path.'/deadline-revisions', [
        'expected_public_version' => 2, 'kind' => 'correction',
        'deadline' => ['type' => 'none', 'source_text' => 'When ready'], 'source' => calendarSource(), 'reason' => 'Correct stated precision.',
    ])->assertCreated()->json('data.id');
    calendarApprove($this, $reviewer, $corrected);
    auth()->forgetGuards();
    $this->getJson($extended)->assertOk()->assertJsonPath('data.total', 0);
    $this->getJson('/promises?deadline_state=undated')->assertOk()->assertJsonPath('data.total', 1);
    $this->getJson($path)->assertOk()->assertJsonPath('data.deadlines.current.source_text', 'When ready')
        ->assertJsonPath('data.deadlines.current.period', null);
});

it('never includes taken-down promises in calendar counts or date-window lists', function (): void {
    $author = User::factory()->create(['verified_at' => now()]);
    $reviewer = User::factory()->create()->assignRole('admin');
    $promise = calendarPublish($this, $author, $reviewer, 'Fictional takedown', ['type' => 'exact', 'value' => '2028-06-30']);
    $this->postJson('/editorial/promises/'.$promise->uuid.'/unpublish', [
        'expected_public_version' => 1, 'reason' => 'A private takedown reason.',
    ])->assertOk();
    auth()->forgetGuards();
    $this->getJson('/promises/calendar?from=2028-06-30&to=2028-06-30')->assertOk()->assertJsonPath('data.total', 0)
        ->assertJsonPath('data.entries', [])->assertDontSee('Fictional takedown');
    $this->getJson('/promises?from=2028-06-30&to=2028-06-30')->assertOk()->assertJsonPath('data.total', 0);
});

it('requires a valid paired calendar window bounded to 366 inclusive days', function (): void {
    $this->getJson('/promises/calendar')->assertUnprocessable()->assertJsonValidationErrors(['from', 'to'], 'messages');
    $this->getJson('/promises?to=2028-01-01')->assertUnprocessable()->assertJsonValidationErrors('from', 'messages');
    $this->getJson('/promises/calendar?from=2028-01-01&to=2028-12-31')->assertOk()->assertJsonPath('data.total', 0);
    $this->getJson('/promises/calendar?from=2028-01-01&to=2029-01-01')->assertUnprocessable()->assertJsonValidationErrors('to', 'messages');
    $this->getJson('/promises?from=2028-01-01&to=2029-01-01')->assertUnprocessable()->assertJsonValidationErrors('to', 'messages');
    $this->getJson('/promises/calendar?from=2028-01-02&to=2028-01-01')->assertUnprocessable()->assertJsonValidationErrors('to', 'messages');
    $this->getJson('/promises/calendar?from=2027-02-29&to=2027-03-01')->assertUnprocessable()->assertJsonValidationErrors('from', 'messages');
    $this->getJson('/promises/calendar?from=0999-12-31&to=1000-01-01')->assertUnprocessable();
    $this->getJson('/promises/options')->assertOk()->assertJsonPath('data.calendar_max_window_days', 366)
        ->assertJsonPath('data.deadline_states', ['dated', 'undated', 'upcoming', 'in_window', 'overdue', 'past']);
});

it('backfills only grounded dated revisions using the same period calculation as publication', function (): void {
    $author = User::factory()->create(['verified_at' => now()]);
    $reviewer = User::factory()->create()->assignRole('admin');
    $relative = ['type' => 'relative', 'value' => ['amount' => 1, 'unit' => 'month', 'anchor_on' => '2028-01-31']];
    $grounded = calendarPublish($this, $author, $reviewer, 'Fictional legacy deadline', $relative)->revisions()->sole();
    $ungrounded = calendarPublish($this, $author, $reviewer, 'Fictional missing anchor', $relative)->revisions()->sole();
    $undated = calendarPublish($this, $author, $reviewer, 'Fictional undated legacy', ['type' => 'none'])->revisions()->sole();
    DB::table('promise_revisions')->whereIn('id', [$grounded->id, $ungrounded->id])
        ->update(['deadline_start_on' => null, 'deadline_end_on' => null]);
    DB::table('promise_revisions')->where('id', $ungrounded->id)->update([
        'deadline_details' => json_encode(['type' => 'relative', 'value' => ['amount' => 1, 'unit' => 'month']], JSON_THROW_ON_ERROR),
    ]);

    $migration = require database_path('migrations/2026_12_19_000008_backfill_promise_deadline_periods.php');
    $migration->up();
    $migration->up();
    expect($grounded->fresh()->deadlinePeriod()?->endOn)->toBe('2028-02-29')
        ->and($grounded->fresh()->getAttribute('updated_at')->equalTo($grounded->getAttribute('updated_at')))->toBeTrue()
        ->and($undated->fresh()->deadlinePeriod())->toBeNull()
        ->and($ungrounded->fresh()->deadlinePeriod())->toBeNull();
    auth()->forgetGuards();
    $this->getJson('/promises/calendar?from=2028-02-29&to=2028-02-29')->assertOk()->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.entries.0.id', $grounded->promise->uuid);
});
