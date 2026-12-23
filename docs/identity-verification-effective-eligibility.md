# Effective ID eligibility — disabled API integration checkpoint

This connects the current-check lifecycle from #111 to the existing API
identity booleans/badges. It does not activate verification or change clients.
Matching, enforcement and reconciliation remain **false** locally and in shipped
defaults. No application database migration, provider request, backfill, merge,
deployment or mobile build is performed as part of this local review checkpoint.

## One read-only decision

`IdentityVerificationEligibility::evaluate()` and `evaluateMany()` now mean
effective identity eligibility, not merely provider approval. They require:

1. A live account that is not deleted, deletion-requested or scheduled for deletion.
2. Its explicitly selected, internally active binding; no read selects, creates,
   activates, repairs or falls back to another binding.
3. The current lifecycle policy and active lifecycle marker, with no manual
   negative state, financial revocation, or elapsed explicit binding deadline.
4. A correlated live Didit attempt, recorded approval, and matching latest
   authenticated provider status/decision. Unknown/import-only/unconfirmed data
   is not approval. First-observed identity expiry still establishes a negative
   basis even when the preceding approval was never observed locally.
5. A matched result under the current matching policy, complete account identity
   fields and an account-specific keyed fingerprint matching fresh persisted
   names and birth date, not a caller's stale model/relations.
6. Available, pinned document-evidence metadata and a stored minimal encrypted
   claim set. Public reads do not retrieve or decrypt that claim set.
7. Matching/evidence revisions covering the current observation, with coherent
   match/evaluation timestamps. A raw `active` or `matched` string is insufficient.

Missing, ambiguous, stale, suspended, revoked or expired proof returns false.
Malformed private casts fail closed per account without breaking an author list.
Database query failures still propagate; there is no error-to-approval fallback.
Provider/document dates remain metadata: no new TTL, document-expiry policy or
outage grace period is invented. Failed GETs do not advance observations and do
not change the last confirmed result. Community permissions remain independent.

## Observation revision fence

Timestamp equality cannot distinguish two successful GETs in the same second.
The additive migration introduces private fields:

- Attempt `decision_revision`: incremented once for each successful authenticated
  shared-sync observation, under existing account/credit/attempt locks. Failed,
  ignored or duplicate already-processed webhook events do not advance it.
- Attempt `identity_evidence_revision`: set only when the matching-enabled path
  extracts the approved decision's minimal document evidence.
- Binding `matched_decision_revision`: records the revision of the stored
  evidence actually compared, not an assumed current provider observation.

All three must agree at a positive read. Observations continue to advance while
matching is paused, so an old match cannot approve a changed/unprocessed report,
even in the same second. Resuming matching and editing the profile cannot
relabel old stored evidence as current: a fresh authenticated evidence read and
comparison are required. Profile-only rechecks can still reuse evidence when no
new provider observation has superseded it.

The lifecycle uses the same fence before setting private active state. Repeated
unchanged successful observations can renew the proof without duplicating
transition audits. Revision fields are private; existing serialization
allowlists expose none of them. Existing rows receive no fabricated matching
revision: they need a real observation/evaluation to establish current proof.

This migration is a deployment prerequisite **even while enforcement is off**:
the existing decision-sync bookkeeping writes the observation revision regardless
of the matching/enforcement switches. Apply/review it before deploying this
code; it has only been exercised in disposable test databases here.

## Ordering, financial and legacy safeguards

The reader loads at most the explicit selection, newest authenticated established
check and newest attempt. A newer established check can make an older active
selection stale when matching/selection writes were paused. The reader denies
the stale selection rather than choosing the newer one or restoring an older
approval. An unfinished renewal and late callbacks on older attempts do not
invalidate a current selection merely because their callback time is newer.

Actual credit revocation and private revocation history for the selected attempt
remain vetoes even if raw credit/status strings were later restored. Reads never
restore funds, credits, matching or binding state. Refund policy is unchanged.

With enforcement **off**, `IdentityVerificationStatus` still uses the existing
credit-based API display, including legacy approvals, without reading these
proofs. With enforcement **on**, unresolved legacy approval has no matched-binding
exception. It remains unresolved/false, not silently imported or repaired.
Turning enforcement on would therefore change legacy badges: a read-only legacy
inventory, transition policy and explicit rollout approval are required first.
No production legacy account is changed by this checkpoint.

The explicit owner refresh endpoint now supports recovering an older approved
credit when matching or enforcement is enabled. It requires the original attempt
UUID and session reference. The shared authenticated Didit observation validates
the live environment, session, vendor correlation and configured workflow before
the transaction commits. It then applies the existing matching/lifecycle rules;
there is no legacy badge exception, free credit, bulk import or repair on a read.
Missing references require review instead of guessing. Historical creation order
is preserved so a late recovery cannot supersede a newer established check.
See [the review checkpoint](identity-verification-review-fixes.md).

Turning matching off pauses comparison/lifecycle writers, not the reader's
requirements. Turning enforcement off explicitly restores the old credit-based
display, which can show an old approval despite a modern withdrawal. That is an
operational rollback decision, never an automatic read-error fallback.

## Batching and API privacy

Single-account and list paths share the same evaluator. Each chunk of 100 users
uses five queries and hydrates at most three candidate attempts per account.
Latest authenticated observations and financial vetoes are bounded subqueries,
not per-author queries. Required profile fields are read into private fresh
account snapshots for HMAC comparison; no evidence payload is loaded/decrypted.

List preloading still attaches only the existing hidden, non-dirty boolean to
response models. It is a batch-read snapshot, not a cross-request cache. A later
preload/evaluation reads the database afresh. Existing owner/bootstrap/wallet,
public profile, author and first-registrant resource fields are unchanged. No
private evidence, fingerprint, revision, source node, reason or audit is exposed.

## Regression and review boundary

Tests cover proof completeness/version/state, current fingerprints and profile
edits, deadlines without invented expiry, financial/legacy vetoes, latest
authenticated assertions, coherent timestamps, same-second observation races,
paused/resumed writers, cached caller models, key changes, batch parity/privacy,
bounded reads, no read-side writes/network/dispatch, migration rollback and the
authenticated lifecycle → matching → existing API projection flow.

The next step after reviewing/merging this checkpoint is controlled staging
validation and rollout planning, not another client feature or automatic flag
activation. Migration readiness, legacy inventory and durable webhook/worker/
cache configuration must be checked before any separately authorized enablement.
