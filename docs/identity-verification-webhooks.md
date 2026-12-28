# Didit webhook intake — review checkpoint 2

The original intake checkpoint was based on `main` after API #104. Follow-up
shared-sync, lifecycle-metadata and disabled reconciliation checkpoints are
described below. They record provider observations, **not** effective account
verification. No profile matching, identity-claim ingestion, binding activation,
badge-policy change, production activation, Filament or client work.

## Implemented flow

1. Live start atomically reserves a credit and its single attempt, using the
   same opaque UUID as Didit's `vendor_data`. The credit recipient, not the
   payer, owns the attempt. Consent and workflow/application context are saved.
2. Record the create intent before any outbound POST. Persist a returned session
   reference and encrypted URL before decision validation; a validation timeout
   must not lose the only pointer needed for retry/erasure. The URL is returned
   to the client only after the existing live decision validation succeeds.
3. `POST /webhooks/didit/identity-verification` verifies the complete signed body,
   validates its binding, and durably inserts minimal metadata into the inbox.
4. Dispatch a job containing only the inbox row ID, then return 204. Queue
   dispatch failure leaves the row pending and returns 503. A provider retry can
   dispatch the same row again; duplicated jobs are harmless after processing.
5. The worker delegates to `IdentityVerificationDecisionSync`, which locks
   user → credit → attempt → inbox and fetches the current decision
   through the authenticated live API, revalidates its session/individual kind/
   environment/workflow/vendor UUID, and atomically records the raw status,
   observation timestamps, status history and processed marker.

## Shared decision sync — revocation/expiry checkpoint 1

`IdentityVerificationDecisionSync::sync()` is the single authenticated fetch/apply
path for webhook processing, live manual refresh of tracked attempts, and a future
reconciliation caller. It returns the raw status or null for an ignored attempt or
event. There is **no scheduler or reconciliation command in this checkpoint**.

- Fetch and apply run under the same account/credit/attempt locks. The event's
  processed marker and any recovered create reference commit with the attempt
  and history; failures roll back the entire observation.
- Repeated checks refresh `last_synced_at`, but append history only when the raw
  status changes (or to seed a status-only record with no history). First approval
  time is retained across withdrawal/reapproval. Inbox metadata still records
  each individual delivery, including no-change `data.updated` events.
- Only signed webhook record-update timestamps advance `provider_updated_at`.
  Manual/reconciliation checks preserve that watermark and store null for the
  history entry's provider timestamp; local observation time is not a revision.
- Live manual refresh now observes already-decided tracked attempts as well.
  Only the pre-existing pending/in-review wallet projection is applied, in the
  same transaction as the observation. Approved/declined/expired/revoked credit
  statuses are not changed by re-observation; existing badge policy is untouched.
- Legacy credits without attempt records retain their existing manual refresh
  behaviour. No attempt, correlation context or matching evidence is invented.
- Provider errors and mismatched responses do not overwrite last-known state.
  Webhook errors retain the existing controlled failure/retry behaviour. Deleted
  or pending-deletion accounts are skipped, without removing erasure pointers.

No binding activation, matching, profile writes, expiry extraction/enforcement,
eligibility policy, financial ledger changes, schema/configuration changes,
client/Filament changes, or automatic retries/sales are introduced. Future
revocation/expiry enforcement must be reviewed separately: observing a withdrawn
decision here deliberately does **not** remove an existing identity badge.

## Withdrawal/expiry rules and metadata — revocation/expiry checkpoint 2

This follow-up is provider-only bookkeeping, not account eligibility enforcement.
`IdentityVerificationProviderDecision` strictly interprets current raw status:

| Didit status | Provider-only interpretation |
| --- | --- |
| `Approved` | Approved (not proof of profile matching). |
| `Declined` | Withdrawn if this attempt has a recorded prior approval; otherwise declined. |
| `In Review`, `Resubmitted`, or an unfinished state | Suspended after a recorded approval; otherwise pending. |
| `Kyc Expired` | Expired identity verification. |
| `Expired`, `Abandoned` | Incomplete session, not the same as identity expiry. |
| Missing/unknown/differently cased value | Unknown; never interpreted as approval. |

Didit [documents reviewer reversals and expiry policy](https://docs.didit.me/integration/verification-statuses).
Reapproval is recorded, but it does not restore a refunded credit or activate a
binding. First approval time is retained. Audit rows snapshot their interpretation
at observation time, so a decline before first approval does not retrospectively
become a withdrawal. No attempt selects or updates another attempt's binding.

`DiditDecisionMetadata` discards full reports and retains only:

- `provider_expires_at`: normalized, explicitly timezone-qualified provider
  timestamp. The [decision API](https://docs.didit.me/sessions-api/retrieve-session)
  describes `expires_at` for session expiry and computed KYC expiry; it is **not**
  automatically copied to account `valid_until` or treated as identity invalidity.
- `document_expires_on`: strict YYYY-MM-DD from the current top-level
  `id_verifications[]` report, with `document_expiry_node_id` as provenance.
  A single unambiguous document report can establish that node once. Subsequent
  observations use only the pinned node, regardless of array order. Multiple
  initial reports, duplicate nodes or unattributed dates are ambiguous, not a
  reason to choose the first/earliest/latest document. Historical submissions,
  POA, NFC and arbitrary document-AI dates are not substituted.
- Separate provider/document metadata flags: available, missing, invalid,
  ambiguous, not applicable. Wallet/registry ID methods need not have document
  expiry. Missing expiry is unknown, not a promise of indefinite validity.

Optional invalid/missing/ambiguous dates do not suppress a confirmed status
change. Their current date value becomes null and the flag explains why; older
values remain in append-only audit rows. A pinned node is retained, never silently
reassigned. Unknown optional method/shape is flagged rather than ingested.
Date-only values are never shifted by timezone conversion or converted to an
expiry instant. Past link/document dates alone do not expire an approval: Didit's
country/document-specific Allow expired policy and reviewer decisions must be
respected. `Kyc Expired` is authoritative here; no one-year TTL, local midnight
expiry, or stricter fallback policy is invented.

The shared sync atomically stores metadata and history, including same-status
metadata corrections; normalized duplicates only refresh freshness. The new
migration adds nullable metadata/audit fields without backfilling older rows,
and widens the pre-existing provider deadline to DATETIME for dates beyond
MySQL TIMESTAMP's 2038 limit. Rollback removes the added fields, retaining audit
rows and the pre-existing deadline/date fields; it deliberately does not narrow
the deadline type and risk losing post-2038 values. No application DB migration
or production backfill is performed as part of this review checkpoint.

New metadata and decision classifications are not added to API resources or
model serialization allowlists. Matching, profiles, bindings, badge policy,
entitlements, community permissions, clients and Filament are untouched. The
pre-existing pending/in-review manual wallet projection is unchanged. No
scheduler, new session, automatic retry, purchase or provider mutation is added.

## Reconciliation and inbox recovery — checkpoint 3 (disabled by default)

`identity:reconcile-verifications` is registered every minute with
`withoutOverlapping()`. The command and jobs both require
`DIDIT_RECONCILIATION_ENABLED=true`; the template and local non-secret flag remain
**false**. Disabled execution does not query reconciliation columns, lease rows,
queue jobs or call Didit. No application migration, worker/scheduler execution,
production configuration, or activation is performed in this checkpoint.

The dispatcher leases at most 50 due attempts per invocation and queues
`ReconcileIdentityVerification` jobs containing only the local attempt ID and a
random lease token. It performs no provider requests inline. Durable database
leases default to five minutes; compare-and-set acquisition and worker token/
expiry checks protect duplicated sweeps, stale jobs, crashes and queue backlog.
The worker rechecks active-account status, eligibility and freshness under the
same user → credit → attempt lock order before calling the shared observer.

Starting cadences, configurable in `config/identity-verification.php`:

- Unfinished/in-review or unobserved checks: five minutes.
- Current approved checks: hourly.
- Other potentially reversible decisions: daily. An unopened-link `Expired`
  session is not polled indefinitely, but its stalled inbox can still be drained.
- Poll only the newest started attempt, the most recently historically approved
  attempt, and any already-selected binding. These are read-only selection
  criteria, not binding changes. Superseded history is not repeatedly polled;
  stalled callbacks for it can still be processed independently.

Each job performs at most one authenticated decision GET. It recovers an inbox
event pending for 30 minutes, or a known queue-dispatch failure after one minute,
before ordinary polling. This avoids racing normal webhook retry backoff. Older
event watermarks are ignored by the shared observer. An inbox-only reference can
recover an uncertain create only after authenticated ownership validation; no
session search, new session POST, credit, purchase or refund is created. Accounts
pending deletion or already deleted are skipped, retaining their erasure pointers.

Successful observations atomically schedule the next check, reset failure state,
and invalidate queued reconciliation leases. This also applies to manual refresh
and normal webhook success when the reconciliation flag is enabled, preventing
stale queued work or late failure callbacks from overriding a newer success.
Observation/history/inbox completion remains atomic; failures retain the last
confirmed provider decision and metadata. No financial/badge projection is added.

All live decision GET entry points share `DiditDecisionBudget` when enabled,
including manual refresh, webhooks and reconciliation. The starting budget is
120/minute (clamped below the provider's generic ceiling), protected by a cache
lock and scoped to a non-reversible credential fingerprint. Provider 429 responses
establish a global pause using numeric `Retry-After` (safe fallback 60 seconds).
A bounded lock wait preserves the pause through ordinary budget-lock contention;
a later shorter pause cannot truncate it. JSON start/refresh deferrals retain
the API error envelope and forward `Retry-After` to the caller.
Background work defers with jitter
without misclassifying the account or consuming an observation-failure retry.
This follows Didit's [rate-limit/backfill guidance](https://docs.didit.me/integration/rate-limiting).
These guards affect decision GETs only; existing create/refund retry semantics
are unchanged, and with the new flag off existing request behaviour is unchanged.

Preflight requires live provider configuration, a durable queue (not sync/null),
and a shared provider-budget store. `reconciliation.cache_store` in
`config/identity-verification.php` explicitly defaults to `redis`: counters,
429 pauses and locks all use that store, independently of application
`CACHE_STORE` and `cache.limiter`. No production environment setting is changed.
An explicitly selected database store must still use independent connections
for both counters and locks, not the account transaction's default connection.
Otherwise budget increments and 429 pauses could roll back with a failed
observation. In-memory cache is allowed only in automated tests. Verify all
nodes share the same configured provider-budget cache, queues are
consumed, worker visibility/retry settings exceed the 60-second job timeout,
and all verification migrations are applied before an authorized activation.

Operational attempt fields are private: next due time, lease token/expiry,
consecutive failure count and controlled last-error code. Queue/decision/worker
failures release the lease and use exponential backoff with jitter, capped at
one hour. After five consecutive failures the attempt is paused with
`retries_exhausted` rather than endlessly resubmitted. A successful authenticated
manual/webhook observation re-arms it. Operators must investigate paused attempts
and failed jobs before explicitly retrying/resetting operational state; no
automatic mass reset or operational UI is introduced. Delayed failure callbacks
cannot modify a replaced/cleared lease. Raw exceptions/reports are not persisted.

`--dry-run` counts due work only after the flag and preflight checks pass; it does
not lease, dispatch, or call Didit. This is not a legacy-credit backfill: credits
without attempt records and uncertain creates without any session/inbox reference
still require separately reviewed investigation. Migration rollback removes only
operational fields/index; disable and drain workers before any later rollback.

Matching, account/badge eligibility enforcement, client changes and production
activation remain separate review checkpoints. Regression tests cover disabled
gates, cadence/selection, bounded dispatch, lease replay/recovery, inbox catch-up,
rollback, shared budget/429 pauses, independent-cache transaction behaviour,
deletion guards, unchanged badges/entitlements, and migration upgrade/rollback.

The worker does **not** use the webhook's announced status as its decision. It
does not write extracted claims, matching fields, user profile fields, bindings,
credit statuses or financial ledger events. It retains only the lifecycle
metadata allowlist described above. Its only credit update is attaching
a confirmed session/validated URL to a still-creating reservation after an
uncertain create. It never restores a refunded credit or grants a badge.

## Security and delivery contract

The implementation follows Didit's [webhook signing/event contract](https://docs.didit.me/integration/webhooks)
and [authenticated decision API](https://docs.didit.me/sessions-api/retrieve-session):

- Prefer HMAC-SHA256 `X-Signature-V2`, preserving Unicode, JSON objects and array
  order with recursively string-sorted keys. Raw-byte `X-Signature` is a fallback.
  The matching `-Previous` headers support destination-secret rotation. The
  deprecated envelope-only `X-Signature-Simple` is never accepted.
- Require the signed integer body timestamp to match `X-Timestamp` and be within
  five minutes. Deduplicate on stable `event_id`, not the dispatch timestamp.
- Subscribe to `status.updated` and `data.updated`; always fetch current state.

Additional application guards:

- 1 MiB body limit, JSON-only parsing with bounded depth, configurable per-IP
  route throttling (1,200/minute by default),
  server-side feature flag, expected live application, pinned attempt workflow,
  individual-session kind, and session/opaque attempt correlation.
- No email-based lookup, account creation, cross-account session adoption, or
  fallback from sandbox into live. Unknown/permanently deleted attempts and
  console test deliveries are ignored. During scheduled/soft-deletion grace,
  minimal correlated inbox candidates are retained for erasure; the worker still
  skips identity observations. Signed incorrectly bound events are rejected.
- A session not yet attached may be recovered only for an existing create
  reservation, and only after authenticated decision validation. A reference
  already attached to the attempt/credit cannot be replaced.
- Duplicate IDs with conflicting immutable metadata return 409. Strictly older
  event record-update times are ignored. Equal-time events still fetch current
  state. Fetch + apply are serialized by account locks, not arrival order.
- Request payloads, files, headers and URL query strings for this route are
  stripped from Nightwatch's telemetry copy, without mutating signed raw bytes.
  Inbox rows contain no raw body, decision, photos, credentials or identity
  claims. Failed jobs record only controlled error codes and the inbox ID.

`provider_updated_at` is the triggering event's record-update watermark, not a
provider revision inferred from session creation time. Unknown future provider
statuses are stored verbatim but do not authorize anything. A transient error,
404 or binding mismatch during observation is retried, not converted into a
decline. Five job attempts use 30/60/300/900-second backoff; exhaustion leaves a
pending inbox record and a failed job for operator review/retry.

Overload responses use 503, the existing API error envelope and `Retry-After`,
not 429: Didit does not retry ordinary 4xx webhook responses. The budget is
server-configurable via `DIDIT_WEBHOOK_RATE_LIMIT`; tune it to receiver capacity.
This is bounded backpressure, not a guarantee against sustained overload beyond
Didit's finite retry window. No WAF/provider configuration is changed here.

## Uncertain session creation

Didit documents reuse of a pending session for the same workflow/vendor pair.
This checkpoint still conservatively pauses after a timed-out or ambiguous POST:
another start returns
`identity_verification_session_confirmation_pending` rather than POSTing again.
A valid correlated webhook can recover the session and its safe `session_url`;
the user's next start revalidates it without creating another session.

Explicit create refusals with no returned session reference (400/401/402/403/
404/405/415/422/429) release only the create-intent marker in a separate locked
transaction. A retry uses the same credit, attempt UUID, consent and workflow,
without new credit/ledger entries. A provider 429 surfaces as 503 with its
`Retry-After` (bounded/fallback delay), not as an end-user authentication error.
408/409, 5xx, connection failures and malformed successful responses remain
ambiguous. Never clear an intent after a session/inbox candidate was recorded,
or restore a concurrently revoked credit. No automatic outbound retry is added.

If no webhook arrives (or the process stops after reserving intent but before
POST), the reservation needs operator investigation in Didit. Do not clear the
marker blindly or sell another credit as a recovery mechanism. Checkpoint 3 can
reconcile known session/inbox references when enabled, but adds no automatic
search for unreferenced sessions, session creation, or operational UI.

## Account deletion

Permanent deletion erases the distinct union of legacy credit session references
and attempt references. Inbox-only candidates are also covered, but authenticated
decision lookup must first confirm ownership before DELETE. A provider 404 for
such a candidate means it is already gone; outages/mismatches retain all local
pointers and the account for investigation/retry. New inbox records cascade with
their account/attempt. A delayed job cannot recreate them after deletion.

## Configuration and rollout — not performed

New server-only placeholders in `.env.example`:

```dotenv
DIDIT_LIVE_APPLICATION_ID=""
DIDIT_WEBHOOKS_ENABLED=false
DIDIT_WEBHOOK_SECRET=""
DIDIT_WEBHOOK_RATE_LIMIT=1200
```

Existing `DIDIT_LIVE_API_KEY` / `DIDIT_LIVE_WORKFLOW_ID` remain server-only and
separate from sandbox. No credentials or ignored `.env` values are changed.

After review, an authorized rollout must apply the migration, install the
destination-specific signing secret/application ID, use a durable queue
connection (database/Redis/SQS/Beanstalkd, not sync/null), and run its worker.
Keep this endpoint on the queue the deployment actually consumes; this change
uses the existing connection/default queue rather than adding a Horizon queue.
Register only the two supported events and enable the flag after those checks.

Stopping new verification sales does not stop already-authorized observations;
the webhook flag is independent. This checkpoint changes live session
bookkeeping when deployed, but does not switch badges to the new model. Existing
approvals are not backfilled. Treat existing checks without a matching attempt
as a separate migration/reconciliation review, not evidence to invent locally.

Monitor pending inbox/failed-job records. Retry failed jobs using the existing
queue tooling after resolving their cause; dispatch-failure inbox records can be
explicitly requeued by an operator with `ProcessDiditWebhook` and their row ID.
Checkpoint 3 adds disabled-by-default scheduled catch-up as described above;
neither runtime catch-up nor production destination registration is performed here.

## Tests and next checkpoint

Regression tests cover raw/V2 signatures, Unicode/empty-map canonicalization,
rotation, timestamp replay, payload limits, binding checks, durable dispatch,
duplicate/out-of-order events, current decision validation, retry/rollback,
status-only data corrections, uncertain-create recovery, erasure and late jobs,
payment reversal and unchanged badges, and telemetry redaction. Provider calls
use synthetic fixtures; no real documents or purchases.

Next: review checkpoint 3 before any activation, account-level revocation/expiry
enforcement, identity matching or client presentation. No merge, deployment,
console mutation or build is part of this work.
