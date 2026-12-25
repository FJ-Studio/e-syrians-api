# Promise Tracker — Step 4 review and publication

This is the first Step 4 slice. It writes the approved public record, but does not add guest reads, a dashboard, or an AI worker.

## Editorial requests

Admins use the existing Sanctum/API envelope and reCAPTCHA protection. The three routes under `/editorial/promise-contributions/{uuid}` are:

- `POST …/approve`: `expected_version`, optional private `reason`, and optional `directory_resolutions`.
- `POST …/reject`: `expected_version` and a required private `reason`.
- `POST …/request-changes`: `expected_version` and a required private `reason`.

Only the latest submitted version in `pending_review` can receive a decision. A moved version gives `409 promise_revision_conflict`; an already decided or unsubmitted version gives `409 promise_invalid_review_transition`. If the public target has changed incompatibly or is no longer published, approval gives `409 promise_publication_conflict`. A changes request lets the author edit and submit a **new** version. Rejection and requests for changes leave the existing public record and refresh queue untouched.

## Resolve directory proposals

On approval, `directory_resolutions` maps a proposal's `ref` to the UUID of an existing, matching directory record. For a standalone proposal, use the key `entry`. For example:

```json
{
  "expected_version": 1,
  "directory_resolutions": {
    "institution-1": "6629608d-f68a-4ad2-92ae-b051aa35aff9"
  }
}
```

Omit a new ref to create its record, or pass `null` to explicitly create one. An unchanged ref on a later approval reuses its previously resolved record. If a previously resolved proposal changes, the reviewer has to choose the existing UUID or explicitly create a new entry. Linking to a record does not rename or otherwise edit it. Office terms must match their resolved official and institution. The API stores resolved UUIDs against the exact approval and snapshots the names and role on the promise revision.

## What commits together

A promise approval persists the reviewed wording, cited sources, responsibilities, and a new public version. A text-update approval persists the text and optional source and advances that same public sequence. Revising a timeline entry closes the previous version's visibility window only on approval. Historical versions still see the text that was public at that point.

The review decision is the private audit for the exact submission. Publication, directory resolution, the contribution state, and the summary-refresh request commit together. A standalone directory approval does not queue a promise summary. Nothing dispatches a worker, fetches a source URL, or calls an AI provider. Deadline inputs are preserved without calculating calendar dates here.

For local review, follow the fictional Step 3 submission example, then approve the submitted UUID as an administrator. Compare the original and replacement versions in `tests/Feature/PromiseEditorialPublicationTest.php`. Takedowns, directory corrections, deadline corrections, formal assessments, guest reads, and summary generation remain separate checkpoints.
