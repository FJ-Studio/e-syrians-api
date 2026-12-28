# Promise Tracker — Step 5 public reads

For the current cross-checkpoint API reference, see the
[consolidated contract](promise-tracker-api.md).

All routes are guest-readable, use the normal API JSON envelope, and return
only approved public records. Public IDs are UUIDs. Successful responses
are not cached, so takedowns apply to subsequent requests.

Public reads retain the shared 60-per-minute quota across all public routes
and the configured limiter cache store. Direct requests keep Laravel's
normal request keys. Web visitors behind a shared Next.js/Vercel egress
can instead receive an individually limited, authenticated reader key; see
the proxy protocol below. `ThrottlePromisePublicReads` adds bounded
recovery only when that store is database-backed: a failed cache operation
identified by Laravel as a deadlock/serialization conflict is retried up to
three attempts with small jitter. Controllers and cache repository event
listeners are never replayed. Quotas are not cleared, non-concurrency errors
propagate immediately, and persistent failures remain failures rather than
bypassing the throttle. This does not change the application cache driver,
rate-limit settings, other route limiters, or Didit configuration.

## Authenticated web reader identity

Before rollout, configure the same **dedicated, server-only**
`PROMISE_READ_PROXY_SECRET` in the API and web environment. Generate a new
random key (for example, `openssl rand -hex 32`); do not reuse API admin,
JWT, Auth.js or Didit keys. Missing or shorter-than-32-character keys leave
the ordinary IP limiter in place. This checkpoint does not configure or
activate the key in any environment.

On Vercel only, web public reads take the single valid IP address supplied
in `x-vercel-forwarded-for`. They do not trust generic forwarded headers,
cookies, query parameters, or browser-provided reader IDs. Other hosting
platforms need their own explicit trusted-proxy integration before this
path can be used. See [Vercel's request-header documentation](https://vercel.com/docs/headers/request-headers).

The raw address is not forwarded. `X-Promise-Reader` is the lowercase
HMAC-SHA256 hex digest of `promise-reader-v1\n<lowercase IP>` using that
key. `X-Promise-Reader-Timestamp` is Unix time in whole seconds.
`X-Promise-Reader-Signature` authenticates this exact newline-separated
message, with no final newline:

```text
promise-read-v1
GET
<raw request path and query string>
<timestamp>
<reader digest>
```

The API accepts signatures only for GET requests within 60 seconds of its
clock, using a constant-time comparison. A valid digest shares one quota
across routes, locales, signature renewal, and proxy instances, but not
with other visitors. Repeating a signed request still consumes that same
quota; it never grants an exemption. Invalid, unsigned, stale or
request-mismatched headers fall back to the ordinary IP bucket. No global
proxy trust is enabled, private routes gain no access, and responses do
not expose the reader identity or signature. Web reads remain `no-store`
and refuse redirects so signed headers are not forwarded elsewhere.

| GET route | Data |
| --- | --- |
| `/promises` | Published promises, original-language excerpts, recorded deadlines, assessment status, responsibilities and approved update counts |
| `/promises/calendar` | Published promises whose current approved deadlines overlap a requested date window |
| `/promises/{uuid}` | Current approved text, sources, classifications, original/current deadlines, formal assessment and evidence, public attribution, saved summary |
| `/promises/{uuid}/updates` | Current approved text updates and attribution, oldest published first |
| `/promises/{uuid}/history` | Published revisions, deadline corrections/extensions and formal assessments, newest public version first |
| `/promises/officials`, `/promises/institutions` | Approved directories, searchable by name |
| `/promises/officials/{uuid}`, `/promises/institutions/{uuid}` | Approved directory entry, attribution and paginated office terms |
| `/promises/options` | Public assessment/deadline/sort codes and paginated subject and area options |

Paginated reads return `current_page`, `last_page`, `per_page` and `total`.
`per_page` defaults to 25 and is bounded to 100. Options use independent
`subject_page` and `area_page` parameters. The promise list accepts `q`
(literal search over the current approved title and text), `official_id`,
`institution_id`, `subject_id`, `area_id`, `assessment`, `deadline_state`,
paired `from` and `to`, `sort` (`newest` or `oldest`), `page`, and
`per_page`. Filters combine with AND. Order is based on first publication
with a UUID tie-breaker; edits and timeline posts do not bump a promise.
See [calendar and deadline rules](promise-tracker-calendar.md) for derived
states, date windows and calendar ordering.

Responsibility uses the approved historical office/official snapshot, with
localized official and institution names from the directory when available.
Directory search matches all approved spellings. See the
[directory translations contract](promise-tracker-directory-translations.md).
Attribution is separate: contributor, editor when applicable, and approver,
with public names and UUIDs only. Deleted accounts use the localized
deleted-user label. Pending/rejected content and private moderation notes
are not exposed; taken-down promises return 404 for detail, timeline and
history, and taken-down updates disappear from timeline and counts.

`Accept-Language` selects Arabic, English or Kurdish presentation, with the
configured supported fallback for missing or unsupported requests.
`original` always remains in the submitted language. `current_summary`
shows only a saved summary for the selected language, with freshness,
generation time and the public version it covers. If older source material
is still public and unchanged, a saved summary may be returned as stale
after an additive update. If there is no safe summary, its text is null and
the response explicitly points to the original. Reads never generate,
refresh or enqueue summaries.

See [background summary refresh](promise-tracker-summary-refresh.md) for
preview and coverage metadata and the local-only review workflow.
