# Sign in with Apple: account-deletion revocation

## Deployment

Deploy the API, Next.js and mobile changes together. Apple login now requires
`authorization_code` alongside the signed identity `token`; Google is unchanged.

1. Set server-only `APPLE_TEAM_ID`, `APPLE_KEY_ID`, and either `APPLE_PRIVATE_KEY`
   (the Sign in with Apple `.p8` contents) or `APPLE_PRIVATE_KEY_PATH` (an absolute
   path to a readable key file outside the repository, e.g.
   `/run/secrets/apple-sign-in.p8`). Inline key text takes precedence; literal
   `\n` escapes or real newlines work. A file-backed key must remain available
   to both the API and queue-worker users. Restrict filesystem access, keep a
   secure backup, and never commit the `.p8` file or its contents to Git.
   Secrets are signed on demand separately for each configured client ID, so
   there is no manually generated JWT to expire during the deletion grace period.
2. Keep `APPLE_CLIENT_ID` equal to the native bundle ID and `APPLE_WEB_CLIENT_ID`
   equal to the web Services ID. The key must authorize the associated primary
   App ID. Set `APPLE_REDIRECT_URI` to the exact web popup redirect URI, currently
   `https://www.e-syrians.com` (no trailing slash). Register it with Apple.
3. Run the new migration (`php artisan migrate --force`) during deployment,
   refresh cached configuration and restart long-running workers/Octane.
   Do not run migrations against an unintended database.
4. Keep `APP_KEY` secure and stable: refresh tokens use Laravel's encrypted cast.
   Preserve previous encryption keys when rotating it.
5. Run the daily scheduler/queue for `HardDeleteExpiredAccountsJob` and alert on
   its errors. Revocation failures retain the account and encrypted token; the
   next daily sweep retries. Apple returns 200 for already-invalid tokens too.

## Behavior

The server verifies both identity tokens (the client token and Apple's token
exchange response) and requires matching subject/client ID before retaining the
refresh token. A client cannot supply the audience used for exchange. Tokens
are hidden from model serialization and are never returned to clients. Native
and web grants are stored separately; every distinct refresh token is retained,
including repeat logins, rather than assuming that revoking the newest token
also revokes all older sessions. All are revoked at permanent deletion,
before local data is removed. Scheduling/cancelling deletion does not revoke them.

Do not enable raw request/response body logging for Apple's `/auth/token` or
`/auth/revoke`, or for `/users/login/social`. Redact `authorization_code`,
`refresh_token`, `client_secret`, and `token` in any proxy/APM tooling.

## Existing accounts

Apple grants created before this change cannot be reconstructed from an identity
token. Their next successful Apple sign-in saves a revocable grant automatically.
**Do not prevent account deletion just because a legacy grant is missing.** The
deletion service logs this condition without tokens and still deletes local data.
Both deletion screens include a note directing affected users to Apple Account
settings. Until all existing Apple users have signed in again, direct legacy users to
[stop using Sign in with Apple for E-Syrians](https://support.apple.com/102571)
after permanent deletion. This fallback is not a substitute for collecting codes
on every new Apple sign-in.

## Legacy soft-deleted accounts and email reuse

The daily deletion job includes active and soft-deleted accounts with an expired
`deletion_scheduled_for`. For a legacy soft-deleted account **without** that
deadline, potential eligibility starts 15 days after `deleted_at`, using the same
`AccountDeletionService::GRACE_DAYS` as self-service deletion. An explicit future
deadline always takes precedence, even if the soft-deletion date is older.
Active accounts without a deadline are not eligible.

Legacy execution is **off by default**. It requires the separately approved
`ACCOUNT_DELETION_LEGACY_SWEEP_ENABLED=true` setting. Explicit scheduled requests
continue normally with this flag off. The flag does not change the read-only
preview: it includes the potential legacy cohort and prints the execution state.

Every candidate is locked and checked again inside its own transaction before
cleanup. A cancellation, restoration or postponed deadline committed before that
check prevents deletion. Apple revocation, Didit session erasure and the existing
local cleanup apply to legacy rows too. Provider/local failures retain the row
for retry; the job continues with other eligible users.

The email remains reserved while its user row exists, including throughout soft
deletion. Only successful permanent deletion releases it. A later registration
creates a new account; social login does not restore or reuse the deleted account.

Before a future production rollout, review retention policy, backups and the
eligible legacy cohort before opting in to legacy cleanup. The read-only command
`php artisan accounts:preview-deletions` prints aggregate scheduled/legacy counts,
with no emails, provider requests or deletion side effects. It does not change
the scheduler or run the cleanup job. Do not run a production cleanup or deploy
this behavior without the separate rollout approval.

## Poll retention during permanent deletion (API review)

Permanent deletion withdraws the account's raw votes and reactions, removes its
saved lists/entries, credentials, database sessions and reset tokens, and clears
poll/option authorship. Published polls are retained. An active authored poll
keeps its original deadline and everybody else's ballots; it does not close early
and deletion does not create a snapshot. At expiry the normal lifecycle command
captures the result. A finalized poll retains its immutable aggregate snapshot
even when a source ballot is removed. Its aggregate cannot then be fully recounted
from the remaining ballots. Feature-request deletion behavior is unchanged.

If an expired poll still has this user's ballots but no final snapshot, erasure
defers before external provider calls. The independent finalizer must run first;
the next deletion attempt can proceed. Transactions use actor-then-poll locking
to serialize deletion with incoming poll creation/votes/reactions. Admin single
and bulk permanent-delete actions use the same cleanup service.

Poll and option authors become nullable references. Public responses return a
localized `Deleted user` object (`is_deleted: true`, null UUID/avatar/profile
fields), not a synthetic login account. Existing public users gain the additive
`is_deleted: false` flag. Authenticated account/session resources are unchanged.
Reusing the released email gives a new account no old ownership. Private and
hidden polls stay private/hidden, including for anonymous requests.

Deleting a saved list must not make a restricted poll public. Before removing
the creator's list, its email/national-ID lookup hashes are copied to hidden
`polls.retained_audience` access rules. Matching stays typed; raw contacts, list
names, owner IDs and resolved member IDs are not copied. Empty/soft-deleted lists
fail closed. These are **pseudonymous access rules, not anonymized data** and are
never exposed in API/model serialization. Clients receive the compatible
invite-only summary. Demographic and result-reveal rules continue to apply.

Avatar erasure failures retain the account/pointer for retry; an already absent
file is successful erasure. SQL rollback cannot undo successful provider calls,
so erasure must remain idempotent. Poll reaction/audience caches are invalidated.
The nullable-authorship/access-rule migration must precede this code's use.
Rollback refuses to invent authors or discard retained access rules. No migration
or real-user cleanup has been run for this review.

### Remaining retention/rollout considerations

This is not a claim that all personal-data copies are erased. Historical BigQuery
exports (including profile-change payloads and vote IP/user-agent data), backups,
payment records and moderation evidence need a separately reviewed retention and
erasure policy. Delayed vote-export jobs skip an absent or pending-deletion
account; this cannot erase historical exports or provide atomicity with an external
warehouse. Existing payment/moderation rows may survive with a null user reference.
Retained poll questions/options are public content and can contain personal text.
The accompanying web/mobile patches handle nullable/deleted public authors,
hide unavailable author/profile and block actions, and disclose poll/result
retention rather than promising to delete authored polls. Their runtime tests
cover deleted/null references and localized warnings. These client changes are
awaiting review and release; device/browser end-to-end checks remain
a pre-rollout step. No deployment, build or production cleanup has been run.

### Release order (requires separate approval)

1. Review the API patch and run the nullable-authorship/access-rule migration
   before enabling the new deletion service in that environment.
2. Release the matching web/mobile rendering and deletion disclosures. Verify
   a retained poll renders as `Deleted user`, has no author profile link, and
   still supports voting and paginated surviving voters where permitted.
3. In non-production, schedule/cancel deletion, then complete an expired request
   and confirm email reuse, provider erasure retries, live vote withdrawal, and
   unchanged finalized results. Never shorten a real user's grace period.
4. Preview the legacy cohort with `accounts:preview-deletions`. Keep
   `ACCOUNT_DELETION_LEGACY_SWEEP_ENABLED=false` until the cohort, retention
   implications and production cleanup are explicitly approved.

## Verification before store submission

- Configure the real server credentials before deploying the API requirement.
- Use a dedicated test Apple account, not a real user's account.
- Check native first/repeat sign-in, web popup sign-in and pending-account login.
- Verify the database token is encrypted and absent from API responses/logs.
- Schedule and cancel deletion: the Apple grant remains usable.
- In a controlled non-production test, expire the grace period and run the
  deletion job: Apple authorization and local data are removed.
- Simulate Apple failure: account/token remain and deletion succeeds on retry.

Automated tests use locally signed fake identity tokens and HTTP fakes only;
they do not revoke real Apple authorizations. This change does not implement
Apple's separate server-to-server account-change notification endpoint.

References: [token validation](https://developer.apple.com/documentation/signinwithapplerestapi/generate-and-validate-tokens),
[token revocation](https://developer.apple.com/documentation/signinwithapplerestapi/revoke-tokens),
[TN3194](https://developer.apple.com/documentation/technotes/tn3194-handling-account-deletions-and-revoking-tokens-for-sign-in-with-apple).
