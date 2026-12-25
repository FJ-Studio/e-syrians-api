# Promise Tracker — background language detection and summaries

Approval and takedowns record refresh work in the same transaction as the
public version; they never wait on a provider. The scheduler dispatches due
versions once a minute only when the OpenAI provider is enabled and configured.
The job rechecks the same settings before processing. The integration is
disabled by default, and public reads never dispatch work.

For a future rollout, first apply the API migration and verify the scheduler
and asynchronous queue worker. `PROMISE_SUMMARIES_OPENAI_ENABLED` defaults to `false`;
the provider also requires a server-only `OPENAI_API_KEY`. Set
`PROMISE_SUMMARIES_OPENAI_MODEL` to a Responses API model that supports
Structured Outputs (default `gpt-4o-mini`). Reload application configuration
and queue workers after changing the settings. When enabled, the scheduled
command (or a manual `php artisan promises:refresh-summaries`) queues eligible
published versions, including outstanding versions recorded while disabled.

## Local preview without OpenAI

For a local preview using **fictional data**, apply the pending migrations to
a local development database, publish a fictional promise, and wait two
minutes. Then run:

```sh
QUEUE_CONNECTION=sync php artisan promises:refresh-summaries --mock --limit=10
```

Alternatively use the configured local queue and a queue worker. Mock mode is
allowed only in local/test with the OpenAI provider inactive. Use a separate
preview database if you also plan to try OpenAI: previews finish the same
refresh request for their version. The mock produces labeled fixture text
in Arabic, English and Kurdish, and does not detect the source language.
Previews are hidden from public reads outside local/test environments.
To review both paths without making any live calls, run
`tests/Feature/PromiseSummaryRefreshTest.php` and
`tests/Feature/PromiseOpenAiSummariesTest.php` against a disposable test database.

## Input, storage and API

- The worker makes one Responses API request per attempt with a strict JSON
  schema and `store: false`. The model detects the language from the original
  title and statement only. It uses the approved timeline and other published
  material to write Arabic (`ar`), English (`en`), and Kurmanji Kurdish (`ku`)
  summaries. If the detected language is different, it also writes a summary
  in that language. An undetermined source is `und` and has no fourth summary.
- The detected language and all summaries are saved together for the exact
  public version. The original content and submitted language are immutable.
  Detail reads expose `original.detected_language` separately; it is null
  until detection succeeds for the current version. Additional original-language
  summaries are stored without adding an app language.
- The snapshot includes original published text, recorded deadline,
  selected public source excerpts, the approved current formal assessment
  if present, and the latest 20 approved visible timeline revisions. It
  excludes source URLs, contributor/reviewer account data, drafts,
  rejected or pending text, and private review notes. Excerpts and output
  length are bounded. The version, localized input fingerprint, model
  identifier, policy version and generation time are persisted. The
  queue payload contains only the public-version ID and preview flag.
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
one- and two-minute retry waits. A refusal, incomplete reply, or invalid
bundle saves no detection or partial output; retries request the whole bundle.
An expired lease can be reclaimed; an expired last attempt is settled without
another provider call. Raw provider errors, prompts, and credentials are not
stored or logged by the worker.

The provider runs outside the database transaction. The worker rechecks
the lease and current public version under the same parent lock used by
editorial writes before saving. Late results cannot overwrite a newer
version or revive taken-down content. If a refresh fails, an older safe
summary may remain visible as stale; after a change that invalidates its
source material, the API falls back to original text until new work succeeds.
