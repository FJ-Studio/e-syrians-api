# Identity verification matching — policy v1 review checkpoint

This records the comparison checkpoint merged in #110. The follow-up
[binding lifecycle checkpoint](identity-verification-binding-lifecycle.md)
adds disabled selection and private state transitions; its current behavior
supersedes the selection/activation boundary described below. All three rollout
switches remain off; this is not an enabled verification rollout.

This API-only checkpoint implements conservative profile comparison, not badge
activation. `IDENTITY_VERIFICATION_MATCHING_ENABLED` defaults to **false**.
Enforcement and reconciliation also remain disabled. No clients, routes,
Filament UI, automatic binding selection, backfill, or production configuration
are changed. The migration has only been exercised in isolated test databases.

## Data flow and rollout boundary

When matching is explicitly enabled, the shared manual/webhook/reconciliation
decision-sync service extracts minimal identity claims from the **same
authenticated, session/attempt/workflow/environment-correlated GET** it already
performs. Webhook payloads only prompt that GET; they are never identity evidence.
There is no extra Didit request for matching or for a profile edit.

Only an overall `Approved` decision containing a single approved, structured
document result is eligible for extraction. Initial multiple results are
ambiguous; we never pick whichever matches. The selected document node is then
pinned, independently of its optional expiry date. If document-expiry processing
already selected a node, matching respects that selection. Later observations
cannot substitute another node or mix names and dates across results. Duplicate
results for the selected node are ambiguous. Wallet/lookup methods require a
separately reviewed mapping and currently need review.

Only `first_name`, `last_name`, and `date_of_birth` map to the existing encrypted
`given_names`, `family_name`, and `birth_date` allowlist. We do not store reports,
document numbers, images, biometrics, submitted hints, metadata, or MRZ fallback
values. A full-name-only result is incomplete; it is not split into guessed
fields. Current extraction does not have a documented, trusted bilingual alias
mapping, so cross-script names need review. A future alias mapping must establish
document provenance first, not use an inferred transliteration.

The new nullable source-node and evidence-status columns record provenance or
missing/invalid/ambiguous input. Existing approvals and old encrypted claims are
not automatically imported as trusted evidence. Originals remain unchanged.
Evidence and provenance are private and excluded from model/API serialization.

An observation records matching metadata **only if an explicit current binding
already selects that attempt**. It does not create, repoint, activate, suspend,
revoke, or expire a binding. Old-attempt callbacks cannot replace that selection.
Attempts without a selected binding can retain minimal evidence but do not
become matched account bindings. Selecting bindings and activating eligibility
remain a separate review checkpoint. The current eligibility evaluator is still
provider/entitlement-only; this checkpoint does not make matching an access gate.

## Comparison rules

Required: account `name`, `surname`, and full Gregorian `birth_date`. The optional
`middle_name` has inconsistent middle/father-name semantics, so it is neither
required nor concatenated into the given names under policy v1.

Names use NFC Unicode normalization, trimmed/collapsed whitespace, and Latin
case-insensitive comparison. Ordinary Arabic harakat U+064B–U+0652 and tatweel
are ignored in Arabic names. Hamza, maddah, Latin accents, actual letters,
compound-name spacing, token order, articles and patronymics are retained. We
do not fuzzy-match, sort tokens, accept a matching prefix, expand initials, remove
`Al`/`El`/`ال`/`bin`/`بن`, or infer transliterations. Invisible format/control
characters, unsupported/confusable scripts, mixed Arabic/Latin fields, initials,
invalid types/encoding and oversized input need review, even when repeated on
both sides. PHP intl/NFC support is required for automatic name matching; its
absence fails closed to review rather than using byte-only normalization.

Birth dates must be full, valid `YYYY-MM-DD` Gregorian calendar dates, compared
without timezone conversion. Arabic and Persian digits can be normalized.
Locale-dependent dates, timestamp conversions, two-digit years, inferred Hijri
conversions, impossible dates and future birthdays need review. Year-only or
year/month-only values are incomplete. January 1 is not assumed to be a
placeholder. No missing component is invented.

| Example (other required fields agree) | Outcome |
| --- | --- |
| `محمد` / `مُحَمَّد`, `Feras` / `FERAS` | `matched` |
| `أحمد` / `احمد`, `عبدالله` / `عبد الله` | `needs_review` |
| `Mohammed` / `Muhammad`, Arabic / Latin without trusted aliases | `needs_review` |
| `Feras` / `Feras Mohammad` | `needs_review`, not prefix matching |
| A different complete birthday | `needs_review` |
| Missing/partial required birthday, no other contradiction | `missing_information` |
| Missing optional father/middle name | Does not block agreement |

`matched` requires all required fields to agree, without unresolved ambiguity.
Invalid/ambiguous input or an explicit contradiction takes precedence over a
different missing field. `unchecked` means no suitable matching observation has
been recorded. These outcomes are not fraud findings, automatic rejection, a
new charge, or a community-verification decision. No profile is overwritten.

## Corrections, profile changes and audit metadata

A successful approved GET containing corrected, missing or ambiguous evidence
updates the private outcome; an HTTP failure or correlation failure rolls the
whole observation back and preserves the prior outcome. A non-approved provider
decision preserves historical identity agreement. Revocation/expiry/provider
eligibility still apply independently; historical agreement cannot reactivate a
revoked or expired binding.

Matching metadata includes policy version, private reason code, evaluation time,
match time, and an account-specific, domain-separated HMAC fingerprint keyed by
the application's encryption key. It is not a plain identity hash. Repeated
identical matches preserve the original match time; losing agreement clears it.

With matching enabled, Eloquent updates to `name`, `surname`, or `birth_date`
invalidate the old result before re-comparing stored minimal evidence. No
provider call is made. If re-comparison fails, the old match remains unchecked,
not stale-matched. Address/country, optional father name, education and unrelated
edits leave the result alone. Repointing a binding clears its old comparison
metadata. Direct SQL/bulk/query-builder writes bypass Eloquent events and must
explicitly invalidate/re-evaluate matching; any future eligibility gate must
also check the current profile fingerprint, not trust a stored status alone.

## Review and verification

Tests cover Unicode/Arabic/Latin normalization, retained letter distinctions,
compound names, transliteration, dates and missing data; authenticated extraction
and source pinning; private encrypted storage; selected-binding isolation;
provider errors and corrections; unchanged wallet/community/binding status;
profile edits, keyed fingerprints, disabled defaults and migration rollback.

No local application database migration, real Didit request, flag activation,
merge, deployment or mobile build is part of this checkpoint. Before enabling
matching, review this policy, migrate, verify PHP intl support, and decide the
separate binding selection/manual-review/activation workflow. Enforcement and
reconciliation require their own authorization and stay disabled.
