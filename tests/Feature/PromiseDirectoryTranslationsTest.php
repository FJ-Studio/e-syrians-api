<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Sanctum\Sanctum;
use App\Models\Promises\PromiseOfficial;
use App\Models\Promises\PromiseInstitution;
use Tests\Support\PromiseFoundationFixture;
use App\Models\Promises\PromiseContribution;

it('requires approved names for all supported locales before publishing a new official and searches across them', function (): void {
    $member = User::factory()->create(['verified_at' => now()]);
    $admin = User::factory()->create()->assignRole('admin');
    Sanctum::actingAs($member);
    $input = ['type' => 'official', 'name' => 'Salma Example', 'language' => 'en-US'];
    $this->postJson('/promise-directory-submissions', [
        ...$input,
        'name_translations' => ['fr' => 'Salma Exemple'],
    ])->assertUnprocessable()->assertJsonValidationErrors('name_translations', 'messages');
    $this->postJson('/promise-directory-submissions', [
        ...$input,
        'name_translations' => ['ar' => '<strong>سلمى</strong>'],
    ])->assertUnprocessable()->assertJsonValidationErrors('name_translations.ar', 'messages');
    $uuid = $this->postJson('/promise-directory-submissions', [
        ...$input,
        'name_translations' => ['ar' => 'سلمى مثال'],
    ])->assertCreated()->assertJsonPath('data.payload.name_translations.ar', 'سلمى مثال')->json('data.id');
    $this->postJson("/promise-contributions/$uuid/submit", ['expected_version' => 1])->assertOk();
    $path = "/editorial/promise-contributions/$uuid/approve";
    $names = ['directory_names' => ['entry' => ['en' => 'Do not replace source', 'ku' => 'Selma Mînak']]];
    $this->postJson($path, ['expected_version' => 1, ...$names])->assertForbidden();
    $this->getJson('/promises/officials')->assertOk()->assertJsonPath('data.total', 0);

    Sanctum::actingAs($admin);
    $this->postJson($path, ['expected_version' => 1])->assertUnprocessable()
        ->assertJsonValidationErrors('directory_names.entry.ku', 'messages');
    $this->assertDatabaseCount('promise_review_decisions', 0);
    $this->assertDatabaseCount('promise_officials', 0);

    $id = $this->postJson($path, ['expected_version' => 1, ...$names])->assertOk()->json('data.resolved_directory.entry');
    $official = PromiseOfficial::query()->sole();
    expect($official->getAttribute('names_review_id'))->toBe((int) $official->getAttribute('approved_review_id'))
        ->and($official->translations())->toBe(['ar' => 'سلمى مثال', 'ku' => 'Selma Mînak']);
    auth()->forgetGuards();

    $this->getJson("/promises/officials/$id", ['Accept-Language' => 'ku-TR'])->assertOk()
        ->assertHeader('Content-Language', 'ku')
        ->assertJsonPath('data.name', 'Selma Mînak')
        ->assertJsonPath('data.language', 'ku')
        ->assertJsonPath('data.original_name', 'Salma Example')
        ->assertJsonPath('data.original_language', 'en-US')
        ->assertJsonMissingPath('data.names_review_id');
    $this->getJson('/promises/officials?q='.rawurlencode('سلمى'), ['Accept-Language' => 'en'])->assertOk()
        ->assertJsonPath('data.total', 1)->assertJsonPath('data.officials.0.name', 'Salma Example');
    $this->getJson('/promises/officials?q='.rawurlencode('Mînak'), ['Accept-Language' => 'ar'])->assertOk()
        ->assertJsonPath('data.total', 1)->assertJsonPath('data.officials.0.name', 'سلمى مثال');
    $this->getJson('/promises/officials?q=example', ['Accept-Language' => 'ku'])->assertOk()
        ->assertJsonPath('data.total', 1)->assertJsonPath('data.officials.0.name', 'Selma Mînak');
    $this->getJson('/promises/officials?q=%25')->assertOk()->assertJsonPath('data.total', 0);
    $this->getJson('/promises/officials?q=_')->assertOk()->assertJsonPath('data.total', 0);
});

it('adds reviewed names to an existing institution without changing the original or the referenced promise version', function (): void {
    $member = User::factory()->create(['verified_at' => now()]);
    $admin = User::factory()->create()->assignRole('admin');
    $head = PromiseFoundationFixture::published($member, $admin);
    $institution = PromiseInstitution::query()->sole();
    $source = $institution->getAttribute('name');
    $originalReview = $institution->getAttribute('approved_review_id');
    $institutionPath = '/promises/institutions/'.$institution->uuid;
    $promisePath = '/promises/'.$head->promise->uuid;
    $headers = ['Accept-Language' => 'ku'];
    $names = ['ar' => 'مؤسسة المثال', 'ku' => 'Saziya mînakê'];

    $this->getJson($institutionPath, $headers)->assertOk()
        ->assertJsonPath('data.name', $source)->assertJsonPath('data.language', 'en');
    $this->getJson($promisePath, $headers)->assertOk()->assertJsonPath('data.responsibilities.0.institution_name', $source);

    Sanctum::actingAs($member);
    $submission = $this->postJson('/promise-directory-submissions', [
        'type' => 'institution', 'name' => 'Member’s proposed spelling', 'language' => 'en',
        'name_translations' => ['ar' => 'اسم مقترح'],
    ])->assertCreated()->json('data.id');
    $this->postJson("/promise-contributions/$submission/submit", ['expected_version' => 1])->assertOk();
    Sanctum::actingAs($admin);
    $path = "/editorial/promise-contributions/$submission";
    $this->postJson("$path/request-changes", [
        'expected_version' => 1, 'reason' => 'Compare with the original source.',
        'directory_names' => ['entry' => $names],
    ])->assertUnprocessable();
    $this->postJson("$path/approve", [
        'expected_version' => 1, 'directory_resolutions' => ['entry' => $institution->uuid],
        'directory_names' => ['entry' => $names],
    ])->assertOk()->assertJsonPath('data.resolved_directory.entry', $institution->uuid);

    $institution->refresh();
    $review = PromiseContribution::query()->where('uuid', $submission)->firstOrFail()->latestRevision->decision;
    expect($institution->getAttribute('approved_review_id'))->toBe($originalReview)
        ->and($institution->getAttribute('names_review_id'))->toBe($review->id)
        ->and($review->directoryMap->getAttribute('approved_names'))->toBe(['entry' => $names])
        ->and($head->revision->responsibilities()->sole()->getAttribute('attribution_snapshot')['institution_name'])->toBe($source);
    $this->assertDatabaseCount('promise_institutions', 1);
    $this->assertDatabaseCount('promise_public_versions', 1);
    auth()->forgetGuards();

    $this->getJson($institutionPath, $headers)->assertOk()
        ->assertJsonPath('data.name', $names['ku'])->assertJsonPath('data.original_name', $source);
    $this->getJson('/promises/institutions?q='.rawurlencode($names['ku']), ['Accept-Language' => 'ar'])->assertOk()
        ->assertJsonPath('data.total', 1)->assertJsonPath('data.institutions.0.name', $names['ar']);
    $this->getJson($promisePath, $headers)->assertOk()->assertJsonPath('data.version', 1)
        ->assertJsonPath('data.responsibilities.0.institution_name', $names['ku'])
        ->assertJsonPath('data.responsibilities.0.institution_language', 'ku');
    $this->getJson('/promises', $headers)->assertOk()
        ->assertJsonPath('data.promises.0.responsibilities.0.institution_name', $names['ku']);
});
