<?php

declare(strict_types=1);

namespace Database\Seeders;

use LogicException;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use App\Enums\Promises\ReviewOutcome;
use App\Enums\Promises\ContributionKind;
use App\Models\Promises\PromiseRevision;
use App\Models\Promises\PromiseContribution;
use App\Models\Promises\PromiseClassification;
use App\Services\Promises\PromiseEditorialService;
use App\Services\Promises\PromiseContributionService;

/** Explicit, additive local fixtures. Never called by DatabaseSeeder or production deployments. */
final class PromiseReviewSeeder extends Seeder
{
    public const string MEMBER_EMAIL = 'promises-review-member@example.test';
    public const string EDITOR_EMAIL = 'promises-review-editor@example.test';

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new LogicException('Promise review fixtures are restricted to local and testing environments.');
        }

        DB::transaction(function (): void {
            $member = $this->actor(self::MEMBER_EMAIL, 'Fictional Contributor', 'citizen');
            $editor = $this->actor(self::EDITOR_EMAIL, 'Fictional Editor', 'admin');
            $service = resolve(PromiseContributionService::class);
            $month = now('Asia/Damascus')->startOfMonth();
            $key = $month->format('Y-m');
            $previous = $month->copy()->subMonth()->format('Y-m');
            $next = $month->copy()->addMonth()->format('Y-m');

            $institution = $this->directory($member, $editor, [
                'type' => 'institution', 'name' => 'Fictional Review Library Service', 'language' => 'en',
                'name_translations' => ['ar' => 'خدمة المكتبات التجريبية الخيالية', 'ku' => 'Xizmeta pirtûkxaneyên xeyalî'],
            ]);
            $person = $this->directory($member, $editor, [
                'type' => 'official', 'name' => 'Fictional Salma Example', 'language' => 'en',
                'name_translations' => ['ar' => 'سلمى المثال — شخصية خيالية', 'ku' => 'Selma Mînak — kesayetiya xeyalî'],
                'office_term' => ['institution_id' => $institution['entry'], 'role' => 'Fictional library director', 'language' => 'en', 'starts_on' => $key.'-01'],
            ]);
            foreach (['draft' => 'Personne fictive — brouillon', 'changes_requested' => 'مسؤول خيالي — يحتاج إلى تعديل'] as $state => $name) {
                $exists = PromiseContribution::where('submitted_by', $member->id)->whereHas('latestRevision', fn ($query) => $query->where('payload->name', $name))->exists();
                if ($exists) {
                    continue;
                }
                $private = $service->createDirectoryProposal($member, [
                    'type' => 'official', 'name' => $name, 'language' => $state === 'draft' ? 'fr' : 'ar',
                    'office_term' => ['institution_id' => $institution['entry'], 'role' => 'Fictional position to clarify', 'language' => 'en'],
                ]);
                if ($state === 'changes_requested') {
                    $service->submit($member, $private->uuid, 1);
                    resolve(PromiseEditorialService::class)->decide($editor, $private->uuid, 1, ReviewOutcome::RequestChanges, 'Please clarify the fictional position title before resubmitting.', []);
                }
            }
            $subject = PromiseClassification::firstOrCreate(['kind' => 'subject', 'code' => 'fictional-review-libraries'], ['labels' => ['en' => 'Fictional libraries', 'ar' => 'مكتبات خيالية', 'ku' => 'Pirtûkxaneyên xeyalî']]);
            $area = PromiseClassification::firstOrCreate(['kind' => 'area', 'code' => 'fictional-review-town'], ['labels' => ['en' => 'Fictional town', 'ar' => 'بلدة خيالية', 'ku' => 'Bajaroka xeyalî']]);

            $scenarios = [
                'exact' => ['Reopen the fictional reading room', ['type' => 'exact', 'value' => $key.'-09']],
                'range' => ['Repair the fictional library entrance', ['type' => 'range', 'value' => ['from' => $key.'-08', 'to' => $key.'-12']]],
                'month' => ['Publish the fictional library budget', ['type' => 'month', 'value' => $key]],
                'relative' => ['Deliver the fictional mobile library', ['type' => 'relative', 'value' => ['amount' => 14, 'unit' => 'day', 'anchor_on' => $key.'-13'], 'source_text' => 'Within two weeks of the fictional budget approval', 'source_language' => 'en']],
                'past' => ['Replace the fictional archive shelves', ['type' => 'exact', 'value' => $previous.'-15']],
                'undated' => ['Publish the fictional centre timetable', ['type' => 'none']],
                'extended' => ['Extend the fictional neighbourhood library', ['type' => 'month', 'value' => $previous]],
                'assessment' => ['Open the fictional children reading corner', ['type' => 'exact', 'value' => $key.'-25']],
                'update' => ['Launch the fictional travelling book service', ['type' => 'exact', 'value' => $next.'-12']],
            ];
            foreach ($scenarios as $slug => [$title, $deadline]) {
                $title = '[Fictional '.$key.'] '.$title;
                // Stable identity makes reruns additive and leaves edited fixtures and unrelated users alone.
                if (PromiseRevision::where('original_title', $title)->exists()) {
                    continue;
                }
                $draft = $service->create($member, ContributionKind::Promise, [
                    'original_title' => $title, 'original_text' => 'This is fictional local review data, not a real public commitment. '.$title.'.',
                    'original_language' => 'en', 'statement_on' => $previous.'-01', 'deadline' => $deadline,
                    'sources' => [$this->source($slug, $previous.'-01')],
                    'responsibles' => [['office_term_id' => $person['office_term']]],
                    'subject_ids' => [$subject->uuid], 'area_ids' => [$area->uuid],
                ]);
                $service->submit($member, $draft->uuid, 1);
                $published = $this->approve($editor, $draft);
                $promise = $published->latestRevision->decision->publishedPromiseRevision->promise;
                if ($slug === 'extended') {
                    $revision = $service->stageDeadlineRevision($editor, $promise->uuid, 1, [
                        'kind' => 'extension', 'deadline' => ['type' => 'month', 'value' => $key],
                        'source' => $this->source('extension', $key.'-01'), 'reason' => 'Fictional review extension.', 'announced_on' => $key.'-01',
                    ]);
                    $this->approve($editor, $revision);
                } elseif ($slug === 'assessment') {
                    $revision = $service->stageAssessment($editor, $promise->uuid, 1, [
                        'status' => 'in_progress', 'rationale' => 'Fictional review finding: preparations have started, but the promise is not yet fulfilled.',
                        'evidence_source_ids' => $promise->revisions()->firstOrFail()->sources()->pluck('uuid')->all(),
                    ]);
                    $this->approve($editor, $revision);
                } elseif ($slug === 'update') {
                    $update = $service->addTimelineUpdate($member, $promise->uuid, [
                        'body' => 'Fictional community update: the first demonstration vehicle has arrived.', 'original_language' => 'en',
                        'source' => $this->source('community-update', $key.'-05'),
                    ]);
                    $this->approve($editor, $update);
                }
            }
        });
    }

    private function actor(string $email, string $name, string $role): User
    {
        $user = User::where('email', $email)->first();
        if ($user === null) {
            $user = User::factory()->create(['email' => $email, 'name' => $name, 'surname' => 'Local Fixture', 'password' => DemoDataSeeder::PASSWORD, 'verified_at' => now()]);
            $user->assignRole($role);
        }
        return $user;
    }

    /** @param array<string, mixed> $payload
     * @return array<string, string>
     */
    private function directory(User $member, User $editor, array $payload): array
    {
        $draft = PromiseContribution::where('submitted_by', $member->id)->whereHas('latestRevision', fn ($query) => $query->where('payload->name', $payload['name']))->first();
        if ($draft === null) {
            $service = resolve(PromiseContributionService::class);
            $draft = $service->createDirectoryProposal($member, $payload);
            $service->submit($member, $draft->uuid, 1);
            $draft = $this->approve($editor, $draft);
        }
        return $draft->latestRevision->decision->directoryMap->getAttribute('resolved_uuids');
    }

    private function approve(User $editor, PromiseContribution $draft): PromiseContribution
    {
        return resolve(PromiseEditorialService::class)->decide($editor, $draft->uuid, 1, ReviewOutcome::Approve, 'Fictional local review fixture.', []);
    }

    /** @return array{url: string, publisher: string, source_language: string, published_on: string} */
    private function source(string $slug, string $date): array
    {
        return ['url' => 'https://example.org/fictional-promises/'.$slug, 'publisher' => 'Fictional local review archive', 'source_language' => 'en', 'published_on' => $date];
    }
}
