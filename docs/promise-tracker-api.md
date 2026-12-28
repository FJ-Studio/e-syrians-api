# Promise Tracker API contract

Reference for the API on the `promises-tracker` branch. This describes the
backend under review, not a deployed feature. The OpenAI summary provider
is disabled by default. No approval dashboard, client screens, or
verification changes are included.

## Conventions and access

Use the existing unversioned API origin, `Accept: application/json`, and
JSON bodies for writes. Responses use `{success, messages, data}`.
Identifiers exposed by routes or response fields are UUIDs. Keep these
separate:

| Identifier | Where to get it | Where to use it |
| --- | --- | --- |
| Contribution UUID | `data.id` on a submitted draft, update, or editorial proposal | Edit, submit, review, approve, reject |
| Published promise UUID | `data.promise_id` on approval; `data.id` on a public promise | Public reads, community updates, staged deadline/assessment changes, promise takedown |
| Published update UUID | `data.update_id` on approval; update row's `id` on the public timeline | Update takedown |
| Directory UUIDs | `resolved_directory` on the approval that created/resolved them, or public directory reads | References and filters |

`expected_version` refers to the **private contribution's latest version**.
`expected_public_version` refers to the **parent promise's current public
version**, even when taking down a timeline update. Neither is a UUID.
When a write conflicts, refresh the relevant record before reapplying it.

Public reads require no session. All private routes require Sanctum and
block accounts pending deletion. Community verification **or** the
`admin` role allows contribution writes; ID verification alone does not.
Editorial routes additionally require `admin`. A signed-in author does
not need to be currently verified to read their own private contributions.
Writes use the existing reCAPTCHA flow: include `recaptcha_token` with
each manual request. Private reads and successful public reads use
`Cache-Control: no-store`. Public reads and each private read group are
throttled at 60/min; community and editorial writes are separately
throttled at 20/min.

Paginated responses include the named collection, `current_page`,
`last_page`, `per_page`, and `total` under `data`. Page starts at 1
(maximum 10,000); page size defaults to 25 (maximum 100). Use returned
totals rather than assuming one page contains every match.

## Public reads

Public reads share a 60/minute quota. Direct API calls retain normal IP
limiting. Signed Next.js/Vercel reads can use a per-visitor quota instead
of sharing the web server's egress IP. This requires a dedicated,
server-only `PROMISE_READ_PROXY_SECRET` on both sides; it is not an
authentication bypass. See the [public-read proxy protocol](promise-tracker-public-reads.md#authenticated-web-reader-identity).

| GET route | Primary data |
| --- | --- |
| `/promises` | Paginated `promises` cards, `timezone`, `as_of_on`, optional `window` |
| `/promises/calendar` | Paginated `entries` (same card shape), `timezone`, `as_of_on`, required `window` |
| `/promises/{promise_uuid}` | Current approved promise, evidence, assessment, attribution, original/current deadlines, and saved summary |
| `/promises/{promise_uuid}/updates` | Paginated `updates`: current approved revisions in publication-time order, oldest first |
| `/promises/{promise_uuid}/history` | Paginated `history`: approved promise revisions, deadline corrections/extensions, and formal assessments, newest public version first |
| `/promises/officials`, `/promises/institutions` | Paginated `officials` or `institutions` (id, name, source language); optional name search `q` |
| `/promises/officials/{uuid}`, `/promises/institutions/{uuid}` | Approved directory record, attribution, and paginated `office_terms` |
| `/promises/options` | Public assessment, deadline and sort codes, timezone/window limit, and `subjects`/`areas` pages of `items`; separate `subject_page` and `area_page` |

List and calendar filters combine with AND: `q` (up to 120 characters,
literal search of the current approved title and text), `official_id`,
`institution_id`, `subject_id`, `area_id`, `assessment`,
`deadline_state`, `from` and `to`, `page`, and `per_page`. List-only
`sort` is `newest` (default) or `oldest`, ordered by first publication
with a UUID tie-breaker. Calendar order is period start, then period end,
then UUID. Unsupported public query keys return a validation error.

Cards include `id`, public `version`, `published_at` (first publication),
`updated_at` (latest public event), `statement_on`, `original`
(`language`, `title`, `excerpt`), `deadline`, `deadline_state`,
`assessment_status`, `update_count`, and `responsibilities`. Detail
uses `original.text` instead of `excerpt`, and
`deadlines: {original, current}` instead of `deadline`. It adds
`classifications`, `sources`, `assessment`, `attribution`, and
`current_summary`. Public attribution identifies the contributor,
editor (if applicable), and approver using only public account fields;
deleted users get a localized placeholder. Responsible officials,
institutions and office terms are recorded in a snapshot of the approved
attribution. The public response may display the directory’s separately
approved names in the requested language without changing the snapshot.

Timeline rows contain the published update UUID and its revision
`version`, `body`, `original_language`, `published_at`, optional
`source`, and `attribution`. Submission and edit times are separate
from publication. The history collection is **not** a timeline archive
and never exposes moderation notes or taken-down text. Pending,
rejected, and changes-requested content is excluded from public reads.
Unknown or taken-down promises return 404 for detail, updates and
history. A taken-down update disappears from the timeline and counts
without hiding its parent; a promise takedown does not remove the
approved directory entries it referenced.

### Dates, calendar and assessment

`from` and `to` are paired `YYYY-MM-DD` dates, required for the calendar
and optional for the list. Windows are inclusive, up to 366 days. A
promise appears once in a window if its **current approved deadline**
overlaps that window. Undated promises remain searchable in the list
without a date window. Dates are Gregorian civil dates in
`Asia/Damascus`; audit timestamps are UTC instants, not civil dates.

| Deadline `type` | Recorded `value` | Derived `period` |
| --- | --- | --- |
| `exact` | `YYYY-MM-DD` | That day |
| `month`, `year` | `YYYY-MM` or `YYYY` | Whole month or year |
| `range` | `{from,to}` | Both endpoints inclusive |
| `relative` | `{amount,unit,anchor_on}` | Calculated cutoff, using a documented anchor and day/week/month/year units |
| `none` | Omit the value | `null` |

The deadline response preserves `type`, `value`, `source_text` and
`source_language` separately from `period.start_on` and `period.end_on`.
Never present a calculated bound as an exact date quoted in the source.
The statement date is separate and never used as a guessed anchor.
`dated` is an aggregate filter. Returned states are `undated`,
`upcoming`, `in_window` (last day inclusive), `overdue` (end passed
and neither fulfilled nor withdrawn), or `past` (end passed and
fulfilled or withdrawn). See [calendar arithmetic](promise-tracker-calendar.md)
for edge cases such as month-end and leap-day relative periods.

Assessment codes: `not_assessed`, `in_progress`,
`partially_fulfilled`, `fulfilled`, `not_fulfilled`, `withdrawn`.
`not_assessed` means no approved applicable finding; it is not a
submittable verdict. Passing a due date changes neither the assessment
nor publication. A `withdrawn` finding does not hide a promise.
Timeline changes keep the finding on the same promise revision; a body
or deadline revision needs a fresh assessment.

### Language and saved summaries

`Accept-Language` selects Arabic (`ar`), English (`en`), or Kurdish
(`ku`) presentation with a configured fallback. Responses include
`Content-Language` and vary by `Accept-Language`. Original content and
source language are never replaced; an author can use another language.
Detail includes `original.detected_language`: null before successful detection
for the current version, `und` if undetermined, otherwise a lowercase
language code derived from the published original title and statement.

`current_summary` includes `language`, `text`, `state`,
`based_on_version`, `generated_at`, `coverage` (total/included approved
updates for that version), `is_ai_generated`, `is_preview`, and
`fallback`. The state is `pending`, `current`, `stale`, `failed`, or
`unavailable`. An earlier safe summary can be marked stale; if no safe
summary exists, text is null and `fallback` is `original`. Public reads
do not dispatch or generate summaries, and never return raw prompts,
fingerprints, or model metadata. When enabled, the background worker generates
all three app languages together and stores an additional original-language
summary if needed. Local mock previews have `is_preview: true`,
`is_ai_generated: false`, and are hidden outside local/test environments.

## Contributions and editorial actions

| Method and path | Contract |
| --- | --- |
| `POST /promise-submissions` | Create a private promise draft (201); incomplete drafts allowed |
| `POST /promise-directory-submissions` | Create a private directory draft (201) |
| `GET /users/promise-contributions` | Owner's paginated `contributions` |
| `GET /promise-contributions/{contribution_uuid}` | Owner or admin: latest private revision and its decision |
| `PATCH /promise-contributions/{contribution_uuid}` | Eligible owner: `expected_version` plus changed fields |
| `POST /promise-contributions/{contribution_uuid}/submit` | Eligible owner: `expected_version` only, apart from reCAPTCHA |
| `POST /promises/{promise_uuid}/updates` | Eligible contributor: `body`, `original_language`, optional `source`; returns 201 in pending review |
| `GET /editorial/promise-contributions` | Admin's paginated queue; defaults to `state=pending_review` |
| `GET /editorial/promise-contributions/{contribution_uuid}` | Admin: private detail for any contribution kind |
| `POST /editorial/promises`, `GET/PATCH /editorial/promises/{contribution_uuid}` | Admin's own private working promises, not published records |
| `POST /editorial/promise-contributions/{contribution_uuid}/approve` | `expected_version`, optional `reason`, `directory_resolutions`, and `directory_names` |
| `POST /editorial/promise-contributions/{contribution_uuid}/reject` or `/request-changes` | `expected_version`, required `reason`; no publication |
| `POST /editorial/promises/{promise_uuid}/deadline-revisions` | `expected_public_version`, `kind` (`correction` or `extension`), `deadline`, `source`, `reason`, `announced_on` required for extensions |
| `POST /editorial/promises/{promise_uuid}/assessments` | `expected_public_version`, `status`, `rationale`, and 1–20 citations in `evidence_source_ids`, `new_sources` or both |
| `POST /editorial/promises/{promise_uuid}/unpublish`, `POST /editorial/promise-updates/{update_uuid}/unpublish` | `expected_public_version` and `reason`; returns `promise_id`, `update_id`, `public_version`, and `event` |

The two private lists also accept `kind` and `state`. Kinds: `promise`,
`official`, `institution`, `office_term`, `timeline_update`,
`deadline_revision`, `assessment`. The response carries `id`, `kind`,
`state`, `version`, author and timestamps, and public UUIDs when known.
Private detail adds `payload`, editor, and any review on that exact
revision (`outcome`, `reason`, `decided_at`). Review reasons are visible
only on authorized private contribution detail, not public history.

Promise contribution detail and write receipts also include read-only
`responsibility_labels`, outside `payload`. Each item carries the exact
saved `reference` object and a `label` (or null when unavailable):

```json
{
  "reference": { "office_term_id": "11111111-1111-4111-8111-111111111111" },
  "label": "Salma Example · Library director · Public library service"
}
```

Names use the request's supported `Accept-Language` (ar/en/ku), falling
back to the directory record's source name when a translation is missing.
Role titles retain their recorded language. Detail responses set
`Content-Language` and `Vary: Accept-Language`; they remain private/no-store.
Only human-approved records are resolved; an office term also requires
its person and institution to remain approved. Missing, unapproved or
unpublished proposal references have a null label. Lists omit this metadata.
Match labels by their reference, not list position. Do not echo labels
into create/edit/submit requests: they are not accepted write fields and
never change the saved references, draft content or revision number.

To submit a promise, provide `original_language`, `original_title`,
`original_text`, a `deadline` (explicit `none` is valid), at least one
`sources` entry and at least one `responsibles` entry. `statement_on`,
`directory_proposals`, `subject_ids`, and `area_ids` are optional.
Sources use `url` (HTTP/S), `publisher`, `source_language`, and optional
`excerpt`, `published_on`, `video_offset_seconds`. URLs are not fetched.
Responsibilities reference approved `official_id`, `institution_id`,
or `office_term_id`, or a corresponding typed `*_proposal_ref`.
Standalone proposals take `type` and `language`, plus `name` for an
official/institution or `role` and both corresponding UUIDs for an
office term; term dates are optional. Bundled proposals add a unique
`ref` and can refer to other entries in the same bundle. On approval,
`directory_resolutions` maps a bundle ref (or `entry` for a standalone
proposal) to an existing UUID or null to create. Linking never renames
an existing directory record. See [Directory translations](promise-tracker-directory-translations.md)
for localized reads and approval rules for alternate names.

### A person with an optional institutional role

`POST /promise-directory-submissions` also accepts a standalone `official`
with an optional `office_term`. This is **one contribution and one editorial
decision**, not a person submission followed by a separately approved role.

```json
{
  "type": "official",
  "name": "سلمى المثال",
  "language": "ar",
  "name_translations": { "en": "Salma Example", "ku": "Selma Mînak" },
  "office_term": {
    "institution_id": "11111111-1111-4111-8111-111111111111",
    "role": "Public library director",
    "language": "en",
    "starts_on": "2028-02-29",
    "ends_on": null
  }
}
```

The institution UUID above is illustrative; callers must select an existing,
human-approved institution. A pending institution proposal cannot be used.
When `office_term` is present and non-null, `institution_id`, plain-text `role`
(1–160 characters), and `language` are required. Dates are optional civil
`YYYY-MM-DD` values; an end cannot precede a known start. The person's language
and role's language are independent. The person is implicit: a nested
`official_id`, proposal reference, `type`, or publication field is rejected.
Nested roles are not accepted on institution or bundled promise proposals;
existing promise bundles continue using separate office-term entries.

Omitting `office_term` or setting it to null keeps person-only submissions
valid, including independent public figures or unknown affiliations. Absence
does not assert that the person has no employer. No synthetic institution or
new public-figure classification is created.

Creation, editing, submitting, requesting changes, and resubmitting use the
existing private, versioned contribution lifecycle. PATCH replaces a supplied
`office_term` object in full; omitting that key preserves the draft's existing
role, while explicit null clears it from the proposed revision. Neither the
person nor the proposed role becomes public before approval.

On approval, `directory_resolutions.entry` optionally selects the existing
person (null explicitly creates one). With a proposed role,
`directory_resolutions.office_term` optionally selects a term belonging to
that exact resolved person and institution (null explicitly creates one).
`directory_names.entry` retains the existing multilingual name approval rules;
`directory_names.office_term` is not accepted. The approval receipt's
`resolved_directory` contains `entry` and, when present, `office_term` UUIDs.
Person, role, name updates, decision, and resolution map are committed in one
transaction or rolled back together.

Reapproving unchanged references reuses the prior resolutions. A changed role
or a different resolved person requires an explicit office-term resolution;
changing only the role does not force a new person. Existing directory names
and terms are never silently renamed or rewritten by linking. Adding a new
role preserves previous roles. Clearing the role from a later proposal does
not delete an already published historical role; this is not a takedown API.
Public profiles expose approved roles through their existing paginated lists.

Drafts advance from `draft` to `pending_review` via submit. Timeline
updates and staged editorial proposals enter `pending_review` directly.
Only the exact submitted version can become `approved`, `rejected`,
or `changes_requested`; request changes requires a new revision before
resubmitting. PATCH keeps omitted top-level fields and replaces supplied
nested objects/lists. Edits to approved content do not replace public
text until approved. A deadline extension must move the deadline later.
An assessment's existing citations must be on the exact assessed
revision. Deadline and assessment proposals return 201 privately and
must still be approved through the contribution route.

## Errors

| HTTP status | Meaning |
| --- | --- |
| 400 | Required reCAPTCHA token missing |
| 401 | Authentication required |
| 403 | Missing role or community verification, reCAPTCHA rejected, or account pending deletion |
| 404 | Unknown, not visible, or taken-down record; another member's private contribution is not disclosed |
| 409 | `promise_revision_conflict` (stale contribution version), `promise_invalid_review_transition` (invalid state), `promise_publication_conflict` (public head or visibility changed), or `promise_deadline_review_required` (ordinary approval attempted to change the deadline) |
| 413 | Request body exceeds endpoint limit |
| 422 | Invalid input; field errors are under `messages` |
| 429 | Rate limit exceeded |

For the Promise Tracker 409 responses, branch on `data.code` rather
than translated text. For example:

```json
{
  "success": false,
  "messages": ["promise_revision_conflict"],
  "data": {"code": "promise_revision_conflict"}
}
```

## Backend acceptance

Run [the fictional acceptance journey](../tests/Feature/PromiseTrackerAcceptanceTest.php)
from the API repo. The tests migrate their database, so use an isolated,
in-memory database and bypass any existing app config cache:

```sh
(
  promise_test_cache="$(mktemp -d)" || exit 1
  trap 'rmdir "$promise_test_cache"' EXIT
  APP_ENV=testing APP_CONFIG_CACHE="$promise_test_cache/config.php" \
    DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= \
    vendor/bin/pest tests/Feature/PromiseTrackerAcceptanceTest.php
)
```

It creates only fictional actors and data, exercises the real HTTP routes,
and runs the local mock dispatcher through a synchronous test queue. It
covers private/public access, approval and attribution, timeline review,
leap-day calendar lookup, approved extension and assessment, debounced
localized previews, and update/promise takedowns. No remote services are
required. See the [summary worker notes](promise-tracker-summary-refresh.md)
for lease, retry, coverage, and local preview details.
