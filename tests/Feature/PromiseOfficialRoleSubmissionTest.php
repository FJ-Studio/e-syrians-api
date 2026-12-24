<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use App\Enums\Promises\ContributionKind;
use App\Models\Promises\PromiseOfficial;
use App\Models\Promises\PromiseOfficeTerm;
use App\Models\Promises\PromiseInstitution;
use Tests\Support\PromiseFoundationFixture;
use App\Models\Promises\PromiseContribution;
use App\Models\Promises\PromiseContributionRevision;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Queue::fake();
    $this->member = User::factory()->create(['verified_at' => now()]);
    $this->editor = User::factory()->create()->assignRole('admin');
    $input = PromiseContributionRevision::factory()->submitted()->create([
        'contribution_id' => PromiseContribution::factory()->create([
            'kind' => ContributionKind::Institution, 'submitted_by' => $this->member->id,
        ])->id,
        'payload' => ['type' => 'institution', 'name' => 'Fictional library service', 'language' => 'en'],
    ]);
    $review = PromiseFoundationFixture::approve($input, $this->editor);
    $this->institution = PromiseInstitution::query()->create([
        'name' => 'Fictional library service', 'language' => 'en', 'approved_review_id' => $review->id,
    ]);
    Sanctum::actingAs($this->member);
});

function officialWithRole(PromiseInstitution $institution): array
{
    return [
        'type' => 'official', 'name' => 'سلمى المثال', 'language' => 'ar',
        'name_translations' => ['en' => 'Salma Example', 'ku' => 'Selma Mînak'],
        'office_term' => [
            'institution_id' => $institution->uuid, 'role' => 'Public library director', 'language' => 'en',
            'starts_on' => '2028-02-29', 'ends_on' => null,
        ],
    ];
}

function submitOfficialRole(array $payload): string
{
    $test = test();
    $id = $test->postJson('/promise-directory-submissions', $payload)->assertCreated()->json('data.id');
    $test->postJson("/promise-contributions/$id/submit", ['expected_version' => 1])->assertOk();

    return $id;
}

it('keeps a combined person and role private and publishes both atomically under one approval', function (): void {
    $payload = officialWithRole($this->institution);
    $id = $this->postJson('/promise-directory-submissions', $payload)->assertCreated()
        ->assertJsonPath('data.kind', 'official')->assertJsonPath('data.state', 'draft')
        ->assertJsonPath('data.payload.office_term', $payload['office_term'])->json('data.id');
    $this->getJson('/users/promise-contributions?kind=official')->assertOk()->assertJsonPath('data.total', 1);
    $this->postJson("/promise-contributions/$id/submit", ['expected_version' => 1])->assertOk();
    $this->postJson("/editorial/promise-contributions/$id/approve", ['expected_version' => 1])->assertForbidden();
    $this->getJson('/promises/officials')->assertOk()->assertJsonPath('data.total', 0);
    $this->getJson('/promises/institutions/'.$this->institution->uuid)->assertOk()->assertJsonPath('data.total', 0);
    $this->assertDatabaseCount('promise_officials', 0);
    $this->assertDatabaseCount('promise_office_terms', 0);

    Sanctum::actingAs($this->editor);
    $response = $this->postJson("/editorial/promise-contributions/$id/approve", ['expected_version' => 1])
        ->assertOk()->assertJsonPath('data.state', 'approved');
    $official = PromiseOfficial::query()->sole();
    $term = PromiseOfficeTerm::query()->sole();
    $response->assertJsonPath('data.resolved_directory.entry', $official->uuid)
        ->assertJsonPath('data.resolved_directory.office_term', $term->uuid);
    expect($term->official_id)->toBe($official->id)
        ->and($term->institution_id)->toBe($this->institution->id)
        ->and($term->approved_review_id)->toBe($official->approved_review_id)
        ->and($term->role)->toBe('Public library director')
        ->and($term->language)->toBe('en')
        ->and($term->starts_on->toDateString())->toBe('2028-02-29')
        ->and($term->ends_on)->toBeNull();
    $this->assertDatabaseCount('promise_contributions', 2); // Existing institution plus one combined submission.
    $this->assertDatabaseCount('promise_summary_refresh_requests', 0);
    $this->assertDatabaseCount('promises', 0);
    auth()->forgetGuards();
    $this->getJson('/promises/officials/'.$official->uuid, ['Accept-Language' => 'ku'])->assertOk()
        ->assertJsonPath('data.name', 'Selma Mînak')
        ->assertJsonPath('data.attribution.contributor.id', (string) $this->member->uuid)
        ->assertJsonPath('data.attribution.approver.id', (string) $this->editor->uuid)
        ->assertJsonPath('data.office_terms.0.id', $term->uuid)
        ->assertJsonPath('data.office_terms.0.institution.id', $this->institution->uuid);
    $this->getJson('/promises/institutions/'.$this->institution->uuid)->assertOk()
        ->assertJsonPath('data.office_terms.0.official.id', $official->uuid);
    Sanctum::actingAs($this->editor);
    $this->postJson("/editorial/promise-contributions/$id/approve", ['expected_version' => 1])->assertConflict();
    $this->assertDatabaseCount('promise_office_terms', 1);
});

it('preserves person-only proposals and unknown role dates without inventing an employer or a current term', function (bool $explicitNull): void {
    $payload = officialWithRole($this->institution);
    if ($explicitNull) {
        $payload['office_term'] = null;
    } else {
        unset($payload['office_term']);
    }
    $id = submitOfficialRole($payload);
    Sanctum::actingAs($this->editor);
    $this->postJson("/editorial/promise-contributions/$id/approve", ['expected_version' => 1])->assertOk()
        ->assertJsonMissingPath('data.resolved_directory.office_term');
    $this->assertDatabaseCount('promise_officials', 1);
    $this->assertDatabaseCount('promise_office_terms', 0);
    Sanctum::actingAs($this->member);
    $payload['office_term'] = ['role' => 'Fictional adviser', 'language' => 'ku', 'institution_id' => $this->institution->uuid];
    $second = submitOfficialRole($payload);
    Sanctum::actingAs($this->editor);
    $person = PromiseOfficial::query()->sole();
    $this->postJson("/editorial/promise-contributions/$second/approve", [
        'expected_version' => 1, 'directory_resolutions' => ['entry' => $person->uuid],
    ])->assertOk();
    expect(PromiseOfficeTerm::query()->sole()->starts_on)->toBeNull()
        ->and(PromiseOfficeTerm::query()->sole()->ends_on)->toBeNull();
    $this->assertDatabaseCount('promise_officials', 1);
})->with([false, true]);

it('validates the complete nested role and rejects identity overrides or publication fields', function (Closure $change, string $field): void {
    $payload = officialWithRole($this->institution);
    $change($payload);
    $this->postJson('/promise-directory-submissions', $payload)->assertUnprocessable()
        ->assertJsonValidationErrors($field, 'messages');
    $this->assertDatabaseCount('promise_contributions', 1);
    $this->assertDatabaseCount('promise_officials', 0);
    $this->assertDatabaseCount('promise_office_terms', 0);
})->with([
    'empty role object' => [fn (&$p) => $p['office_term'] = [], 'office_term.role'],
    'scalar role' => [fn (&$p) => $p['office_term'] = 'Director', 'office_term'],
    'role list' => [fn (&$p) => $p['office_term'] = [['role' => 'Director']], 'office_term'],
    'missing institution' => [fn (&$p) => $p['office_term']['institution_id'] = null, 'office_term.institution_id'],
    'pending institution proposal' => [fn (&$p) => $p['office_term']['institution_id'] = (string) Str::uuid(), 'office_term.institution_id'],
    'invalid institution ID' => [fn (&$p) => $p['office_term']['institution_id'] = 'not-a-uuid', 'office_term.institution_id'],
    'missing title' => [fn (&$p) => $p['office_term']['role'] = '', 'office_term.role'],
    'oversized title' => [fn (&$p) => $p['office_term']['role'] = str_repeat('x', 161), 'office_term.role'],
    'markup title' => [fn (&$p) => $p['office_term']['role'] = '<b>Director</b>', 'office_term.role'],
    'missing language' => [fn (&$p) => $p['office_term']['language'] = null, 'office_term.language'],
    'invalid language' => [fn (&$p) => $p['office_term']['language'] = 'Arabic!', 'office_term.language'],
    'invalid leap day' => [fn (&$p) => $p['office_term']['starts_on'] = '2027-02-29', 'office_term.starts_on'],
    'inverted dates' => [fn (&$p) => $p['office_term']['ends_on'] = '2028-02-28', 'office_term.ends_on'],
    'unreviewed publication' => [fn (&$p) => $p['office_term']['approved_review_id'] = 1, 'office_term'],
    'different official' => [fn (&$p) => $p['office_term']['official_id'] = (string) Str::uuid(), 'office_term'],
    'proposal reference' => [fn (&$p) => $p['office_term']['institution_proposal_ref'] = 'new-institution', 'office_term'],
    'nested type' => [fn (&$p) => $p['office_term']['type'] = 'office_term', 'office_term'],
    'role attached to institution' => [fn (&$p) => $p['type'] = 'institution', 'payload'],
]);

it('keeps owner access and editorial decisions separate and resubmits the exact edited combined revision', function (): void {
    $id = submitOfficialRole(officialWithRole($this->institution));
    Sanctum::actingAs(User::factory()->create(['verified_at' => now()]));
    $this->getJson("/promise-contributions/$id")->assertNotFound();
    $this->patchJson("/promise-contributions/$id", ['expected_version' => 1, 'office_term' => null])->assertNotFound();
    Sanctum::actingAs($this->editor);
    $path = "/editorial/promise-contributions/$id";
    $this->postJson("$path/request-changes", ['expected_version' => 1, 'reason' => 'Clarify the role title.'])->assertOk();
    Sanctum::actingAs($this->member);
    $this->postJson("/promise-contributions/$id/submit", ['expected_version' => 1])->assertConflict();
    $role = officialWithRole($this->institution)['office_term'];
    $role['role'] = 'Fictional regional library director';
    $this->patchJson("/promise-contributions/$id", ['expected_version' => 1, 'office_term' => $role])
        ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.payload.office_term.role', $role['role']);
    $this->postJson("/promise-contributions/$id/submit", ['expected_version' => 2])->assertOk();
    Sanctum::actingAs($this->editor);
    $this->postJson("$path/approve", ['expected_version' => 1])->assertConflict();
    $this->postJson("$path/approve", ['expected_version' => 2])->assertOk();
    expect(PromiseOfficeTerm::query()->sole()->role)->toBe($role['role']);
    $this->assertDatabaseCount('promise_review_decisions', 3);
});

it('rolls back the person and decision if the role cannot be saved', function (): void {
    $id = submitOfficialRole(officialWithRole($this->institution));
    Sanctum::actingAs($this->editor);
    $dispatcher = PromiseOfficeTerm::getEventDispatcher();
    PromiseOfficeTerm::setEventDispatcher(clone $dispatcher);
    try {
        PromiseOfficeTerm::creating(static fn (): bool => false);
        $this->postJson("/editorial/promise-contributions/$id/approve", ['expected_version' => 1])->assertServerError();
    } finally {
        PromiseOfficeTerm::setEventDispatcher($dispatcher);
    }
    $this->assertDatabaseCount('promise_officials', 0);
    $this->assertDatabaseCount('promise_office_terms', 0);
    $this->assertDatabaseCount('promise_review_decisions', 1);
    $this->assertDatabaseCount('promise_review_directory_maps', 0);
    expect(PromiseContribution::query()->where('uuid', $id)->sole()->status->value)->toBe('pending_review');
    $this->postJson("/editorial/promise-contributions/$id/approve", ['expected_version' => 1])->assertOk();
    $this->assertDatabaseCount('promise_officials', 1);
    $this->assertDatabaseCount('promise_office_terms', 1);
});

it('reuses existing person and role resolutions and requires an explicit decision for changed roles', function (): void {
    $payload = officialWithRole($this->institution);
    $id = submitOfficialRole($payload);
    Sanctum::actingAs($this->editor);
    $path = "/editorial/promise-contributions/$id/approve";
    $this->postJson($path, ['expected_version' => 1])->assertOk();
    $person = PromiseOfficial::query()->sole();
    $first = PromiseOfficeTerm::query()->sole();
    Sanctum::actingAs($this->member);
    $second = submitOfficialRole($payload);
    Sanctum::actingAs($this->editor);
    $this->postJson("/editorial/promise-contributions/$second/approve", [
        'expected_version' => 1, 'directory_resolutions' => ['entry' => $person->uuid, 'office_term' => $first->uuid],
    ])->assertOk();
    Sanctum::actingAs($this->member);
    $this->patchJson("/promise-contributions/$id", ['expected_version' => 1, 'office_term' => [
        ...$payload['office_term'], 'role' => 'Fictional regional director',
    ]])->assertOk()->assertJsonPath('data.version', 2);
    Sanctum::actingAs($this->editor);
    $this->postJson($path, ['expected_version' => 2])->assertUnprocessable()
        ->assertJsonValidationErrors('directory_resolutions.office_term', 'messages');
    $this->postJson($path, ['expected_version' => 2, 'directory_resolutions' => ['office_term' => null]])->assertOk()
        ->assertJsonPath('data.resolved_directory.entry', $person->uuid);
    $this->assertDatabaseCount('promise_officials', 1);
    $this->assertDatabaseCount('promise_office_terms', 2);
    expect($first->fresh()->role)->toBe('Public library director');

    Sanctum::actingAs($this->member);
    $this->patchJson("/promise-contributions/$id", ['expected_version' => 2, 'office_term' => null])->assertOk();
    Sanctum::actingAs($this->editor);
    $this->postJson($path, ['expected_version' => 3])->assertOk()->assertJsonMissingPath('data.resolved_directory.office_term');
    $this->assertDatabaseCount('promise_office_terms', 2); // Clearing the proposal is not a historical takedown.
});

it('rejects mismatched role reuse and unknown resolution or name keys without partial publication', function (): void {
    $payload = officialWithRole($this->institution);
    $firstId = submitOfficialRole($payload);
    Sanctum::actingAs($this->editor);
    $this->postJson("/editorial/promise-contributions/$firstId/approve", ['expected_version' => 1])->assertOk();
    $firstTerm = PromiseOfficeTerm::query()->sole();
    Sanctum::actingAs($this->member);
    $secondId = submitOfficialRole([...$payload, 'name' => 'شخص خيالي آخر']);
    Sanctum::actingAs($this->editor);
    $path = "/editorial/promise-contributions/$secondId/approve";
    $this->postJson($path, ['expected_version' => 1, 'directory_resolutions' => ['office_term' => $firstTerm->uuid]])
        ->assertUnprocessable()->assertJsonValidationErrors('directory_resolutions.office_term', 'messages');
    $this->postJson($path, ['expected_version' => 1, 'directory_resolutions' => ['institution' => $this->institution->uuid]])
        ->assertUnprocessable()->assertJsonValidationErrors('directory_resolutions.institution', 'messages');
    $this->postJson($path, ['expected_version' => 1, 'directory_names' => ['office_term' => ['ar' => 'عنوان']]])
        ->assertUnprocessable()->assertJsonValidationErrors('directory_names.office_term', 'messages');
    $this->assertDatabaseCount('promise_officials', 1);
    $this->assertDatabaseCount('promise_office_terms', 1);
    $this->assertDatabaseCount('promise_review_decisions', 2);
});

it('does not allow an ordinary person-only approval to authorize an unrelated role', function (): void {
    $payload = officialWithRole($this->institution);
    unset($payload['office_term']);
    $id = submitOfficialRole($payload);
    Sanctum::actingAs($this->editor);
    $this->postJson("/editorial/promise-contributions/$id/approve", ['expected_version' => 1])->assertOk();
    $person = PromiseOfficial::query()->sole();
    expect(fn () => PromiseOfficeTerm::query()->create([
        'official_id' => $person->id, 'institution_id' => $this->institution->id,
        'approved_review_id' => $person->approved_review_id, 'role' => 'Unreviewed role', 'language' => 'en',
    ]))->toThrow(LogicException::class);
});

it('refuses an institution without a submitted human approval even when its UUID exists', function (): void {
    // Simulate an inconsistent legacy row in the isolated test database. The
    // normal model correctly forbids removing this immutable submission stamp.
    DB::table('promise_contribution_revisions')->where('id', $this->institution->approvedReview->contribution_revision_id)
        ->update(['submitted_at' => null]);
    $this->postJson('/promise-directory-submissions', officialWithRole($this->institution))->assertUnprocessable()
        ->assertJsonValidationErrors('office_term.institution_id', 'messages');
    $this->assertDatabaseCount('promise_contributions', 1);
});

it('replaces the optional role as a whole, preserves omitted roles, and clears them only with explicit null', function (): void {
    $input = officialWithRole($this->institution);
    $id = $this->postJson('/promise-directory-submissions', $input)->assertCreated()->json('data.id');
    $this->patchJson("/promise-contributions/$id", ['expected_version' => 1, 'office_term' => ['role' => 'Incomplete change']])
        ->assertUnprocessable()->assertJsonValidationErrors(['office_term.institution_id', 'office_term.language'], 'messages');
    $this->getJson("/promise-contributions/$id")->assertOk()->assertJsonPath('data.version', 1);
    $this->patchJson("/promise-contributions/$id", ['expected_version' => 1, 'name' => 'سلمى المثال المعدّل'])
        ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.payload.office_term', $input['office_term']);
    $this->patchJson("/promise-contributions/$id", ['expected_version' => 2, 'office_term' => null])
        ->assertOk()->assertJsonPath('data.version', 3)->assertJsonPath('data.payload.office_term', null);
    $this->postJson("/promise-contributions/$id/submit", ['expected_version' => 3])->assertOk();
    Sanctum::actingAs($this->editor);
    $this->postJson("/editorial/promise-contributions/$id/approve", ['expected_version' => 3])->assertOk();
    $this->assertDatabaseCount('promise_office_terms', 0);
});

it('keeps both records unpublished after a negative decision', function (string $decision): void {
    $id = submitOfficialRole(officialWithRole($this->institution));
    Sanctum::actingAs($this->editor);
    $this->postJson("/editorial/promise-contributions/$id/$decision", [
        'expected_version' => 1, 'reason' => 'Please verify the fictional affiliation.',
    ])->assertOk();
    $this->assertDatabaseCount('promise_officials', 0);
    $this->assertDatabaseCount('promise_office_terms', 0);
    $this->assertDatabaseCount('promise_review_directory_maps', 0);
})->with(['reject', 'request-changes']);

it('reuses unchanged combined resolutions and requires a new role resolution if the editor chooses another person', function (): void {
    $payload = officialWithRole($this->institution);
    $id = submitOfficialRole($payload);
    Sanctum::actingAs($this->editor);
    $path = "/editorial/promise-contributions/$id/approve";
    $this->postJson($path, ['expected_version' => 1])->assertOk();
    $person = PromiseOfficial::query()->sole();
    $term = PromiseOfficeTerm::query()->sole();
    Sanctum::actingAs($this->member);
    $translations = $payload['name_translations'];
    $translations['en'] = 'Salma Example (proposed spelling)';
    $this->patchJson("/promise-contributions/$id", ['expected_version' => 1, 'name_translations' => $translations])->assertOk();
    Sanctum::actingAs($this->editor);
    $this->postJson($path, ['expected_version' => 2, 'directory_resolutions' => ['entry' => $person->uuid]])
        ->assertOk()->assertJsonPath('data.resolved_directory.office_term', $term->uuid);
    $this->assertDatabaseCount('promise_office_terms', 1);

    Sanctum::actingAs($this->member);
    $other = submitOfficialRole([...$payload, 'name' => 'شخص مثال آخر', 'office_term' => null]);
    Sanctum::actingAs($this->editor);
    $otherPerson = $this->postJson("/editorial/promise-contributions/$other/approve", ['expected_version' => 1])
        ->assertOk()->json('data.resolved_directory.entry');
    Sanctum::actingAs($this->member);
    $this->patchJson("/promise-contributions/$id", ['expected_version' => 2, 'name' => 'شخص مثال آخر'])->assertOk();
    Sanctum::actingAs($this->editor);
    $this->postJson($path, ['expected_version' => 3, 'directory_resolutions' => ['entry' => $otherPerson]])
        ->assertUnprocessable()->assertJsonValidationErrors('directory_resolutions.office_term', 'messages');
    $this->postJson($path, [
        'expected_version' => 3, 'directory_resolutions' => ['entry' => $otherPerson, 'office_term' => null],
    ])->assertOk();
    $this->assertDatabaseCount('promise_officials', 2);
    $this->assertDatabaseCount('promise_office_terms', 2);
    expect($term->fresh()->official_id)->toBe($person->id);
});

it('retains multiple institutional roles for the same person and exposes them through paginated public profiles', function (): void {
    $id = submitOfficialRole(officialWithRole($this->institution));
    Sanctum::actingAs($this->editor);
    $personId = $this->postJson("/editorial/promise-contributions/$id/approve", ['expected_version' => 1])
        ->assertOk()->json('data.resolved_directory.entry');
    $nextInstitution = PromiseInstitution::query()->create([
        'name' => 'Another fictional service', 'language' => 'en', 'approved_review_id' => $this->institution->approved_review_id,
    ]);
    Sanctum::actingAs($this->member);
    $input = officialWithRole($nextInstitution);
    $input['office_term']['role'] = 'Fictional adviser';
    $input['office_term']['starts_on'] = '2029-01-01';
    $second = submitOfficialRole($input);
    Sanctum::actingAs($this->editor);
    $this->postJson("/editorial/promise-contributions/$second/approve", [
        'expected_version' => 1, 'directory_resolutions' => ['entry' => $personId],
    ])->assertOk();
    auth()->forgetGuards();
    $this->getJson("/promises/officials/$personId?per_page=1")->assertOk()
        ->assertJsonPath('data.total', 2)->assertJsonPath('data.last_page', 2)
        ->assertJsonPath('data.office_terms.0.institution.id', $nextInstitution->uuid);
    $this->getJson("/promises/officials/$personId?per_page=1&page=2")->assertOk()
        ->assertJsonPath('data.office_terms.0.institution.id', $this->institution->uuid);
    $this->assertDatabaseCount('promise_officials', 1);
});
