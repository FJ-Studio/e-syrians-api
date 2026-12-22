# Officials and institutions: names in all three languages

Officials and institutions retain the submitted `name` and `language` as their source spelling. New entries need a reviewed name in Arabic (`ar`), English (`en`), and Kurmanji Kurdish (`ku`) before publication. Use a source-backed spelling or transliteration for a person and a recognized or reviewed name for an institution. The same spelling can be used where appropriate. No automatic translation runs for these names.

## Contribute

Both a standalone directory draft and a named entry in a promise's `directory_proposals` can contain a partial map such as `"name_translations": {"ar": "مكتبة المثال"}`. This is optional; omitted translations do not block submitting for review. PATCH replaces the supplied map; an empty map clears it. An office term still stores its role title in the original language.

## Review

The existing approval endpoint accepts `directory_names` keyed by the proposal reference (`entry` for a standalone contribution). For example:

```json
{
  "expected_version": 1,
  "directory_names": {
    "entry": { "ku": "Pirtûkxaneya mînakê" }
  }
}
```

For a new record, the exact submitted revision supplies any suggested names and the editor can add or correct them in this request. The original language's primary subtag counts toward the three required locales (`en-US` supplies `en`); a translation cannot replace that spelling. Missing names return a validation error (e.g. `directory_names.entry.ku`) without publishing anything.

To add or correct translations on an existing record, explicitly resolve the proposal to that record's UUID via `directory_resolutions` and supply the reviewed names via `directory_names`. They are combined with existing reviewed names for languages not being corrected. Linking an entry without `directory_names` never changes it. The review records the resulting translations and does not change the source spelling or the original approval.

## Read

`Accept-Language` selects `name` and `language` in public official and institution lists, profiles, and nested office-term records. `original_name` and `original_language` always identify the source spelling. Directory search matches the original and all reviewed spellings independently of the requested language. Promise cards and detail use the localized labels when available without rewriting the recorded attribution. Existing entries without a reviewed translation keep displaying the source name until their translations are approved.
