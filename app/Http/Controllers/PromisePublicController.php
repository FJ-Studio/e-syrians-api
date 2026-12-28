<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Closure;
use App\Services\ApiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use App\Enums\Promises\DeadlineType;
use App\Enums\Promises\DeadlineState;
use App\Enums\Promises\SummaryStatus;
use App\Enums\Promises\AssessmentStatus;
use App\Enums\Promises\PublicationEvent;
use App\Models\Promises\PromiseOfficial;
use App\Models\Promises\PromiseRevision;
use App\Enums\Promises\ClassificationKind;
use App\Models\Promises\PromiseInstitution;
use App\Models\Promises\NamedDirectoryRecord;
use App\Models\Promises\PromisePublicVersion;
use App\Models\Promises\PromiseClassification;
use App\Models\Promises\PromiseUpdateRevision;
use App\Services\Promises\PromisePublicQueries;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Services\Promises\PromiseDeadlinePeriod;
use App\Http\Requests\Promises\BrowsePromisesRequest;
use App\Services\Promises\PromisePublicProjection as Projection;

final class PromisePublicController extends Controller
{
    private const array REVIEW_ACTORS = [
        'approvedReview.reviewer:'.Projection::PUBLIC_ACTOR_COLUMNS,
        'approvedReview.revision.editor:'.Projection::PUBLIC_ACTOR_COLUMNS,
        'approvedReview.revision.contribution.submitter:'.Projection::PUBLIC_ACTOR_COLUMNS,
    ];

    public function __construct(private readonly PromisePublicQueries $queries)
    {
    }

    public function index(BrowsePromisesRequest $request): JsonResponse
    {
        return $this->browse($request, calendar: false);
    }

    public function calendar(BrowsePromisesRequest $request): JsonResponse
    {
        return $this->browse($request, calendar: true);
    }

    private function browse(BrowsePromisesRequest $request, bool $calendar): JsonResponse
    {
        return $this->read($request, function (string $locale) use ($request, $calendar): array {
            $today = PromiseDeadlinePeriod::today();
            $filters = $request->validated();
            $records = $this->queries->listing($filters, $today, $calendar)->paginate($request->perPage(), page: $request->page());

            return [
                ...$this->page(
                    $records,
                    $calendar ? 'entries' : 'promises',
                    static fn (PromisePublicVersion $head): array => Projection::card($head, $today, $locale)
                ),
                'timezone' => PromiseDeadlinePeriod::TIMEZONE,
                'as_of_on' => $today,
                'window' => isset($filters['from'], $filters['to']) ? ['from' => $filters['from'], 'to' => $filters['to']] : null,
            ];
        });
    }

    public function show(BrowsePromisesRequest $request, string $uuid): JsonResponse
    {
        return $this->read($request, function (string $locale) use ($uuid): array {
            $today = PromiseDeadlinePeriod::today();
            $head = $this->queries->head($uuid);
            $head->load([
                'promise.submitter:'.Projection::PUBLIC_ACTOR_COLUMNS,
                'revision.responsibilities' => static fn ($parties) => $parties->withDirectoryNames(),
                'revision.sources',
                'revision.classifications',
                'summaryRefreshRequest:public_version_id,detected_language',
                ...array_map(static fn (string $relation): string => 'revision.'.$relation, self::REVIEW_ACTORS),
            ]);
            $first = $head->promise->publicVersions()->publiclyVisible()
                ->whereIn('promise_revision_id', PromiseRevision::query()->humanApproved()->select('id'))
                ->where('event', PublicationEvent::PromisePublished->value)->oldest('version')->firstOrFail();
            $assessment = $head->assessmentAsOf()->humanApproved()
                ->with('assessor:'.Projection::PUBLIC_ACTOR_COLUMNS, 'evidence')->first();
            $summary = $this->queries->summary($head, $locale);

            return [...Projection::detail(
                $head,
                $first->revision,
                $assessment,
                $summary,
                $summary === null ? $this->queries->summaryState($head, $locale) : SummaryStatus::Unavailable,
                $locale,
                $today,
            ), 'timezone' => PromiseDeadlinePeriod::TIMEZONE, 'as_of_on' => $today];
        });
    }

    public function updates(BrowsePromisesRequest $request, string $uuid): JsonResponse
    {
        return $this->read($request, function (string $locale) use ($request, $uuid): array {
            $head = $this->queries->head($uuid);
            $updates = $head->timeline()->humanApproved()->with([
                'timelineUpdate.submitter:'.Projection::PUBLIC_ACTOR_COLUMNS,
                ...self::REVIEW_ACTORS,
            ])->paginate($request->perPage(), page: $request->page());

            return $this->page($updates, 'updates', static fn (PromiseUpdateRevision $update): array => Projection::timeline($update, $locale));
        });
    }

    public function history(BrowsePromisesRequest $request, string $uuid): JsonResponse
    {
        return $this->read($request, function (string $locale) use ($request, $uuid): array {
            $head = $this->queries->head($uuid);
            $history = $this->queries->history($head)->with([
                'revision.deadlineChange.evidence',
                'revision.deadlineChange.basePublicVersion:id,version',
                'formalAssessment' => static fn ($assessment) => $assessment->humanApproved(),
                'formalAssessment.evidence',
                'formalAssessment.assessor:'.Projection::PUBLIC_ACTOR_COLUMNS,
                ...array_map(static fn (string $relation): string => 'revision.'.$relation, self::REVIEW_ACTORS),
                ...array_map(static fn (string $relation): string => 'formalAssessment.'.$relation, self::REVIEW_ACTORS),
            ])->paginate($request->perPage(), page: $request->page());

            return $this->page($history, 'history', static fn (PromisePublicVersion $version): array => Projection::history($version, $locale));
        });
    }

    public function officials(BrowsePromisesRequest $request): JsonResponse
    {
        return $this->directory($request, PromiseOfficial::class, 'officials');
    }

    public function official(BrowsePromisesRequest $request, string $uuid): JsonResponse
    {
        return $this->directoryEntry($request, PromiseOfficial::class, $uuid);
    }

    public function institutions(BrowsePromisesRequest $request): JsonResponse
    {
        return $this->directory($request, PromiseInstitution::class, 'institutions');
    }

    public function institution(BrowsePromisesRequest $request, string $uuid): JsonResponse
    {
        return $this->directoryEntry($request, PromiseInstitution::class, $uuid);
    }

    public function options(BrowsePromisesRequest $request): JsonResponse
    {
        return $this->read($request, function (string $locale) use ($request): array {
            $perPage = $request->perPage();
            $subjects = $this->queries->classifications(ClassificationKind::Subject)->paginate($perPage, page: $request->page('subject_page'));
            $areas = $this->queries->classifications(ClassificationKind::Area)->paginate($perPage, page: $request->page('area_page'));
            $label = static fn (PromiseClassification $item): array => Projection::classification($item, $locale);

            return [
                'assessments' => array_column(AssessmentStatus::cases(), 'value'),
                'deadline_types' => array_column(DeadlineType::cases(), 'value'),
                'deadline_states' => array_column(DeadlineState::cases(), 'value'),
                'calendar_max_window_days' => PromiseDeadlinePeriod::MAX_WINDOW_DAYS,
                'timezone' => PromiseDeadlinePeriod::TIMEZONE,
                'sorts' => ['newest', 'oldest'],
                'subjects' => $this->page($subjects, 'items', $label),
                'areas' => $this->page($areas, 'items', $label),
            ];
        });
    }

    /** @param class-string<PromiseOfficial|PromiseInstitution> $model */
    private function directory(BrowsePromisesRequest $request, string $model, string $key): JsonResponse
    {
        return $this->read($request, function (string $locale) use ($request, $model, $key): array {
            $query = $model::query()->humanApproved();
            $search = $request->validated('q');
            if (is_string($search)) {
                $query->matchingName(PromisePublicQueries::searchPattern($search));
            }
            $entries = $query->oldest('name')->orderBy('uuid')->paginate($request->perPage(), page: $request->page());

            return $this->page($entries, $key, static fn (NamedDirectoryRecord $entry): array => Projection::directory($entry, $locale));
        });
    }

    /** @param class-string<PromiseOfficial|PromiseInstitution> $model */
    private function directoryEntry(BrowsePromisesRequest $request, string $model, string $uuid): JsonResponse
    {
        return $this->read($request, function (string $locale) use ($request, $model, $uuid): array {
            $entry = $model::query()->humanApproved()->with(self::REVIEW_ACTORS)->where('uuid', strtolower($uuid))->first();
            abort_if($entry === null, 404);
            $terms = $entry->officeTerms()->humanApproved()
                ->whereIn('official_id', PromiseOfficial::query()->humanApproved()->select('id'))
                ->whereIn('institution_id', PromiseInstitution::query()->humanApproved()->select('id'))
                ->with('official:'.NamedDirectoryRecord::PUBLIC_COLUMNS, 'institution:'.NamedDirectoryRecord::PUBLIC_COLUMNS)
                ->latest('starts_on')->orderBy('uuid')->paginate($request->perPage(), page: $request->page());

            return [
                ...Projection::directory($entry, $locale),
                'attribution' => Projection::reviewAttribution($entry, $locale),
                ...$this->page($terms, 'office_terms', static fn ($term): array => Projection::officeTerm($term, $locale)),
            ];
        });
    }

    /**
     * @template TValue
     * @param LengthAwarePaginator<int, covariant TValue> $paginator
     * @param Closure(TValue): array<string, mixed> $project
     * @return array<string, mixed>
     */
    private function page(LengthAwarePaginator $paginator, string $key, Closure $project): array
    {
        return [
            $key => array_map($project, $paginator->items()),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }

    /** @param Closure(string): array<string, mixed> $project */
    private function read(BrowsePromisesRequest $request, Closure $project): JsonResponse
    {
        $locales = Projection::locales();
        $locale = $request->getPreferredLanguage($locales) ?? $locales[0];

        // Keep the head, related public records, and pagination counts on one read snapshot.
        return ApiService::success(DB::transaction(static fn (): array => $project($locale)))
            ->header('Cache-Control', 'private, no-store')
            ->header('Vary', 'Accept-Language')
            ->header('Content-Language', $locale);
    }
}
