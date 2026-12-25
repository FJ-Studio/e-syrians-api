# Promise Tracker — Step 3 review

The API now accepts **private** contributions and gives administrators a private review queue. This checkpoint does not approve or publish anything. It does not create canonical directory entries, sources, responsibilities or public timeline entries from submitted input.

## Routes and access

| Method and path | Access |
| --- | --- |
| `POST /promise-submissions` | Community-verified member or admin. Creates a private promise draft. |
| `POST /promise-directory-submissions` | Community-verified member or admin. Creates a private official, institution or office-term draft. |
| `GET /users/promise-contributions` | Signed-in author. Lists only their contributions. |
| `GET /promise-contributions/{uuid}` | Owner or admin. Returns the latest private revision and any decision on that exact revision. |
| `PATCH /promise-contributions/{uuid}` | Eligible owner. Requires `expected_version`. |
| `POST /promise-contributions/{uuid}/submit` | Eligible owner. Takes `expected_version` and submits that version. |
| `POST /promises/{uuid}/updates` | Community-verified member or admin. Takes `body` and `original_language`, optionally `source`. The target must be published. The update starts in private review. |
| `GET /editorial/promise-contributions` | Admin. Paginated review queue; defaults to `pending_review`. |
| `GET /editorial/promise-contributions/{uuid}` | Admin. Private review detail across all contribution kinds. |
| `POST /editorial/promises`, `GET/PATCH /editorial/promises/{uuid}` | Admin's own private working drafts. The UUID here is the **contribution** UUID, not a public promise UUID. |

All routes use Sanctum and block accounts pending deletion. ID verification alone grants neither write nor editorial access. Writes use the existing reCAPTCHA middleware and per-account rate limits. Successful private reads are marked `no-store`. List endpoints accept `kind`, `state`, `page`, and `per_page` (default 25, max 100); list rows do not contain draft text or neighboring users' review feedback. The response envelope remains `success/messages/data`.

## Review a fictional submission locally

1. As a community-verified test account, POST the following JSON to `/promise-submissions`. For a manual request outside tests, include the standard `recaptcha_token`; the API never saves it with the content.

   ```json
   {
     "original_language": "en",
     "original_title": "Equip a demonstration service centre",
     "original_text": "A fictional institution promises to equip a demonstration service centre by the end of June 2027.",
     "statement_on": "2026-12-01",
     "deadline": {"type": "month", "value": "2027-06"},
     "directory_proposals": [
       {"ref": "institution-1", "type": "institution", "name": "Fictional institution", "language": "en"}
     ],
     "responsibles": [{"institution_proposal_ref": "institution-1"}],
     "sources": [
       {"url": "https://example.org/fictional-announcement", "publisher": "Fictional source", "source_language": "en"}
     ]
   }
   ```

2. The response is `201`, with `data.id`, `state: "draft"` and `version: 1`. PATCH that UUID with `{"expected_version":1,"statement_on":null}`: version 2 clears only the optional statement date. POST `{"expected_version":2}` to its `/submit` route and check that it appears in the admin queue, but not in another contributor's list.
3. PATCH the pending item with a new title and `expected_version: 2`. It stays pending at version 3; trying the same mutation again using version 2 returns `409` / `promise_revision_conflict`. No public data has changed.
4. For independent proposals, use `type`, `name`, and `language` for an official or institution. For an office term, use `type: "office_term"`, `role`, `language`, an approved `official_id` and an approved `institution_id`; `starts_on` and `ends_on` are optional. In a bundle, use typed `*_proposal_ref` values instead of existing UUIDs where needed.
5. A text-update test needs an already-published promise. The API tests create one with the fictional foundation fixture. Posting a valid update returns `pending_review` with `published_at: null`, without changing the public timeline or content version.

PATCH preserves omitted top-level fields and replaces supplied nested objects and lists. Use null only for optional fields, or an empty list to clear an optional draft list. Submitting a promise requires original title, text, language, at least one source, at least one responsibility, and a deadline (explicit `{"type":"none"}` is valid). Exact, month, and year values use `YYYY-MM-DD`, `YYYY-MM`, and `YYYY`; range uses `{from,to}`; relative uses `{amount,unit,anchor_on}`. This checkpoint validates these inputs but does not calculate dates or fetch source URLs.

An edit makes a new revision. Pending contributions and edits to approved content go to review without replacing any public version. Changes requested on a version require a new version before resubmission. The private `promise_contribution_events` table records create, edit and submit events against the exact revision; both the mutation and its audit must commit together.

Automated coverage is in `tests/Feature/PromiseContributionsTest.php`. There are no approval, publication, public browsing or AI endpoints in Step 3. Didit settings are unchanged.
