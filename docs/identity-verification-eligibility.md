# Identity eligibility — enforcement checkpoints 1–2 (disabled)

This records the provider/entitlement evaluator and API projections through
#109. The [effective eligibility integration](identity-verification-effective-eligibility.md)
supersedes that provider-only result and legacy display exception on the enabled
path by requiring a current matched binding. All three rollout switches remain
disabled; the existing disabled-path credit display is unchanged.

Checkpoint 1 introduced a read-only policy evaluator. Checkpoint 2 adds gated
API projections using that same policy, with enforcement disabled by default.
It builds on the model/decision metadata through API #107 and the reconciliation
checkpoint merged in API #108. Both configuration sections are retained; this
checkpoint does not enable enforcement or reconciliation.

`IdentityVerificationEligibility::evaluate(User)` returns an internal array:
`eligible`, the provider `decision` enum, a controlled `reason_code`, and the
selected local `attempt_id`. No name, identity evidence, provider reference or
raw report is returned. These fields are not added to API resources.

## What eligible means

The recorded provider decision and entitlement qualify for the next enforcement
step. This is **not** proof that the account profile matches the document, an
active binding, community verification, or permission to publish/vote. The
evaluator does not read identity claims, compare profiles, set match outcomes,
activate bindings, update their validity, or create any records.

## Selection and ordering

- Read the account and relationships afresh, rather than trusting cached models.
  Missing, soft-deleted or deletion-requested/scheduled accounts do not qualify.
- An existing explicit account binding pins the attempt. If its attempt no
  longer qualifies, do not fall back to another approval. Existing local
  suspended/revoked/expired binding states veto provider eligibility; the
  evaluator cannot clear those states or activate a pending binding.
- Without a binding, choose the newest live Didit attempt that has recorded
  approval (`approved_at` is non-null) or an authenticated identity-expiry audit
  observation, even if it is now withdrawn, pending or expired. The first
  observed decision may already be `Kyc Expired`; no approval timestamp is
  invented. Retain that expiry evidence through later reversible decisions and
  unfinished renewals so they cannot restore an older approval.
  Use stable local creation order, breaking ties by ID, not first approval time,
  provider event time or last refresh time. A delayed approval of an older
  attempt must not replace a newer established verification.
- A separate attempt that has never been approved does not replace that basis.
  A newly approved renewal can become the basis when no binding pins another
  attempt. Old callbacks cannot subsequently displace it.
- If there is no established basis, flag an approved legacy credit without an
  attempt as `legacy_approval_unresolved`, including during an unfinished
  renewal. Otherwise evaluate the newest live attempt, or return `no_attempt`.
  No legacy record is imported or rewritten. A legacy approval cannot mask an
  established modern withdrawal or confirmed identity expiry. An unobserved raw
  status and unreviewed legacy-import history are not authenticated expiry
  evidence. The compatibility bridge below preserves only
  the pre-existing display while leaving the evaluator result unresolved.

## Decision and entitlement rules

Require a recorded authenticated observation (`last_synced_at`), the same
account's live credit, matching opaque attempt and session references, and a
recorded workflow. An approval also needs its recorded first approval time.
Malformed/missing correlation fails closed rather than selecting an older result.

Only the exact provider decision `Approved` can qualify. Existing provider
classifications distinguish pending, suspended after approval, declined,
withdrawn, expired identity, incomplete session, and unknown statuses.

The credit must represent a spent/reserved check, not an available/unknown
entitlement. Financially revoked credits always fail, including after provider
reapproval. Other terminal wallet statuses do not override a new authenticated
approval; provider decision and the existing financial projection are separate.
No credit, payment, gift, refund, or financial event is created or restored.

No TTL is invented from approval age, `provider_expires_at`, document date or
missing metadata. `Kyc Expired` is the authoritative provider expiry decision;
link `Expired`/`Abandoned` means incomplete, not expired identity. A failed GET
does not change the stored decision, so the evaluator preserves last-confirmed
eligibility without issuing another GET or inventing an outage grace period.

## Boundaries and follow-up

`IDENTITY_VERIFICATION_ENFORCEMENT_ENABLED=false` is the default in configuration
and `.env.example`. The same non-secret false flag is present locally for
environment-key parity; credentials remain untouched. An absent setting also
means disabled. Reconciliation is independent and stays disabled. Turning
enforcement off returns to the previous credit-based display without a backfill
or destructive rollback. No production activation is part of this checkpoint.

When explicitly enabled, `IdentityVerificationStatus` projects existing fields
only: `id_verification_approved`, `verification_badge`, and wallet
`account_approved`. This covers account/bootstrap, public profile, poll and
feature-request authors, and first registrants. My Polls preserves its original
null-author response: loading and serializing the owner's full resource for
each row would add redundant aggregate queries even with enforcement off.
It does not change
community verification, permissions, profile matching, credits, or wallet history.

The evaluator's legacy result remains `eligible=false` / unresolved. The API
compatibility bridge deliberately preserves the existing legacy approval display
only for that exact reason code. This is not a fabricated provider observation
or matching result. A known modern withdrawal/expiry, negative binding, bad
correlation, or pending deletion is never overridden by a legacy credit. Review
the legacy transition policy separately before any activation or backfill.

Single reads and lists share `evaluateMany()`. In chunks of 100 distinct IDs,
it performs at most five queries and loads only the explicit binding's attempt,
the newest established attempt (approval or authenticated expiry), and the newest
live attempt per user.
It selects minimal operational fields, not identity evidence or provider URLs.
List readers preload only a hidden, non-dirty boolean on their response models;
no attempt IDs, decisions or reason codes enter serialization. There is no
global/request-wide decision cache. Each preload is a fresh read, and no
projection is retained across later HTTP requests.

Regression coverage exercises status interpretation, selection/renewal ordering,
negative binding and financial vetoes, strict correlation, live/sandbox isolation,
legacy ambiguity, stale model/deletion handling, outage preservation, and no
writes, network calls or dispatches from evaluation. Additional tests cover gated
API parity, legacy compatibility, immediate rollback, private-field serialization,
single/batch parity, bounded candidate/query counts and large-batch chunking.
Existing API badge/wallet responses remain unchanged while disabled; community
participation gates are unchanged in both modes. End-to-end regression tests
also run the existing authenticated manual-refresh endpoint and webhook
processor through withdrawal, reapproval, expiry and resubmission. Duplicate and
stale events cannot re-grant the badge; a failed provider GET preserves the last
confirmed API result. These tests do not change the shared sync writer.
Regression tests also cap total queries for a 25-poll My Polls page in both
modes, and cover first-observed identity expiry without any local approval,
subsequent unfinished renewal/resubmission, and eventual successful renewal.

The local `DIDIT_RECONCILIATION_ENABLED` flag stays false. No scheduler, worker,
live provider call, application DB migration, backfill, client/Filament change, merge,
deployment or build is performed. Tests run against disposable test databases
with provider HTTP responses mocked.

Before a separately authorized activation, review the API projection and legacy
compatibility, apply the prerequisite model/metadata migrations, inspect legacy
and uncorrelated records read-only, and verify fresh API responses in staging.
No production inventory or application migration has been performed here.
Reconciliation activation, backfills and matching remain separate checkpoints.

Rollback restores the previous credit-based display, which can re-display an
old approval despite a newer provider withdrawal. It is an explicit operational
decision, never an automatic fallback on a read/observation error. It does not
restore financial credits or matching/binding state.
