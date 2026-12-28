# ID verification: current check and lifecycle — disabled API checkpoint

This records the lifecycle checkpoint merged in #111. The follow-up
[effective eligibility integration](identity-verification-effective-eligibility.md)
adds read-time binding/fingerprint checks and private observation-revision
fences. All rollout switches remain disabled.

The purpose is to connect an account to its current Didit check, compare its
identity, and maintain a private state for that connection. This is not another
user-facing feature and does not activate the ID badge.

Every writer in this checkpoint is gated by the existing
`IDENTITY_VERIFICATION_MATCHING_ENABLED=false`. No additional rollout switch is
introduced. `IDENTITY_VERIFICATION_ENFORCEMENT_ENABLED=false` and
`DIDIT_RECONCILIATION_ENABLED=false` also remain unchanged. Tests enable matching
only inside disposable test applications with synthetic provider responses.
No client, route, Filament, scheduler, production flag, or badge-reader changes.
Turning matching off pauses these writers; it does not erase bindings/history
or restore an old approval. Badge-reader rollout/rollback remains independent
and must not be enabled before its separate integration review.

## How the pieces connect

1. The existing authenticated decision GET validates account/attempt/session,
   environment and recorded workflow. Webhook contents are not identity claims.
2. The attempt, minimal encrypted evidence and authenticated status history are
   recorded first. An actual GET establishes authenticated history even if an
   imported raw status already has the same string.
3. The lifecycle selects the current attempt and runs the existing policy-v1
   matcher on that selection. It never picks the document that happens to match.
4. The private binding state and minimal transition audit are committed in the
   same transaction as the observation and webhook completion. Manual wallet
   projection remains in its existing outer transaction. Any failed audit rolls
   the entire transaction back.

There is still one binding per account, enforced by the database. Account-row
locks serialize observation, profile, deletion-state and credit evaluation.
Remaining locks follow user → credit → attempt → binding. Provider GETs remain
bounded/serialized by the existing sync service. Matching/lifecycle evaluation
does not make another HTTP call or spend a credit.

## Which attempt is current

- Only live Didit attempts with recorded authenticated observations are automatic
  candidates. `legacy_import` history, arbitrary stored claims, raw status or an
  approval timestamp alone cannot establish an authenticated identity.
- Prefer the newest established attempt: authenticated approval or identity
  expiry (`Kyc Expired`). Preserve that basis even if later withdrawn, pending,
  unknown, financially revoked or unmatched. Do not filter to currently eligible
  checks and thereby restore an older approval.
- Order by local attempt creation time, then ID. Callback time, first observed
  approval time and matching success do not determine recency.
- An unfinished separate renewal does not displace an established current check.
  A newer established renewal can replace it; missing/ambiguous identity then
  remains pending rather than falling back to the old matched check.
- Without an established basis, the newest observed check can be pending.
  Selection never moves backward from a newer explicit binding to an older
  attempt, even when that older approval arrives late.
- Old callbacks do not reevaluate or alter an already-selected newer binding.
  If matching was previously disabled and there is no current selection, a
  lifecycle-triggering observation can select the newest stored authenticated
  basis. That is not a new provider observation of that candidate: activation
  still requires its existing correlated approval and freshly compared evidence.
- Unresolved approved legacy credits without an attempt are not bound to an
  unfinished renewal or silently imported. A genuinely authenticated new check
  can establish its own modern binding. Legacy migration remains separate.

## Internal states, not public badge responses

| Situation | Private binding state |
| --- | --- |
| Approved, correlated, eligible credit, full current profile match | `active` |
| Initial unfinished/declined/incomplete/unknown check | `pending` |
| Initial approved check with missing or ambiguous identity | `pending` |
| Current check loses profile agreement after activation | `suspended` |
| Previously established check goes into review/incomplete/unknown | `suspended` |
| Approval is withdrawn | `revoked` |
| Authenticated identity expiry | `expired` |
| An explicit account binding deadline has elapsed | `expired` |
| Credit is revoked | `revoked` |
| Account is deleted/deletion-requested or correlation is invalid | `suspended` |

Activation requires current policy version and account-specific keyed profile
fingerprint, not merely `match_status=matched`. Profile evaluation reads current
account values; an old model/relation or stale fingerprint cannot establish a
new active state. The stored status/decision must agree with the latest
authenticated observation; rewriting a raw provider status cannot restore an
approval. Reapproval can recover a lifecycle-owned provider suspension,
withdrawal or expiry only after genuine profile agreement and financial checks.

Provider link TTL and document expiration remain metadata. No renewal period,
document-expiry enforcement policy or provider-outage TTL is invented. An
explicit binding `valid_until` is honored and never cleared by same-attempt
reapproval; a new selected check does not inherit the old check's deadline.
Failed provider requests preserve the last confirmed observation and state.

## Manual holds and financial boundaries

Private lifecycle policy/status markers distinguish automatic transitions from
existing or externally changed negative states. A manual suspended/revoked/
expired binding is not automatically cleared, adopted or bypassed by renewal.
Unknown local states are not reinterpreted. Profile matching can be invalidated
or refreshed without lifting the hold. A future manual-review/release operation
must explicitly record its authority; no release endpoint or UI is added here.

Actual financial credit revocation is sticky for that attempt, including across
deletion cancellation, later provider reapproval or an externally restored
credit-status string. It does not restore money/credits. A genuinely newer
eligible check can establish its own binding without restoring the old credit.

The existing Stripe/store refund policy is unchanged: unused/in-flight credits
are revoked; completed checks are not newly revoked by this checkpoint. The
existing bulk revocation writers now lock the actual credit owner's account
before updating and notify the lifecycle in the same transaction. A gifted
credit affects its recipient's binding, not the buyer's. Sandbox credit updates
never enter the live lifecycle. No additional payment/provider calls are made.

## Profiles, account deletion and private history

Compared profile edits invalidate matching and suspend an active binding before
recomparison. A comparison failure leaves it unchecked/non-active. Reverting to
genuine agreement may recover an automatic suspension without another Didit
call, but never clears manual holds or financial revocation. Address, country,
optional father name, education and unrelated changes do not affect matching.
Deletion requests and soft-deletion suspend the existing binding; cancellation/
restoration reevaluates the same check without selecting another one.

Direct SQL/bulk profile updates bypass Eloquent hooks. Their writers must invoke
reevaluation; future effective-eligibility reads must independently check the
current profile fingerprint and validity rather than trust stored `active`.
That badge/eligibility integration remains the next review checkpoint.

The additive migration leaves old rows unowned (nullable lifecycle markers) and
creates a private, application-level append-only transition table. It records
selection IDs, states, matching/lifecycle policy versions, controlled reason
codes, source and observation time. No name, date of birth, identity fingerprint,
document number, report or image is copied into the audit. Identical refreshes
update evaluation freshness without duplicating transition history. History is
erased by account/binding cascade; references to separately removed attempts
become null. Existing serialization allowlists expose no new metadata/history.

## Review boundary

Regression tests cover initial selection, renewal/late-event ordering,
first-observed expiry, manual and financial holds, reapproval, current-profile
checks, account states, private/idempotent audits, atomic rollback, disabled
behavior, unchanged API badge responses, Stripe/native gifted-credit revocation,
and safe migration/rollback.

This checkpoint does not authorize application database migrations, real
provider requests, flag activation, merges, deployments or builds.
After reviewing this service, the remaining API step is to connect binding and
fresh fingerprint checks to effective eligibility, still staged separately.
