# Promise Tracker — mocked summary refresh

This checkpoint adds a worker and an explicit **local/test-only** dispatcher.
There is no live provider, scheduler entry, production flag, or automatic
dispatch on reads. Approval and takedowns continue to record refresh work
in the same transaction as the public version; they never wait on a provider.

For a local preview using **fictional data**, apply the pending migrations to
a local development database, publish a fictional promise, and wait two
minutes. Then run:

```sh
QUEUE_CONNECTION=sync php artisan promises:refresh-summaries --mock --limit=10
```

Alternatively use the configured local queue and a queue worker. The command
rejects non-local/non-test environments and requires `--mock`. A queued job
also verifies its environment before processing. The mock produces
clearly labeled fixture text in Arabic, English and Kurdish; it does not
translate or summarize the actual text. These previews are hidden from
public reads outside local/test environments. To review the workflow without
changing app data, run `tests/Feature/PromiseSummaryRefreshTest.php` against
a disposable test database.

## Input, storage and API

- Each approved **current** public version has at most one refresh request
  and one summary per locale (`ar`, `en`, `ku`). Authoring language is
  preserved; all three locales get their own generated overview.
- The snapshot includes original published text, recorded deadline,
  selected public source excerpts, the approved current formal assessment
  if present, and the latest 20 approved visible timeline revisions. It
  excludes source URLs, contributor/reviewer account data, drafts,
  rejected or pending text, and private review notes. Excerpts and output
  length are bounded. The version, localized input fingerprint, model
  identifier, policy version and generation time are persisted. The
  queue payload contains only the public-version ID.
- `GET /promises/{uuid}` reads saved summaries only. `current_summary`
  includes `based_on_version`, `state`, `generated_at`, and `coverage`
  (updates included and total as of that version). A null coverage
  indicates older rows without that metadata. Preview rows are explicitly
  `is_preview: true` and `is_ai_generated: false`. The original stays
  separate and remains the fallback when no safe summary exists.

## Retry and publication safety

Only current requests at least two minutes old are dispatched. The command
considers at most 25 versions per invocation. A database lease prevents
concurrent attempts for the same version. Allow three attempts total, with
one- and two-minute retry waits, and skip locales that already succeeded for
that fingerprint. An expired lease can be reclaimed; an expired last
attempt is settled without another provider call. Raw provider errors,
prompts, and credentials are not stored or logged by the worker.

The provider runs outside the database transaction. The worker rechecks
the lease and current public version under the same parent lock used by
editorial writes before saving. Late results cannot overwrite a newer
version or revive taken-down content. If a refresh fails, an older safe
summary may remain visible as stale; after a change that invalidates its
source material, the API falls back to original text until new work succeeds.
