<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\ApiService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Enums\Promises\ContributionKind;
use Illuminate\Database\Eloquent\Builder;
use App\Enums\Promises\ContributionStatus;
use App\Models\Promises\PromiseContribution;
use Illuminate\Validation\ValidationException;
use App\Contracts\PromiseEditorialServiceContract;
use App\Services\Promises\PromisePublicProjection;
use App\Http\Resources\PromiseContributionResource;
use App\Contracts\PromiseContributionServiceContract;
use App\Http\Requests\Promises\StageAssessmentRequest;
use App\Http\Requests\Promises\ListContributionsRequest;
use App\Http\Requests\Promises\WriteContributionRequest;
use App\Http\Requests\Promises\DecideContributionRequest;
use App\Http\Requests\Promises\StageDeadlineRevisionRequest;

final class PromiseContributionController extends Controller
{
    public function __construct(private readonly PromiseContributionServiceContract $contributions)
    {
    }

    public function store(WriteContributionRequest $request): JsonResponse
    {
        $item = $this->contributions->create($this->actor($request), ContributionKind::Promise, $request->contentFields());

        return $this->detail($item, 201);
    }

    public function storeDirectoryProposal(WriteContributionRequest $request): JsonResponse
    {
        $item = $this->contributions->createDirectoryProposal($this->actor($request), $request->contentFields());

        return $this->detail($item, 201);
    }

    public function storeTimelineUpdate(WriteContributionRequest $request, string $uuid): JsonResponse
    {
        $item = $this->contributions->addTimelineUpdate($this->actor($request), $uuid, $request->contentFields());

        return $this->detail($item, 201);
    }

    public function stageDeadlineRevision(StageDeadlineRevisionRequest $request, string $uuid): JsonResponse
    {
        $payload = $request->validationData();
        unset($payload['recaptcha_token'], $payload['expected_public_version']);
        $item = $this->contributions->stageDeadlineRevision(
            $this->actor($request),
            $uuid,
            (int) $request->validated('expected_public_version'),
            $payload,
        );

        return $this->detail($item, 201);
    }

    public function stageAssessment(StageAssessmentRequest $request, string $uuid): JsonResponse
    {
        $payload = $request->validationData();
        unset($payload['recaptcha_token'], $payload['expected_public_version']);
        $item = $this->contributions->stageAssessment(
            $this->actor($request),
            $uuid,
            (int) $request->validated('expected_public_version'),
            $payload,
        );

        return $this->detail($item, 201);
    }

    public function mine(ListContributionsRequest $request): JsonResponse
    {
        return $this->index($request, $this->owned($this->actor($request)));
    }

    public function queue(ListContributionsRequest $request): JsonResponse
    {
        return $this->index($request, PromiseContribution::query(), ContributionStatus::PendingReview->value);
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        $actor = $this->actor($request);
        $query = $actor->hasRole('admin') ? PromiseContribution::query() : $this->owned($actor);

        return $this->showFrom($query, $uuid);
    }

    public function showForReview(string $uuid): JsonResponse
    {
        return $this->showFrom(PromiseContribution::query(), $uuid);
    }

    public function showWorkingPromise(Request $request, string $uuid): JsonResponse
    {
        return $this->showFrom($this->owned($this->actor($request))->where('kind', ContributionKind::Promise->value), $uuid);
    }

    public function edit(WriteContributionRequest $request, string $uuid): JsonResponse
    {
        return $this->editContribution($request, $uuid, editorial: false);
    }

    public function editWorkingPromise(WriteContributionRequest $request, string $uuid): JsonResponse
    {
        return $this->editContribution($request, $uuid, editorial: true);
    }

    public function submit(WriteContributionRequest $request, string $uuid): JsonResponse
    {
        if ($request->contentFields() !== []) {
            throw ValidationException::withMessages(['payload' => 'Only expected_version is accepted when submitting a draft.']);
        }

        $item = $this->contributions->submit($this->actor($request), $uuid, $request->expectedVersion());

        return $this->detail($item);
    }

    public function decide(DecideContributionRequest $request, PromiseEditorialServiceContract $editorial, string $uuid): JsonResponse
    {
        $item = $editorial->decide(
            $this->actor($request),
            $uuid,
            (int) $request->validated('expected_version'),
            $request->outcome(),
            $request->validated('reason'),
            $request->validated('directory_resolutions', []),
            $request->validated('directory_names', []),
        );

        return $this->detail($item);
    }

    /** @return Builder<PromiseContribution> */
    private function owned(User $actor): Builder
    {
        return PromiseContribution::query()->where('submitted_by', $actor->getKey());
    }

    /** @param Builder<PromiseContribution> $query */
    private function index(ListContributionsRequest $request, Builder $query, ?string $defaultState = null): JsonResponse
    {
        $state = $request->validated('state', $defaultState);
        $kind = $request->validated('kind');
        $page = $query
            ->when($state !== null, fn (Builder $query) => $query->where('status', $state))
            ->when($kind !== null, fn (Builder $query) => $query->where('kind', $kind))
            ->with([
                'submitter', 'promise', 'updateTarget',
                'latestRevision' => fn ($revision) => $revision->select(array_map(
                    fn (string $column): string => 'promise_contribution_revisions.'.$column,
                    ['id', 'contribution_id', 'version', 'submitted_at', 'updated_at'],
                )),
            ])
            ->latest('created_at')->orderByDesc('id')
            ->paginate((int) $request->validated('per_page', 25), page: (int) $request->validated('page', 1));

        return ApiService::success([
            'contributions' => $page->getCollection()->map(fn (PromiseContribution $item) => new PromiseContributionResource($item, detail: false)),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ]);
    }

    /** @param Builder<PromiseContribution> $query */
    private function showFrom(Builder $query, string $uuid): JsonResponse
    {
        $item = $query->where('uuid', $uuid)
            ->with([
                'submitter', 'promise', 'updateTarget', 'latestRevision.editor',
                'latestRevision.decision.publishedPromiseRevision.promise',
                'latestRevision.decision.publishedUpdateRevision.timelineUpdate',
                'latestRevision.decision.directoryMap',
            ])
            ->first();
        abort_if($item === null, 404);

        return $this->detail($item);
    }

    private function editContribution(WriteContributionRequest $request, string $uuid, bool $editorial): JsonResponse
    {
        $item = $this->contributions->edit($this->actor($request), $uuid, $request->expectedVersion(), $request->contentFields(), $editorial);

        return $this->detail($item);
    }

    private function detail(PromiseContribution $item, int $status = 200): JsonResponse
    {
        $locales = PromisePublicProjection::locales();
        $locale = request()->getPreferredLanguage($locales) ?? $locales[0];

        return ApiService::success(new PromiseContributionResource($item), status: $status)
            ->header('Vary', 'Accept-Language')
            ->header('Content-Language', $locale);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
