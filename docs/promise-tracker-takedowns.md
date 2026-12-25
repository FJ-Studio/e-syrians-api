# Promise Tracker — admin takedowns

Takedowns are separate from rejecting a private submission. They hide published material, preserve its editorial audit, and do not change whether a promise was fulfilled.

## API

Both actions require a signed-in, active admin and use the existing editorial reCAPTCHA and throttling.

- `POST /editorial/promises/{uuid}/unpublish`: use the published promise UUID, not the contribution UUID.
- `POST /editorial/promise-updates/{uuid}/unpublish`: use the published timeline update UUID.

Both take `{"expected_public_version": 4, "reason": "Remove material that should not be public."}` plus the usual reCAPTCHA token. For an update the version is the **parent promise's** public version, not the update's revision number. A successful response returns the affected UUIDs, the new public sequence number and the event. The reason is mandatory, stored privately, and not echoed. A stale version, an already removed item, or a parent that is no longer public returns `409 promise_publication_conflict`.

## Visibility and summaries

Unpublishing a promise suppresses its revisions and entire timeline from public reads. Unpublishing an update leaves the promise and unrelated updates public. It creates a permanent update takedown marker and closes its current visibility interval; all revisions of that update are excluded even when a public historical timeline is opened. An ordinary revision replacement still keeps the older version in the historical timeline.

The audit event, visibility change, and summary changes commit in one transaction. Earlier summaries of that promise are conservatively invalidated and their generated text cleared, since we cannot prove which older summaries repeat the removed material. Old refresh requests are cancelled. Only an update takedown records a new refresh request for the sanitized version. Neither route starts a worker or calls a provider.

Future guest endpoints should use the model public scopes and `PromisePublicVersion::timeline()`, never `timelineForAudit()`. Summary reads must use `PromiseSummary::publiclyDisplayable()`: the takedown boundary also hides older rows even if obsolete text was written late. A future worker should select `PromiseSummaryRefreshRequest::ready()` and call `withCurrentPublication()` for its final database write. This locks the same promise row as a takedown and refuses to save against a cancelled or superseded version. No guest routes, worker, restoration flow, deadline corrections or assessments are added in this slice.
