# Identity verification model — review checkpoint 1

This document records the boundary of API #104. The follow-up
[webhook checkpoint](identity-verification-webhooks.md) wires live attempt/session
bookkeeping and observation recording; its current behavior and review gates
are documented there. The inert-table statements below describe checkpoint 1.

This is an additive API persistence foundation. It does **not** enable Didit
webhooks, decision syncing, profile matching, new endpoints, a badge-policy
change, a backfill, or Filament/client changes. Existing credit/session handling
and `User::approvedIdentityChecks()` remain unchanged. No existing approval is
claimed to have been matched to an account profile.

## Separate responsibilities

| Record | Responsibility |
| --- | --- |
| Existing `identity_verification_credits` | Purchased/granted/gifted entitlement; existing payment and refund behavior stays intact. |
| New `identity_verification_attempts` | A live Didit attempt for the credit's recipient, provider references, exact provider status, observation timestamps, and minimal encrypted evidence. |
| New `identity_verification_status_changes` | Append-only observations with provider/observation times and source, independent from the financial credit ledger. |
| New `identity_verification_bindings` | One current account-to-attempt selection, local status, separate matching outcome, and evaluation/validity metadata. |

Accounts may have many attempts across their credits. A credit covers one check,
so `credit_id` is unique in attempts; transport retries must reuse that attempt
rather than allocate another one. No code spends credits or creates attempts yet.

## Ownership and environments

- Attempts reference only the live credit table and require `provider=didit` and
  `environment=live`. Sandbox wallets/results remain in their existing tables.
- Attempt creation validates that the credit belongs to the account. Ownership,
  the opaque attempt UUID, and already-attached session/workflow/application
  references cannot be reassigned through the model. References can be attached
  once after a reservation; session identifiers are unique.
- The binding's unique account key prevents two current bindings. A composite
  foreign key enforces that its selected attempt belongs to the same account,
  even for database writes that bypass Eloquent. Bindings cannot be transferred
  through the model; selecting another attempt for the same account is allowed.
- Changing an old attempt does not automatically select, activate, revoke, or
  expire the current binding. Later processing must explicitly apply ordering
  and current-attempt rules.

## Status and matching are not interchangeable

`provider_status` preserves Didit's exact string, including unknown future
statuses. There is no conversion of provider statuses into local statuses here.

Binding states: `pending`, `active`, `suspended`, `revoked`, `expired`.
Matching outcomes: `unchecked`, `missing_information`, `needs_review`, `matched`.
New bindings default to `pending` / `unchecked`, even for an approved attempt.
These are stored states, **not** an authorization or effective-badge evaluator.
Transition validation, activating a binding, comparing identities, fingerprint
generation, and enforcing validity are deliberately deferred to their reviewed
processing steps. No combination of these new fields grants a badge today.

`approved_at`, provider expiry, document expiry (a calendar date), and binding
`valid_until` are separate nullable fields. Null means no value has been recorded,
not proof of indefinite validity. No renewal duration, document-expiry policy,
or outage grace period has been selected or implemented.

`matching_policy_version`, `profile_fingerprint`, `matched_at`,
`last_evaluated_at`, and a private `reason_code` reserve the matching/audit
contract without implementing it. Fingerprints must eventually use a keyed
construction; no plain hashes of names, dates of birth, or document numbers.

## Evidence and serialization

`verified_identity` is an encrypted array with an enforced allowlist:
`given_names`, `family_name`, and `birth_date` (string or null). No raw document
number, document photo, biometric evidence, arbitrary decision report, or
provider credentials can be stored in that field through the model. Any
identifier-based comparison needs a separately reviewed minimal representation.

Models use explicit serialization allowlists. Private evidence, provider
references, account/credit identifiers, fingerprints and eager-loaded account
relations are omitted. No new data is added to public or account API resources.

Status observations reject model updates/deletes; database cascades still erase
them with their attempt/account. This is application-level append-only behavior,
not protection against direct SQL or administrator access.

## Deletion and rollout boundary

All new records cascade on permanent account deletion; soft deletion retains
them during the existing grace period. The migration only creates new empty
tables, and rollback drops only those tables. Existing credits/orders/approvals
are not rewritten or imported.

Before any production writer is enabled, integrate attempt reservation and
session attachment atomically with existing credit processing, extend provider
erasure to every recorded session (not only the old credit session pointer),
and reject late events for deleted accounts. These are required follow-ups,
not capabilities supplied by this schema. The new tables remain unused by the
current live flow until that integration is reviewed.

## Review and tests

Regression coverage includes recipient ownership, one attempt per credit,
multiple account attempts, live/sandbox isolation, immutable/unique references,
encrypted minimal evidence, safe serialization, exact provider statuses,
append-only history, one current binding and cross-account database constraints,
independence from old attempt updates and credit state, deletion cascades,
reversible migration, and unchanged existing approval/badge responses.

Next review: approve this model before implementing webhook ingestion, ongoing
syncing, or matching. No Didit console configuration, real provider calls,
production migration, cleanup, deployment, or mobile build is part of this step.
