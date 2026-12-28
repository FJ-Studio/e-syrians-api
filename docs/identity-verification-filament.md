# Didit results — read-only Filament checkpoint

Administrators can open **Didit results** in the existing panel navigation or
the **Didit results** relation tab on a user's detail page. Each live attempt
has its own UUID-addressed details page. No application migration is required.

The view separates the exact Didit status and its interpretation from the
selected account binding, saved matching outcome/reasons and lifecycle state.
A provider approval is not presented as proof of effective account eligibility.
An older attempt never displays a binding selected for a different attempt.
Absent evidence, selections and observation times are explicitly labelled.

Expiry metadata, last successful sync, reconciliation failure count/error code,
paginated provider observation history and paginated webhook processing records
help diagnose decisions without opening a raw provider report. Expiry dates do
not introduce a new TTL or expiry policy. The per-user tab and both audit tables
are scoped by their owner relationship, not a browser-supplied account filter.

Only the existing minimal encrypted claims (given names, family name and birth
date) may appear in a collapsed administrator-only detail section. They are not
in list columns/search. Matching-disabled sessions may have no stored claims.
Full reports, identity-document numbers/images, biometrics, credentials,
fingerprints and reconciliation lease tokens are not shown or fetched. Existing
public/account API serialization allowlists are unchanged.

This checkpoint is observational: no create/edit/delete/restore/replicate or
replay/refresh/approve actions, no Didit request, no queue dispatch, no binding
selection, no matching, and no badge change. Both initial and subsequent
Livewire relation-manager requests are administrator-only. The existing grant
credit actions on the user page are unrelated and remain unchanged.

The successful production console test acknowledged the signed sample with
HTTP 204. Such tests deliberately create no attempt/inbox row; they therefore
do not appear as a saved identity result. End-to-end validation with a real
session and durable worker remains a separate rollout step.

Matching, enforcement and reconciliation stay disabled. This view and the
cache/Horizon changes are submitted together for review, not deployed by opening
the PR. The Forge reload hook still needs separately approved installation.
No client changes or production data updates are included.
