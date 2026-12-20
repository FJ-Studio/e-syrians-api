<?php

declare(strict_types=1);

namespace App\Services\Promises;

use Illuminate\Support\Arr;
use App\Enums\Promises\SummaryLocale;
use App\Models\Promises\PromiseSource;
use App\Models\Promises\PromisePublicVersion;
use App\Models\Promises\PromiseUpdateRevision;

/** Bounded input; provider code never receives models, account data or source URLs. */
final readonly class PromiseSummaryInput
{
    public const string POLICY_VERSION = 'promise-summary-v1';

    public const int UPDATE_LIMIT = 20;

    /** @param array<string, mixed> $content */
    private function __construct(
        public string $title,
        public array $content,
        public int $updatesTotal,
        public int $updatesIncluded,
    ) {
    }

    /** Called while the refresh transaction holds the parent promise lock. */
    public static function capture(PromisePublicVersion $head): ?self
    {
        $revision = $head->revision()->humanApproved()->first();
        if ($revision === null) {
            return null;
        }

        $public = $head->timeline()->humanApproved()->reorder();
        $total = $public->count();
        $updates = $public->latest('published_at')->orderByDesc('id')->limit(self::UPDATE_LIMIT)->get()
            ->reverse()->values()->map(static fn (PromiseUpdateRevision $update): array => [
                'published_in_version' => $update->getAttribute('visible_from_version'),
                'revision' => $update->getAttribute('version'),
                'language' => $update->getAttribute('original_language'),
                'text' => mb_substr($update->getAttribute('body'), 0, 1200),
            ])->all();
        $assessment = $head->assessmentAsOf()->humanApproved()->first();
        $title = $revision->getAttribute('original_title');
        $sources = $revision->sources()->oldest('id')->limit(5)->get()->map(static fn (PromiseSource $source): array => [
            'publisher' => $source->getAttribute('publisher'),
            'language' => $source->getAttribute('language'),
            'excerpt' => mb_substr($source->getAttribute('excerpt') ?? '', 0, 400),
        ])->all();

        return new self($title, [
            'public_version' => $head->getAttribute('version'),
            'promise' => [
                'revision' => $revision->getAttribute('version'),
                'title' => $title,
                'language' => $revision->getAttribute('original_language'),
                'text' => mb_substr($revision->getAttribute('original_text'), 0, 10000),
                'statement_on' => $revision->getAttribute('statement_on')?->toDateString(),
                'deadline' => [
                    ...Arr::except(PromisePublicProjection::deadline($revision), ['period']),
                    'period_end_on' => $revision->deadlinePeriod()?->endOn,
                ],
                'sources' => $sources,
            ],
            'assessment' => $assessment === null ? null : [
                'status' => $assessment->getAttribute('status')->value,
                'rationale' => mb_substr($assessment->getAttribute('rationale'), 0, 2000),
            ],
            'updates' => $updates,
            'updates_total' => $total,
        ], $total, count($updates));
    }

    public function fingerprint(SummaryLocale $locale): string
    {
        // The projection's fixed field/row order is part of the policy version.
        return hash('sha256', json_encode(
            [self::POLICY_VERSION, $locale->value, $this->content],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ));
    }
}
