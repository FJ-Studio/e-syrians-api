<?php

declare(strict_types=1);

namespace App\Services\Promises;

use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use App\Models\Promises\Promise;
use App\Enums\Promises\DeadlineType;
use Illuminate\Support\Facades\Date;
use App\Enums\Promises\DeadlineState;
use App\Enums\Promises\SummaryStatus;
use App\Models\Promises\PromiseSource;
use App\Models\Promises\PromiseUpdate;
use App\Models\Promises\PromiseSummary;
use App\Enums\Promises\AssessmentStatus;
use App\Models\Promises\PromiseRevision;
use App\Models\Promises\PromiseOfficeTerm;
use App\Models\Promises\PromiseContribution;
use App\Models\Promises\NamedDirectoryRecord;
use App\Models\Promises\PromisePublicVersion;
use App\Models\Promises\ApprovedPromiseRecord;
use App\Models\Promises\PromiseClassification;
use App\Models\Promises\PromiseResponsibility;
use App\Models\Promises\PromiseUpdateRevision;
use App\Models\Promises\PromiseFormalAssessment;
use App\Models\Promises\PromiseFormalAssessmentEvidence;

final class PromisePublicProjection
{
    public const string PUBLIC_ACTOR_COLUMNS = 'id,uuid,name,surname';

    /** @return array<string, mixed> */
    public static function card(PromisePublicVersion $head, string $today, string $locale): array
    {
        $revision = $head->revision;
        $assessment = $head->getAttribute('latest_assessment_status') ?? AssessmentStatus::NotAssessed->value;

        return [
            'id' => $head->promise->uuid,
            'version' => $head->getAttribute('version'),
            'published_at' => Date::parse($head->getAttribute('first_published_at'))->toISOString(),
            'updated_at' => $head->getAttribute('published_at')->toISOString(),
            'statement_on' => $revision->getAttribute('statement_on')?->toDateString(),
            'original' => [
                'language' => $revision->getAttribute('original_language'),
                'title' => $revision->getAttribute('original_title'),
                'excerpt' => Str::limit($revision->getAttribute('original_text'), 280),
            ],
            'deadline' => self::deadline($revision),
            'deadline_state' => ($revision->deadlinePeriod()?->stateOn($today, $assessment) ?? DeadlineState::Undated)->value,
            'assessment_status' => $assessment,
            'update_count' => (int) $head->getAttribute('timeline_count'),
            'responsibilities' => $revision->responsibilities->map(static fn (PromiseResponsibility $row): array => self::responsibility($row, $locale))->all(),
        ];
    }

    /** @return array<string, mixed> */
    public static function detail(
        PromisePublicVersion $head,
        PromiseRevision $first,
        ?PromiseFormalAssessment $assessment,
        ?PromiseSummary $summary,
        SummaryStatus $fallbackState,
        string $locale,
        string $today,
    ): array {
        $revision = $head->revision;

        return [
            ...Arr::except(self::card($head, $today, $locale), ['deadline']),
            'original' => [
                ...self::original($revision),
                'detected_language' => $head->summaryRefreshRequest?->getAttribute('detected_language'),
            ],
            'deadlines' => ['original' => self::deadline($first), 'current' => self::deadline($revision)],
            'classifications' => $revision->classifications->map(
                static fn (PromiseClassification $classification): array => self::classification($classification, $locale),
            )->all(),
            'sources' => $revision->sources->map(self::source(...))->all(),
            'assessment' => self::assessment($assessment, $locale),
            'attribution' => self::attribution($revision, $head->promise, $locale),
            'current_summary' => self::summary($head, $summary, $fallbackState, $locale),
        ];
    }

    /** @return array<string, mixed> */
    public static function timeline(PromiseUpdateRevision $revision, string $locale): array
    {
        $source = $revision->getAttribute('source');

        return [
            'id' => $revision->timelineUpdate->uuid,
            'version' => $revision->getAttribute('version'),
            'body' => $revision->getAttribute('body'),
            'original_language' => $revision->getAttribute('original_language'),
            'published_at' => $revision->getAttribute('published_at')->toISOString(),
            'source' => $source === null ? null : Arr::only($source, [
                'url', 'publisher', 'source_language', 'excerpt', 'video_offset_seconds', 'published_on', 'captured_at',
            ]),
            'attribution' => self::attribution($revision, $revision->timelineUpdate, $locale),
        ];
    }

    /** @return array<string, mixed> */
    public static function history(PromisePublicVersion $version, string $locale): array
    {
        $revision = $version->revision;
        $change = $revision->deadlineChange;
        $publishedAt = $version->getAttribute('published_at')->toISOString();
        $assessment = $version->formalAssessment;

        return [
            'version' => $version->getAttribute('version'),
            'event' => $version->getAttribute('event')->value,
            'published_at' => $publishedAt,
            'original' => self::original($revision),
            'deadline' => self::deadline($revision),
            'deadline_change' => $change === null || $assessment !== null ? null : [
                'kind' => $change->getAttribute('kind')->value,
                'announced_on' => $change->getAttribute('announced_on')?->toDateString(),
                'based_on_version' => $change->basePublicVersion->getAttribute('version'),
                'evidence' => $change->evidence === null ? null : self::source($change->evidence),
            ],
            'assessment' => $assessment === null ? null : self::assessment($assessment, $locale),
            'attribution' => $assessment === null
                ? self::reviewAttribution($revision, $locale)
                : self::reviewAttribution($assessment, $locale),
        ];
    }

    /** @return array<string, mixed> */
    public static function directory(NamedDirectoryRecord $entry, string $locale): array
    {
        $name = $entry->getAttribute('name');
        $language = $entry->getAttribute('language');
        $translated = $entry->translations()[$locale] ?? null;

        return [
            'id' => $entry->getAttribute('uuid'),
            'name' => $translated ?? $name,
            'language' => $translated === null ? $language : $locale,
            'original_name' => $name,
            'original_language' => $language,
        ];
    }

    /** @return array<string, mixed> */
    public static function reviewAttribution(ApprovedPromiseRecord $record, string $locale): array
    {
        return self::attribution($record, $record->approvedReview->revision->contribution, $locale);
    }

    /** @return array<string, mixed> */
    public static function officeTerm(PromiseOfficeTerm $term, string $locale): array
    {
        return [
            'id' => $term->uuid,
            ...$term->only(['role', 'language']),
            'starts_on' => $term->getAttribute('starts_on')?->toDateString(),
            'ends_on' => $term->getAttribute('ends_on')?->toDateString(),
            'official' => self::directory($term->official, $locale),
            'institution' => self::directory($term->institution, $locale),
        ];
    }

    /** @return array<string, mixed> */
    public static function classification(PromiseClassification $entry, string $locale): array
    {
        $labels = $entry->getAttribute('labels');
        foreach (array_unique([$locale, ...self::locales()]) as $language) {
            if (isset($labels[$language])) {
                return [
                    'id' => $entry->uuid,
                    'code' => $entry->getAttribute('code'),
                    'kind' => $entry->getAttribute('kind')->value,
                    'label' => $labels[$language],
                    'label_language' => $language,
                ];
            }
        }

        return [
            'id' => $entry->uuid,
            'code' => $entry->getAttribute('code'),
            'kind' => $entry->getAttribute('kind')->value,
            'label' => $entry->getAttribute('code'),
            'label_language' => null,
        ];
    }

    /** @return non-empty-list<string> */
    public static function locales(): array
    {
        $fallback = config('app.fallback_locale');
        $supported = NamedDirectoryRecord::NAME_LOCALES;

        return in_array($fallback, $supported, true)
            ? [$fallback, ...array_diff($supported, [$fallback])]
            : $supported;
    }

    /** @return array<string, mixed> */
    public static function deadline(PromiseRevision $revision): array
    {
        $deadline = $revision->getAttribute('deadline_details') ?? [];
        $value = $deadline['value'] ?? null;
        $type = $revision->getAttribute('deadline_type');
        $period = $revision->deadlinePeriod();

        return [
            'type' => $type->value,
            'value' => match ($type) {
                DeadlineType::None => null,
                DeadlineType::Range => is_array($value) ? Arr::only($value, ['from', 'to']) : null,
                DeadlineType::Relative => is_array($value) ? Arr::only($value, ['amount', 'unit', 'anchor_on']) : null,
                default => is_string($value) ? $value : null,
            },
            'source_text' => $deadline['source_text'] ?? null,
            'source_language' => $deadline['source_language'] ?? null,
            'period' => $period === null ? null : ['start_on' => $period->startOn, 'end_on' => $period->endOn],
        ];
    }

    /** @return array<string, mixed> */
    private static function original(PromiseRevision $revision): array
    {
        return [
            'language' => $revision->getAttribute('original_language'),
            'title' => $revision->getAttribute('original_title'),
            'text' => $revision->getAttribute('original_text'),
        ];
    }

    /** @return array<string, mixed> */
    private static function responsibility(PromiseResponsibility $row, string $locale): array
    {
        $snapshot = Arr::only($row->getAttribute('attribution_snapshot'), [
            'official_id', 'official_name', 'official_language',
            'institution_id', 'institution_name', 'institution_language',
            'office_term_id', 'role', 'role_language', 'starts_on', 'ends_on',
        ]);
        foreach (['official' => $row->official, 'institution' => $row->institution] as $kind => $entry) {
            $translated = $entry?->translations()[$locale] ?? null;
            if ($translated !== null) {
                $snapshot[$kind.'_name'] = $translated;
                $snapshot[$kind.'_language'] = $locale;
            }
        }

        return $snapshot;
    }

    /** @return array<string, mixed> */
    private static function source(PromiseSource|PromiseFormalAssessmentEvidence $source): array
    {
        return [
            'id' => $source->uuid,
            ...$source->only(['url', 'publisher', 'language', 'excerpt', 'video_offset_seconds']),
            'published_on' => $source->getAttribute('published_on')?->toDateString(),
            'captured_at' => $source->getAttribute('captured_at')->toISOString(),
        ];
    }

    /** @return array<string, mixed> */
    private static function assessment(?PromiseFormalAssessment $assessment, string $locale): array
    {
        if ($assessment === null) {
            return ['status' => AssessmentStatus::NotAssessed->value];
        }

        return [
            'status' => $assessment->getAttribute('status')->value,
            'rationale' => $assessment->getAttribute('rationale'),
            'assessed_at' => $assessment->getAttribute('assessed_at')->toISOString(),
            'assessor' => self::actor($assessment->assessor, $locale),
            'evidence' => $assessment->evidence->map(self::source(...))->all(),
        ];
    }

    /** @return array<string, mixed> */
    private static function attribution(
        ApprovedPromiseRecord $record,
        Promise|PromiseUpdate|PromiseContribution $owner,
        string $locale,
    ): array {
        $review = $record->approvedReview;
        $input = $review->revision;
        $isEdit = $input->getAttribute('version') > 1 || $input->getAttribute('edited_by') !== $owner->getAttribute('submitted_by');

        return [
            'contributor' => self::actor($owner->submitter, $locale),
            'editor' => $isEdit ? self::actor($input->editor, $locale) : null,
            'approver' => self::actor($review->reviewer, $locale),
            'submitted_at' => $input->getAttribute('submitted_at')?->toISOString(),
            'edited_at' => $isEdit ? $input->getAttribute('created_at')->toISOString() : null,
        ];
    }

    /** @return array<string, mixed> */
    private static function actor(?User $user, string $locale): array
    {
        return [
            'id' => $user?->uuid,
            'name' => $user === null ? __('api.deleted_user', [], $locale) : $user->name,
            'surname' => $user?->surname,
            'is_deleted' => $user === null,
        ];
    }

    /** @return array<string, mixed> */
    private static function summary(PromisePublicVersion $head, ?PromiseSummary $summary, SummaryStatus $fallbackState, string $locale): array
    {
        $basedOn = $summary?->publicVersion->getAttribute('version');
        $preview = $summary?->getAttribute('model_identifier') === MockPromiseSummaryProvider::MODEL_IDENTIFIER;
        $state = $summary === null ? $fallbackState : match (true) {
            $basedOn !== $head->getAttribute('version') => SummaryStatus::Stale,
            default => $summary->getAttribute('status'),
        };

        return [
            'language' => $locale,
            'text' => $summary?->getAttribute('text'),
            'is_ai_generated' => $summary !== null && ! $preview,
            'is_preview' => $preview,
            'state' => $state->value,
            'based_on_version' => $basedOn,
            'generated_at' => $summary?->getAttribute('generated_at')?->toISOString(),
            'coverage' => $summary?->getAttribute('updates_total') === null ? null : [
                'updates_total' => $summary->getAttribute('updates_total'),
                'updates_included' => $summary->getAttribute('updates_included'),
            ],
            'fallback' => $summary === null ? 'original' : null,
        ];
    }
}
