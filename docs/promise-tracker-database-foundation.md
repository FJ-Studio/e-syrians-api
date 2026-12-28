# Promise Tracker — database foundation

This checkpoint implements only the additive storage beneath the [Step 1 contract](https://chatgpt.com/space/page_82d5a367a6fc81919a95ff32a03cbb3f). It does not expose routes, create real directory records, publish content, or make provider calls.

| Layer | Storage and boundary |
| --- | --- |
| Private contribution | A contribution has numbered input revisions. Its private payload can hold a whole promise, source, and proposed directory bundle. Private AI checks are attached to an exact input revision, not to the editorial decision. |
| Editorial decision | One decision per submitted revision. A new decision requires a reviewer account. Rejection or a request for changes requires a private reason. Decisions and input text are immutable through the models; revision text changes create another version. |
| Approved content | Promise and update revisions reference approving decisions. Officials, institutions, and office terms are independent of application accounts. Published responsibility snapshots preserve names and roles at publication. Sources and evidence are scoped to their promise revision. |
| Public history | A numbered public version records the promise revision, event, actor, and time. An update revision's visibility is a half-open interval across these versions. Composite foreign keys reject references into another promise or another revision's sources. |
| Summary storage | One record per public version and presentation locale, with an input fingerprint, policy version, generation time, and optional invalidation time. There are no workers or automatic summary reads at this checkpoint. |

Account foreign keys are nullable on hard deletion so approved history survives without storing duplicate member display names. The public resource that renders “Deleted user” and any cleanup/retention policy for orphaned private material belong to later steps. Soft-deleted users are excluded by the normal account relationship.

## Boundaries for subsequent steps

The tables and models are not authorization APIs. Contribution eligibility, reviewer authority, exact-current-revision checks, and transactionally assembling and publishing a complete snapshot are still workflow work. In particular:

- Validate and freeze the approved revision's sources, responsibilities, assessment and classifications as part of publication. A new change to any of those facts needs a new revision.
- Allocate public version numbers and close/replace timeline intervals under the same promise lock. Historical version reads alone do not authorize visibility after a takedown.
- A summary writer must check the current public version and any invalidation within its write transaction. The unique locale/version key prevents duplicate storage, not stale worker writes to a public projection.
- Keep input payloads, review reasons, and AI flags private. Publish only explicit resource allowlists; model serialization is not a public API contract.

## Review checks

Run `tests/Feature/PromiseDatabaseFoundationTest.php` and `tests/Feature/Migrations/PromiseFoundationMigrationTest.php` using the test application's isolated in-memory SQLite database. They exercise approved-versus-pending separation, in-scope foreign keys, historical attribution, hard-deleted actors, and versioned summary data. The migration test separately applies, rolls back, and reapplies both migrations against a disposable baseline containing a pre-existing user.

The targeted suite can also run against a dedicated disposable MySQL schema with no application data. Do not point it at a development or production database: the project's test bootstrap runs `migrate:fresh`.
