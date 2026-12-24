<?php

declare(strict_types=1);

namespace App\Services\Promises;

use Closure;
use Illuminate\Validation\Rule;
use App\Enums\Promises\DeadlineType;
use App\Enums\Promises\AssessmentStatus;
use App\Enums\Promises\ContributionKind;
use Illuminate\Support\Facades\Validator;
use App\Enums\Promises\ClassificationKind;
use App\Enums\Promises\DeadlineChangeKind;
use App\Models\Promises\PromiseOfficeTerm;
use App\Models\Promises\PromiseInstitution;
use App\Models\Promises\NamedDirectoryRecord;
use Illuminate\Validation\ValidationException;

final class ContributionPayload
{
    // Language, optional script/region/variants/extensions and optional private use.
    // This checks tag syntax, not a fixed list of application locales.
    private const LANGUAGE = 'regex:/\A(?:(?:[a-z]{2,3}(?:-[a-z]{3}){0,3}|[a-z]{4,8})(?:-[a-z]{4})?'
        .'(?:-(?:[a-z]{2}|[0-9]{3}))?(?:-(?:[a-z0-9]{5,8}|[0-9][a-z0-9]{3}))*'
        .'(?:-[a-wy-z0-9](?:-[a-z0-9]{2,8})+)*(?:-x(?:-[a-z0-9]{1,8})+)?|x(?:-[a-z0-9]{1,8})+)\z/i';

    private const MAX_LIST_ITEMS = 20;

    /** @var array<string, string> */
    private const DIRECTORY = [
        'official' => 'promise_officials',
        'institution' => 'promise_institutions',
        'office_term' => 'promise_office_terms',
    ];

    /** @param array<string, mixed> $data */
    public function directoryKind(array $data): ContributionKind
    {
        return ContributionKind::from(Validator::make($data, [
            'type' => ['required', 'string', Rule::in(array_keys(self::DIRECTORY))],
        ])->validate()['type']);
    }

    /**
     * Validate the entire next revision, not just changed fields. In particular, a
     * PATCH that replaces the directory bundle must not leave dangling references.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function validate(ContributionKind $kind, array $data, bool $complete): array
    {
        $bounded = match ($kind) {
            ContributionKind::Promise => ['sources', 'responsibles', 'directory_proposals', 'subject_ids', 'area_ids'],
            ContributionKind::Assessment => ['evidence_source_ids', 'new_sources'],
            default => [],
        };
        if ($bounded !== []) {
            // Laravel expands wildcard rules before validating a parent's max
            // count, so cap arrays before constructing the nested validator.
            foreach ($bounded as $field) {
                if (is_array($data[$field] ?? null) && count($data[$field]) > self::MAX_LIST_ITEMS) {
                    $this->invalid($field, 'This list accepts at most '.self::MAX_LIST_ITEMS.' entries.');
                }
            }
        }

        $rules = match ($kind) {
            ContributionKind::Promise => $this->promiseRules($complete),
            ContributionKind::TimelineUpdate => [
                'body' => $this->text(10, 4000),
                'original_language' => ['required', 'string', 'max:63', self::LANGUAGE],
                'source' => ['sometimes', 'nullable', 'array'],
            ],
            ContributionKind::DeadlineRevision => [
                'base_public_version' => ['required', 'integer', 'min:1', 'max:4294967295'],
                'kind' => ['required', Rule::enum(DeadlineChangeKind::class)],
                'reason' => $this->text(1, 2000),
                'announced_on' => ['required_if:payload.kind,extension', 'nullable', 'date_format:Y-m-d'],
                ...$this->deadlineRules('required'),
                'source' => ['required', 'array'],
            ],
            ContributionKind::Assessment => [
                'base_public_version' => ['required', 'integer', 'min:1', 'max:4294967295'],
                'status' => ['required', Rule::enum(AssessmentStatus::class)->except(AssessmentStatus::NotAssessed)],
                'rationale' => $this->text(1, 2000),
                'evidence_source_ids' => ['sometimes', 'array', 'list'],
                'evidence_source_ids.*' => ['required', 'uuid', 'distinct:ignore_case'],
                'new_sources' => ['sometimes', 'array', 'list'],
                'new_sources.*' => ['required', $this->objectRule($this->sourceRules())],
                ...$this->nested('new_sources.*', $this->sourceRules()),
            ],
            default => $this->directoryRules($kind, bundled: false),
        };

        // "present" allows an empty promise draft. The array allowlist rejects unknown
        // keys even when they are null; validated() alone silently ignores some keys.
        $validator = Validator::make(['payload' => $data], [
            'payload' => ['present', $this->objectRule($rules)],
            ...$this->nested('payload', $rules),
        ]);

        if ($validator->fails()) {
            $errors = [];
            foreach ($validator->errors()->messages() as $key => $messages) {
                $errors[str_replace('payload.', '', $key)] = array_map(
                    fn (string $message): string => str_replace('payload.', '', $message),
                    $messages,
                );
            }

            throw ValidationException::withMessages($errors);
        }

        if ($kind === ContributionKind::Promise) {
            if (isset($data['deadline'])) {
                $this->validateDeadline($data['deadline']);
            }

            $proposals = [];
            foreach ($data['directory_proposals'] ?? [] as $i => $entry) {
                $entryKind = $this->directoryKind($entry);
                $this->validateNested($entry, $this->directoryRules($entryKind, bundled: true), "directory_proposals.$i");
                if (isset($proposals[$entry['ref']])) {
                    $this->invalid("directory_proposals.$i.ref", 'Proposal references must be unique within the bundle.');
                }
                $proposals[$entry['ref']] = $entry;
            }

            foreach ($data['directory_proposals'] ?? [] as $i => $entry) {
                if ($entry['type'] === ContributionKind::OfficeTerm->value) {
                    $this->validateOfficeTerm($entry, $proposals, "directory_proposals.$i.");
                }
            }

            foreach ($data['responsibles'] ?? [] as $i => $entry) {
                $this->validateResponsibility($entry, $proposals, "responsibles.$i.");
            }
        } elseif ($kind === ContributionKind::TimelineUpdate && isset($data['source'])) {
            $this->validateNested($data['source'], $this->sourceRules(), 'source');
        } elseif ($kind === ContributionKind::DeadlineRevision) {
            $this->validateDeadline($data['deadline']);
            $this->validateNested($data['source'], $this->sourceRules(), 'source');
        } elseif ($kind === ContributionKind::Assessment) {
            $count = count($data['evidence_source_ids'] ?? []) + count($data['new_sources'] ?? []);
            if ($count === 0 || $count > self::MAX_LIST_ITEMS) {
                $this->invalid('evidence_source_ids', 'Cite between 1 and '.self::MAX_LIST_ITEMS.' existing or new evidence sources.');
            }
        } elseif ($kind === ContributionKind::OfficeTerm) {
            $this->validateOfficeTerm($data, [], '');
        } elseif ($kind === ContributionKind::Official && isset($data['office_term'])) {
            $this->validateNested($data['office_term'], $this->institutionalRoleRules(), 'office_term');
            if (! PromiseInstitution::query()->humanApproved()->where('uuid', $data['office_term']['institution_id'])->exists()) {
                $this->invalid('office_term.institution_id', 'Choose an existing approved institution.');
            }
            $this->validateOfficeTermDates($data['office_term'], 'office_term.');
        }

        return $data;
    }

    /** @return array<string, array<mixed>> */
    private function promiseRules(bool $complete): array
    {
        $required = $complete ? 'required' : 'sometimes';

        return [
            'original_title' => $this->text(5, 160, $required),
            'original_text' => $this->text(20, 10000, $required),
            'original_language' => [$required, 'string', 'max:63', self::LANGUAGE],
            'statement_on' => ['nullable', 'date_format:Y-m-d'],
            ...$this->deadlineRules($required),
            'sources' => [$required, 'array', 'list', $complete ? 'min:1' : 'min:0'],
            'sources.*' => ['required', $this->objectRule($this->sourceRules())],
            ...$this->nested('sources.*', $this->sourceRules()),
            'responsibles' => [$required, 'array', 'list', $complete ? 'min:1' : 'min:0'],
            'responsibles.*' => ['required', 'array:'.implode(',', array_keys($this->referenceRules(self::DIRECTORY, true)))],
            ...$this->nested('responsibles.*', $this->referenceRules(self::DIRECTORY, true)),
            'directory_proposals' => ['sometimes', 'array', 'list'],
            'directory_proposals.*' => ['required', 'array'],
            'directory_proposals.*.type' => ['required', 'string', Rule::in(array_keys(self::DIRECTORY))],
            'subject_ids' => ['sometimes', 'array', 'list'],
            'subject_ids.*' => ['bail', 'required', 'uuid', 'distinct:ignore_case', Rule::exists('promise_classifications', 'uuid')->where('kind', ClassificationKind::Subject->value)],
            'area_ids' => ['sometimes', 'array', 'list'],
            'area_ids.*' => ['bail', 'required', 'uuid', 'distinct:ignore_case', Rule::exists('promise_classifications', 'uuid')->where('kind', ClassificationKind::Area->value)],
        ];
    }

    /** @return array<string, array<mixed>> */
    private function deadlineRules(string $presence): array
    {
        return [
            'deadline' => [$presence, 'array:type,value,source_text,source_language', 'min:1'],
            'deadline.type' => ['required_with:payload.deadline', Rule::enum(DeadlineType::class)],
            'deadline.value' => ['sometimes', 'nullable'],
            'deadline.source_text' => $this->text(1, 2000, 'nullable'),
            'deadline.source_language' => ['nullable', 'string', 'max:63', self::LANGUAGE],
        ];
    }

    /** @return array<string, array<mixed>> */
    private function sourceRules(): array
    {
        return [
            'url' => ['bail', 'required', 'string', 'max:2048', 'url:http,https'],
            'publisher' => $this->text(1, 160),
            'source_language' => ['required', 'string', 'max:63', self::LANGUAGE],
            'excerpt' => $this->text(1, 4000, 'nullable'),
            'video_offset_seconds' => ['nullable', 'integer', 'min:0', 'max:4294967295'],
            'published_on' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /** @return array<string, array<mixed>> */
    private function directoryRules(ContributionKind $kind, bool $bundled): array
    {
        $rules = [
            'type' => ['required', 'string', Rule::in([$kind->value])],
            'language' => ['required', 'string', 'max:63', self::LANGUAGE],
        ];

        if ($bundled) {
            $rules['ref'] = ['required', 'string', 'max:40', 'regex:/\A[a-z][a-z0-9_-]*\z/'];
        }

        return $kind === ContributionKind::OfficeTerm ? [
            ...$rules,
            'role' => $this->text(1, 160),
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d'],
            ...$this->referenceRules(array_diff_key(self::DIRECTORY, ['office_term' => true]), $bundled),
        ] : [
            ...$rules,
            'name' => $this->text(1, 160),
            'name_translations' => ['sometimes', 'array:'.implode(',', NamedDirectoryRecord::NAME_LOCALES)],
            'name_translations.*' => $this->text(1, 160),
            ...($kind === ContributionKind::Official && ! $bundled ? [
                'office_term' => ['sometimes', 'nullable', 'array'],
            ] : []),
        ];
    }

    /** @return array<string, array<mixed>> */
    private function institutionalRoleRules(): array
    {
        return [
            'role' => $this->text(1, 160),
            'language' => ['required', 'string', 'max:63', self::LANGUAGE],
            'institution_id' => ['bail', 'required', 'uuid', Rule::exists('promise_institutions', 'uuid')],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @param array<string, string> $tables
     * @return array<string, array<mixed>>
     */
    private function referenceRules(array $tables, bool $allowProposals): array
    {
        $rules = [];
        foreach ($tables as $kind => $table) {
            $rules[$kind.'_id'] = ['bail', 'nullable', 'uuid', Rule::exists($table, 'uuid')];
            if ($allowProposals) {
                $rules[$kind.'_proposal_ref'] = ['nullable', 'string', 'max:40', 'regex:/\A[a-z][a-z0-9_-]*\z/'];
            }
        }

        return $rules;
    }

    /** @param array<string, mixed> $deadline */
    private function validateDeadline(array $deadline): void
    {
        $type = DeadlineType::from($deadline['type']);
        $value = $deadline['value'] ?? null;
        $rules = match ($type) {
            DeadlineType::None => ['missing'],
            DeadlineType::Exact => ['required', 'date_format:Y-m-d'],
            DeadlineType::Month => ['required', 'date_format:Y-m'],
            DeadlineType::Year => ['required', 'string', 'regex:/\A[1-9][0-9]{3}\z/'],
            DeadlineType::Range => ['required', 'array:from,to'],
            DeadlineType::Relative => ['required', 'array:amount,unit,anchor_on'],
        };

        $this->validateNested($type === DeadlineType::None && $value === null ? [] : ['value' => $value], [
            'value' => $rules,
            ...match ($type) {
                DeadlineType::Range => [
                    'value.from' => ['required', 'date_format:Y-m-d'],
                    'value.to' => ['required', 'date_format:Y-m-d', 'after_or_equal:value.from'],
                ],
                DeadlineType::Relative => [
                    'value.amount' => ['required', 'integer', 'min:1', 'max:10000'],
                    'value.unit' => ['required', Rule::in(['day', 'week', 'month', 'year'])],
                    'value.anchor_on' => ['required', 'date_format:Y-m-d'],
                ],
                default => [],
            },
        ], 'deadline');

        if ($type !== DeadlineType::None && PromiseDeadlinePeriod::fromRecorded($type, $value) === null) {
            $this->invalid('deadline.value', 'The deadline must resolve to a supported calendar date.');
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, array<string, mixed>> $proposals
     */
    private function validateOfficeTerm(array $data, array $proposals, string $path): void
    {
        foreach (['official', 'institution'] as $type) {
            if ($this->reference($data, $type, $proposals, $path) === null) {
                $this->invalid($path.$type.'_id', 'An office term needs both an official and an institution.');
            }
        }
        $this->validateOfficeTermDates($data, $path);
    }

    /** @param array<string, mixed> $data */
    private function validateOfficeTermDates(array $data, string $path): void
    {
        if (isset($data['starts_on'], $data['ends_on']) && $data['ends_on'] < $data['starts_on']) {
            $this->invalid($path.'ends_on', 'The end date must not be before the start date.');
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, array<string, mixed>> $proposals
     */
    private function validateResponsibility(array $data, array $proposals, string $path): void
    {
        $official = $this->reference($data, 'official', $proposals, $path);
        $institution = $this->reference($data, 'institution', $proposals, $path);
        $term = $this->reference($data, 'office_term', $proposals, $path);

        if ($official === null && $institution === null && $term === null) {
            $this->invalid(rtrim($path, '.'), 'A responsible party needs an official, institution or office term.');
        }

        if ($term === null || ($official === null && $institution === null)) {
            return;
        }

        if (isset($data['office_term_proposal_ref'])) {
            $entry = $proposals[$data['office_term_proposal_ref']];
            $termOfficial = $this->reference($entry, 'official', $proposals, $path);
            $termInstitution = $this->reference($entry, 'institution', $proposals, $path);
        } else {
            $existing = PromiseOfficeTerm::query()->with(['official', 'institution'])->where('uuid', $term)->first();
            $termOfficial = $existing?->official?->getAttribute('uuid');
            $termInstitution = $existing?->institution?->getAttribute('uuid');
        }

        if (($official !== null && strcasecmp($official, (string) $termOfficial) !== 0)
            || ($institution !== null && strcasecmp($institution, (string) $termInstitution) !== 0)) {
            $this->invalid(rtrim($path, '.'), 'The official or institution does not match the office term.');
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, array<string, mixed>> $proposals
     */
    private function reference(array $data, string $type, array $proposals, string $path): ?string
    {
        $id = $data[$type.'_id'] ?? null;
        $field = $type.'_proposal_ref';
        $ref = $data[$field] ?? null;

        if ($ref !== null && ($id !== null || ($proposals[$ref]['type'] ?? null) !== $type)) {
            $this->invalid($path.$field, 'Use one existing UUID or one matching proposal reference from this bundle.');
        }

        return $ref === null ? $id : 'proposal:'.$ref;
    }

    /** @return array<mixed> */
    private function text(int $min, int $max, string $presence = 'required'): array
    {
        return ['bail', $presence, 'string', "min:$min", "max:$max", static function (string $attribute, string $value, Closure $fail): void {
            if (preg_match('/<(?:\/?[a-z]|[!?])[^>]*>/i', $value) === 1) {
                $fail('Use plain text without markup.');
            }
        }];
    }

    /** @param array<string, array<mixed>> $rules */
    private function objectRule(array $rules): string
    {
        return 'array:'.implode(',', array_filter(array_keys($rules), fn (string $key): bool => ! str_contains($key, '.')));
    }

    /**
     * @param array<string, array<mixed>> $rules
     * @return array<string, array<mixed>>
     */
    private function nested(string $prefix, array $rules): array
    {
        $nested = [];
        foreach ($rules as $field => $rule) {
            $nested[$prefix.'.'.$field] = $rule;
        }

        return $nested;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, array<mixed>> $rules
     */
    private function validateNested(array $data, array $rules, string $path): void
    {
        if (array_diff_key($data, $rules) !== []) {
            $this->invalid($path, 'Unexpected fields are not allowed.');
        }

        $errors = Validator::make($data, $rules)->errors()->messages();
        if ($errors !== []) {
            throw ValidationException::withMessages(array_combine(
                array_map(fn (string $key): string => $path.'.'.$key, array_keys($errors)),
                array_values($errors),
            ));
        }
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
