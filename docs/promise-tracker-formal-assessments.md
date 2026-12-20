# Promise Tracker — formal assessments

A formal assessment is an editorial finding about a published promise, based on cited evidence. It is separate from member timeline updates, the calendar's deadline state and whether the promise is publicly visible.

## Propose, then approve

An active admin stages an assessment at `POST /editorial/promises/{uuid}/assessments`. Use the public promise UUID and its current public version, not the contribution version. The existing editorial reCAPTCHA and throttling apply.

```json
{
  "expected_public_version": 4,
  "status": "partially_fulfilled",
  "rationale": "The fictional centre opened, but the promised service desk was not yet operating.",
  "new_sources": [
    {
      "url": "https://example.org/fictional-inspection",
      "publisher": "Fictional inspection archive",
      "source_language": "en",
      "excerpt": "Inspectors recorded that the centre had opened and the service desk remained closed."
    }
  ]
}
```

Use `evidence_source_ids` to cite existing source UUIDs on the exact promise revision being assessed, `new_sources` for new citations, or both (1–20 citations combined). New citations belong to the assessment, not the promise's original source list. Links are stored as evidence and never fetched by the API. The human reviewer decides whether the cited material supports the rationale and status.

Supported findings: `in_progress`, `partially_fulfilled`, `fulfilled`, `not_fulfilled`, and `withdrawn`. `not_assessed` means no applicable finding; it is not a verdict. A passed deadline is not evidence of failure. A `withdrawn` finding does not unpublish anything.

Staging returns a private, submitted `assessment` contribution at version 1. Approve the exact contribution through `POST /editorial/promise-contributions/{id}/approve` with `{"expected_version": 1}`, or use the existing rejection/changes-request routes. A changed proposal must be staged again. If the parent public version advances or is taken down before approval, the request returns `409 promise_publication_conflict` without recording approval.

## History and summaries

Approval adds an immutable finding and evidence snapshots, records the approving editor and decision time, and advances the public version. It does not create a new promise text revision, update a previous finding, or rewrite the original sources. The finding's rationale and the approval's private review note are separate.

The public version's `assessmentAsOf()` selects the most recent formal finding attached to the same promise revision at that point in history. An ordinary timeline update keeps the same finding. After a promise body or deadline revision the new revision is **not assessed** until a reviewer publishes a new finding. Historic snapshots retain their own verdicts; a taken-down promise exposes none. The older foundation-only assessment rows are retained without automatically treating them as approved findings.

The verdict, evidence, public version and summary changes commit together. A new verdict cancels earlier refresh work, invalidates summaries based on the old finding, and records one refresh request for the new version. Rejection doesn't change publication or summaries. No worker, AI calls, guest endpoints, or client changes are part of this slice.
