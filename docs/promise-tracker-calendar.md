# Promise Tracker — Step 6 calendar and deadline filters

`GET /promises/calendar?from=2028-02-01&to=2028-02-29&per_page=25` is guest-readable.
Use strict `YYYY-MM-DD` dates and supply both bounds. A one-day window
is valid; the limit is **366 days inclusive**. The same optional paired
window works on `GET /promises`. Both routes apply the same search, official,
institution, subject, area, assessment, and deadline-state filters.

One promise appears once per window when its **current approved deadline
period overlaps** the inclusive window (`start_on <= to` and `end_on >= from`).
Calendar `entries` are sorted by period start, period end, and promise UUID.
The response includes `current_page`, `last_page`, `per_page`, `total`,
`window`, `timezone` and `as_of_on`. The range limits days, not the number of
results; use the returned pagination metadata. As on the list, `page`
is bounded to 10,000 and `per_page` to 100. Undated promises stay
available in the list via `deadline_state=undated` without a date window.
Pending proposals and taken-down promises are not shown.

### Deadline rules

Dates are Gregorian civil dates in `Asia/Damascus`, returned without a
time or offset. Audit timestamps are still UTC. The statement date is an
independent field; the API never uses it to guess a deadline or relative anchor.

| Recorded precision | Calculated interval |
| --- | --- |
| Exact day | That day only |
| Month or year | Entire recorded month or year |
| Range | Both recorded endpoints, inclusive |
| Grounded relative period | The cutoff calculated from the documented `anchor_on`; the anchor itself is day zero |
| Undated, vague, or legacy record lacking the necessary data | No interval |

A week is seven civil days. Adding months or years clamps the day to
the last valid day of the target month: January 31 plus one month is
February 28 or 29; February 29 plus one year is February 28. Only dates
from year 1000 through 9999 are indexed. New submissions outside that range
are rejected. Recorded wording, precision, and relative input are always
returned separately; a calculated bound is not an exact date quoted by
the source. For example, a February-only deadline can return:

```json
{
  "type": "month",
  "value": "2028-02",
  "source_text": "By the end of February",
  "source_language": "en",
  "period": {"start_on": "2028-02-01", "end_on": "2028-02-29"}
}
```

### Deadline state and revisions

`dated` is an aggregate filter. Individual states are `undated`, `upcoming`
(before the start), `in_window` (through the last day inclusive),
`overdue` (end passed and the current editorial assessment is neither
fulfilled nor withdrawn), and `past` (end passed with a fulfilled or
withdrawn assessment). Calendar and list use the same Damascus date for
filtering and returned states. A passed deadline never writes or implies
an assessment. Fulfilled and withdrawn promises can still appear in
their deadline windows.

An approved extension or correction moves the current calendar entry;
pending decisions do not. Detail retains the original and current
recorded deadlines and bounds. Publication history retains each approved
revision's period and the evidence supporting a deadline change. Calendar
queries are not historical as-of reports and do not reinterpret earlier
revisions using today's state.

The existing deadline date columns are populated on publication. The data
migration backfills existing dated revisions in batches without changing
source text, review records or timestamps. It is safe to rerun. No summary
generation, reminders, clients, or verification settings are involved.
