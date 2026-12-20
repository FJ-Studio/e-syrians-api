# Promise Tracker — deadline corrections and extensions

This checkpoint only changes the recorded deadline of an already published promise. A **correction** fixes the record of what was promised. An **extension** records a later commitment that moves a previously stated deadline later. Neither changes the original statement, other content, timeline updates or formal fulfillment status.

## Stage, then review

An active admin posts to `/editorial/promises/{uuid}/deadline-revisions`, using the **public promise UUID** (not a contribution UUID). The route uses the existing editorial reCAPTCHA and throttling. Example:

```json
{
  "expected_public_version": 4,
  "kind": "extension",
  "announced_on": "2027-05-01",
  "deadline": {
    "type": "month",
    "value": "2027-08",
    "source_text": "by the end of August",
    "source_language": "en"
  },
  "source": {
    "url": "https://example.org/fictional-extension",
    "publisher": "Fictional archive",
    "source_language": "en",
    "excerpt": "The fictional official moved the deadline to the end of August."
  },
  "reason": "The later official announcement replaces the previous June deadline."
}
```

The response is a private `deadline_revision` in `pending_review`, with its own UUID and revision 1. The proposal is pinned to the exact parent public version. Approve with `POST /editorial/promise-contributions/{contribution_uuid}/approve` and `{"expected_version": 1}`, or use the existing reject/request-changes endpoints. A revised proposal is staged again rather than editing or rebasing a request already submitted for review. If the public version advances before approval (including a timeline publication), or the promise is taken down, approval returns `409 promise_publication_conflict`.

The private reason and source are required. An extension requires its announcement date and a strictly later deadline. Fixed precision is compared by the end of its stated period. Relative extensions can be compared if their anchor date and unit agree; other relative comparisons are deferred until the calendar rules are defined. A correction can record that no deadline was actually stated. Original wording and precision are retained without storing inferred calendar dates.

## What is published

Approval appends a new promise revision plus an immutable deadline-change record pointing to the previous public version and its cited evidence. The old deadline and its evidence stay in history. The current revision preserves the promise text, responsibilities, classifications and statement date. It retains general sources and carries only the current deadline evidence; the superseded deadline evidence is still accessible through its own historical revision. Later ordinary body edits must use the current deadline and retain that evidence. Attempts to change or restore a deadline through an ordinary approval return `409 promise_deadline_review_required`.

The decision, new revision, publication event, audit reason and summary updates commit together. Both corrections and extensions invalidate earlier summaries, cancel obsolete refresh requests, and stage one request for the new public version. Rejection, a request for changes, or a failed publication does not alter the public record. No summary worker or AI call is introduced here. Guest reads, calendar calculations, deadline reminders and assessments remain separate.
