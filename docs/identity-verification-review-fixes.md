# Verification and iOS purchase fixes — local review checkpoint

Scope: API and mobile `main` only. These are source changes for review, not a
deployment, data repair, production configuration change, build or submission.
Promises work and all rollout/sales defaults are unchanged. Apple submission
must remain paused until the separately authorized device checks are complete.

## Earlier live approvals

- Account reads remain read-only. The owner summary adds `account_verification`
  with `state` (`verified`, `not_verified`, `sync_required`, `review_required`) and
  an optional owned `refresh_credit` UUID. No private evaluator details, names,
  birth dates, session IDs or document data are exposed.
- For an older approved credit, the existing POST `/{credit}/refresh` can recover
  its attempt when matching or enforcement is enabled. It authenticates the
  existing Didit session and original vendor UUID; it never creates a new remote
  session or charges/creates a credit. Failed correlation/provider calls roll
  back the attempt, history and binding together.
- The existing strict matching, withdrawal, expiry and manual-hold rules apply.
  An old approval is not sufficient by itself. Missing original references need
  review, and absent/mismatched provider evidence cannot grant a badge. If an old
  workflow differs from the configured live workflow, recovery fails closed.
- Original creation order is retained. Recovery is idempotent and cannot replace
  a newer verification merely because its import ran later.
- Mobile offers Refresh verification status and distinguishes a historical
  approved check from an account whose ID verification is actually complete.
  Successful live refresh also reloads the authenticated user/badge. Recovery of
  the real account remains available while using a TestFlight sandbox wallet.

## StoreKit access and the complete isolated flow

- `AppStoreSandboxService` no longer requires an individual reviewer allowlist.
  Both the global feature and iOS sandbox switches must be enabled, and the
  account must be active. This also covers reviewers who register another account.
- Access does not issue a credit: Apple receipt verification, account ownership,
  product/environment checks and reCAPTCHA remain mandatory for fulfillment.
  The developer-only sandbox route and its allowlist are unchanged.
- The normal screen uses the StoreKit-selected wallet consistently for purchase,
  credit selection, consent, Didit start/resume/refresh, and paginated history.
  Sandbox results and receipts never update live funds, account approval or
  public badges. No test buttons, claim actions or demo routes are reintroduced.
- Summary, mutations and receipt delivery reject a response from the wrong
  wallet. Account status, recovery and cache entries remain separate from the
  sandbox workflow.
- `store_availability` distinguishes an intentionally paused API sale from a
  store/runtime failure. Existing paid purchases remain recoverable while new
  sales are paused.

## Checks before a later rollout

1. Review these uncommitted API/mobile changes and regression tests.
2. Separately authorize deployment and controlled recovery of affected accounts.
   Do not manually set an approval flag or disable enforcement to hide the issue.
3. Once separately authorized, create a clean-main TestFlight candidate containing
   these mobile changes. Then complete an actual purchase → one credit → consent
   → Didit Sandbox → result → restart/history check with an ordinary active account
   and the reviewer account. Use no real identity documents in Sandbox. Confirm
   the real badge does not change. Mocked tests do not replace this device check;
   the existing installed binary does not contain these source fixes.
4. Before selling to App Store users, separately authorize
   `IDENTITY_STORE_IOS_ENABLED=true` and verify both cached configuration and
   long-running runtimes. The production switch was observed off; no source fix
   silently enables it. Verify product/agreements/territories in App Store Connect
   and the real purchase path before claiming live store availability.
5. Only after the full candidate flow and release readiness are verified,
   authorize review submission. No build or submission is part of this checkpoint.
