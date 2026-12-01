# Field types

A field's type decides its column, how input is converted, which rules validate it, the form
control and the grid column. Settings are passed as JSON to `metadata:field:create --settings`;
missing keys take their default, unknown keys are refused.

| Type | Settings (default) | Column | Form control | Grid filter |
|---|---|---|---|---|
| `text` | `maxLength` (255), `multiline` (false), `pattern`, `patternMessage` | `varchar(maxLength)`, or `text` when multiline or longer than 255 | text input / textarea | text |
| `number` | `decimals` (0), `min`, `max` | `integer`, or `numeric(18, decimals)` | number input | number |
| `boolean` | `default` (false), `display` (`checkbox`) | `boolean` | checkbox or switch | yes / no |
| `date` | `includeTime` (false) | `date`, or `timestamp(0)` | date / date-time input | date range |
| `time` | `seconds` (false) | `time(0)` | time input | time range |
| `email` | none | `varchar(254)` | email input | text |
| `tel` | none | `varchar(30)` | phone input | text |
| `url` | none | `varchar(2048)` | URL input | text (shown as a link) |
| `color` | none | `varchar(7)` | colour picker; "No color" beside it when not required | text (shown as a swatch) |
| `country`, `language`, `currency` | `preferred` (none), `default` | `varchar(2)` / `varchar(3)`, the ISO code | select of the names, the preferred codes first | choice of names (any of them) |
| `select` | `options` (required), `default`, `display` (`dropdown`) | `varchar(100)` | select or buttons side by side | choice |
| `tags` | `options` (none), `restrict` (false), `max`, `maxLength` (50) | `jsonb`, an array of strings | labels typed or picked among the suggestions, drawn as chips | choice of labels (any of them) |
| `status` | `states` (required), `initial` (the first), `transitions` | `varchar(100)` | read-only; its transitions as buttons on the record's page | choice |
| `password` | `minLength` (8), `requireMixedCase`, `requireDigit`, `requireSymbol`, `confirm`, `strengthMeter`, `revealToggle` (all false) | `varchar(255)`, a hash | password input, asked twice with `confirm` | none: never shown |
| `file` | `accept` (any type), `maxSize` (10 MB), `image` (false), `multiple` (false), `max` | `uuid` + foreign key to `core.file`; with `multiple`, a link table of its own | the current file, an upload input, "Remove the file"; with `multiple`, the list of files to reorder and remove, and an input adding several | yes / no: holds a file or none |
| `relation` | `target` (required), `onDelete` (`set_null`), `inverseName`, `inverseLabel` | the type of the target's key (`uuid` or `bigint`) + foreign key | autocomplete | choice of records |
| `many_to_many` | `target` (required), `onDelete` (`unlink`), `inverseName`, `inverseLabel`, `max` | none: a link table of its own | autocomplete, several records | choice of records (any of them) |

Settings added to a type after a field was created take their default on that field: a boolean
created before `display` existed is a checkbox.

Every field column is nullable: "required" is a validation rule (see below). A `many_to_many`
field has no column: its links live in a table of their own (see [`many_to_many`](#many_to_many)).

## Rules common to every type

- **Empty input is null.** An empty or blank string becomes null before validation.
- **Required** (`--required`): null is refused with "This value is required.". Forms mark the
  label with a red asterisk. A field with a condition is required only while it applies. On
  update, only the
  fields sent are checked: a required field left out keeps its value; set to null, it is refused.
- **Unique** (`--unique`): a value used by another record is refused with "This value is already
  used.". A unique index backs the rule against concurrent saves. Values of deleted records stay
  reserved (the index still holds them).
- **Unique together** (`metadata:object:unique`): a set of fields of an object no two records may
  share all the values of, e.g. a person and a team on a membership. A record holding the same
  values as another one is refused with "Another record already has the same person and team.",
  on the first field of the set the write carries; an update carrying one field of the set is
  checked with the stored value of the others. Unlike a single unique field, **deleted records
  do not count**: their values are free again, so a membership removed can be added back. A
  record with one of the fields empty never clashes. A partial unique index (`WHERE deleted_at IS
  NULL`) backs the rule. The fields may be of any type a single field could be unique on: not a
  password, a file nor a `many_to_many` field.
- **Errors are reported all at once**, per field, in the form and in `RecordValidationFailed` for code.
- **Unknown fields** in the input are refused ("This field does not exist.").
- **Default values**: on create, a field that is not given takes its default value (`boolean` and
  `select` have a `default` setting), and the form starts with it. A field given empty stays empty.
- **Conditions**: a field may apply only while another field of the object holds some values
  (see below).

## Keys

Every record has an id, its object's **key**: the `id` column, the primary key of its table. Its
type is chosen when the object is made (**New object** in the admin, `metadata:object:create
--key`) and fixed then, since every table pointing at the object holds keys of that type:

| Key | Column | Made by | Written as |
|---|---|---|---|
| `uuid` (the default) | `uuid` | the application (a UUID v7), before the record is written | lower case: `0190a5e2-4c8b-7d3e-9f10-2b3c4d5e6f70` |
| `integer` | `bigint`, an identity column | the database, when the record is written: 1, 2, 3… | without leading zeros: `7` |

- A `relation` column, and the link table of a `many_to_many` field, hold keys of the target's
  type; a link table's `record_id`, keys of the object's own. Objects of both types point at
  each other freely.
- An id of the wrong type names no record: the record pages answer 404, a relation refuses it
  ("This value is not a valid record reference."), a search or a filter on it finds nothing.
- Integer ids are short and readable, and can be guessed: reading a record is still checked by
  its permission, but a number tells how many records there are. UUIDs tell nothing, and stay
  unique across objects and instances.

## Changing settings

The settings of an existing field can change, from its admin page (section **Settings**) or with
`metadata:field:settings`, except those that shape the column or the foreign key: they are
**fixed** once the field exists, shown disabled in the admin and refused otherwise.

| Type | Fixed | Free to change |
|---|---|---|
| `text` | `maxLength`, `multiline` | `pattern`, `patternMessage` |
| `number` | `decimals` | `min`, `max` |
| `date` | `includeTime` | — |
| `time` | — | `seconds` |
| `country`, `language`, `currency` | — | `preferred`, `default` |
| `boolean` | — | `default`, `display` |
| `select` | — | `options`, `default`, `display` |
| `tags` | — | every setting (they check the labels saved from then on) |
| `password` | — | every setting |
| `file` | `multiple` | `accept`, `maxSize`, `image`, `max` (they check the files uploaded from then on) |
| `relation` | `target`, `onDelete`, `inverseName` | `inverseLabel`, `dependsOn`, `dependsVia` |

- **Options** of a `select` can be added, relabelled and reordered at will. One can be removed
  only when no record holds its value and no [condition](#conditions) names it; otherwise the
  change is refused with the reason ("1 record(s) hold it").
- A new rule (a pattern, a minimum) applies to the values saved from then on: the records
  already stored are not checked again.
- A cascade (`dependsOn` / `dependsVia`) is checked as when the field is created.

## Conditions

A field can apply only while another field of the same object holds one of some values: the
hours of a qualification while its kind is "course", the level while it is "language".

```bash
symfony console metadata:field:condition qualification hours --when=kind --in=course
symfony console metadata:field:condition qualification level --when=kind --in=language
symfony console metadata:field:condition qualification hours            # always again
```

| While the condition is… | The field is… |
|---|---|
| met | shown, and required if it is a required field |
| not met | hidden in every form (it reappears as the deciding field changes, row by row in a form), not required, and **emptied** when the record is saved |

- The deciding field is a `select` (its option values) or a `boolean` (`true` or `false`) of the
  same object. Any other type is refused, and so is a value the field never holds.
- Conditions do not chain: the deciding field cannot have a condition itself, and a field that
  decides for others cannot get one.
- Emptied means emptied: a course that becomes a language loses its hours when it is saved, so
  hidden values never linger in the table. On an update that leaves the deciding field out, its
  stored value decides.
- A form's own `required` list ([forms](forms.md#required-fields)) follows the
  conditions too.
- The condition can be set and changed at any time, from the admin (the field's page, section
  **Condition**) or the console. It changes no column.

## `text`

| Setting | Type | Rule |
|---|---|---|
| `maxLength` | int | 1 to 10000 |
| `multiline` | bool | |

- Input is trimmed, unless `multiline` (indentation and blank lines are kept).
- Values longer than `maxLength` are refused.
| `pattern` | string | a PCRE regular expression, at most 500 characters |
| `patternMessage` | string | the error shown when the value does not match |

- Searched by default (see `metadata:object:search`).
- `pattern` must match the **whole** value, as an HTML `pattern` attribute does: `\d{5}` accepts
  `00184`, not `001845`. Without `patternMessage` the error is "This value is not valid.". An
  invalid expression is refused when the field is created.

```json
{"maxLength": 80}
{"multiline": true}
{"maxLength": 5, "pattern": "\\d{5}", "patternMessage": "A postal code has five digits."}
{"maxLength": 2, "pattern": "[A-Z]{2}", "patternMessage": "Two capital letters, e.g. MI."}
```

A postal code is a text with a pattern, not a number: a number would drop the leading zeros.

## `number`

| Setting | Type | Rule |
|---|---|---|
| `decimals` | int | 0 to 10 |
| `min` | int or null | the smallest value allowed |
| `max` | int or null | the largest value allowed; not below `min` |

- `decimals: 0` stores an integer (range ±2147483647); more decimals store an exact decimal
  (precision 18), read back as a numeric string (`"12.50"`), never as a float.
- Input: an int, a float, or a string such as `"12.5"` (dot as separator). Too many decimals are
  refused, never rounded: "This value should have at most 2 decimal places."; `"3.5"` on an integer
  field: "This value should be a whole number.".
- `min` / `max` are checked on save ("This value should be between 1900 and 2100.") and set the
  bounds of the form input.
- Grid filter syntax: `10`, `>10`, `<=7`, `5..20`.

```json
{"min": 1900, "max": 2100}
{"decimals": 1, "min": 0}
```

## `boolean`

| Setting | Type | Rule |
|---|---|---|
| `default` | bool | true: new records start checked |
| `display` | string | `checkbox` or `switch` (an on/off toggle) |

- Input: `true`/`false`, `1`/`0`, `"on"`/`"off"`, `"yes"`/`"no"`, `"true"`/`"false"`.
- The form checkbox always sends a value: unchecked is `false`, not null.
- Without `default`, a record created without the field (from code) stores null, as before the
  setting existed.

```json
{"default": true, "display": "switch"}
```

## `date`

| Setting | Type | Rule |
|---|---|---|
| `includeTime` | bool | |

- Without time: `"2024-02-29"`; the time of a date-time input is dropped.
- With time: `"2024-02-29T13:45"` (HTML input), `"2024-02-29 13:45[:00]"` or ISO 8601 with offset.
- Impossible dates are refused ("2026-02-31" is not rolled over to March).
- Grid filter: a date range picker (flatpickr); the upper bound includes the whole day.
- Shown in the user's [date and time formats](settings.md). With time, the value is a moment,
  stored in UTC: the grid and the form show it in the user's time zone, and a time typed in the
  form is read in it. Values given without an offset elsewhere (the console, an import, a
  workflow, a package's seeds) are UTC.

## `time`

A time of day without a date: an opening hour, a slot.

| Setting | Type | Rule |
|---|---|---|
| `seconds` | bool | the input asks for the seconds too; without it they're zero |

- The value is a `DateTimeImmutable` dated 1970-01-01 in the record arrays, written `14:30`
  (`14:30:15` with `seconds`) in grids, exports and imports. It's given as `14:30`, `14:30:15`
  or a date-time (its time); `25:00` is refused: "This value is not a valid time.".
- The grid sorts on it and filters a range of times ("from 09:00 to 12:30"; `to` reaches the end
  of its minute).

## `color`

A colour as `#rrggbb`, the one format the browser's colour picker edits.

- Stored in lower case; `#ABC` is read as `#aabbcc`, and the `#` may be left out. Colour names,
  `rgb()` and transparency are refused: "This value is not a valid color (#rrggbb).".
- The browser's colour input always holds a colour, so a field that isn't required shows a
  "No color" checkbox beside it: checked, the field is empty.
- The grid shows a swatch and the code, and filters on the code as text.

## `country`, `language`, `currency`

A code from an ISO list, shown by its name in the user's language: a country (`IT`, ISO
3166-1 alpha-2, "Italia" in Italian, with its flag in the grid), a language (`it`, `fur`: the
ISO 639 codes the Symfony Intl component lists, "italiano") or a currency (`EUR`, ISO 4217,
"euro (EUR)").

| Setting | Type | Rule |
|---|---|---|
| `preferred` | list of codes | listed first in the form, in this order; each a code of the list, written as there (`IT`, not `it`), not twice |
| `default` | string or null | a code of the list; new records start with it |

```json
{"preferred": ["IT", "FR", "DE"], "default": "IT"}
```

- The value is the code. It's given in any case and trimmed, then written in the list's case: upper case for a
  country and a currency (`" it "` becomes `IT`), lower case for a language. A code the list
  doesn't have is refused with Symfony's message ("This value is not a valid country.").
- The form lists every name of the list, in the page's language, the preferred codes first.
- The grid and the exports show the name; its filter picks names (any of those picked). The sort
  is on the code, so it doesn't follow the names. The search box matches the code, and only when
  the field is listed among the object's search fields: it isn't searched by default.
- A closed subset ("the countries we ship to") is a [`select`](#select) field.
- A CSV import and a package seed may also give the name, in the current language or in English
  (`Italia`, `United Kingdom`); the API and the forms take the code only.

## `email`

- Trimmed, at most 254 characters, validated with Symfony's `Email` constraint.
- Searched by default.

## `tel`

- Trimmed; runs of spaces become one space (`"+39  333\t123"` is stored `"+39 333 123"`).
- Digits, an optional leading `+`, spaces, dots, dashes, slashes and brackets: `+39 333 123 4567`,
  `(02) 1234-567`. "This value is not a valid phone number." otherwise.
- 4 to 15 digits (the E.164 maximum), at most 30 characters.
- Searched by default.

## `url`

- Trimmed, at most 2048 characters.
- Only `http` and `https` addresses with a domain are accepted: `www.example.com` (no scheme) and
  `javascript:...` are refused with "This value is not a valid URL.".
- The grid shows it as a link. Searched by default.

## `select`

| Setting | Type | Rule |
|---|---|---|
| `options` | list of `{value, label}` | not empty; `value` non-empty, at most 100 characters, unique; `label` non-empty |
| `default` | string or null | the value of one of the options; new records start with it |
| `display` | string | `dropdown` (default) or `radio`: the options as buttons side by side, for a few short options |

```json
{"options": [{"value": "dog", "label": "Dog"}, {"value": "cat", "label": "Cat"}]}
{"options": [{"value": "m", "label": "Male"}, {"value": "f", "label": "Female"}], "display": "radio"}
{"options": [{"value": "mobile", "label": "Mobile"}, {"value": "home", "label": "Home"}], "default": "mobile"}
```

- The value is stored; the label is shown in forms, grid cells and exports.
- A value outside the options is refused: "The value you selected is not a valid choice.".
- Filters and sort work on the stored value.

## `tags`

Free text labels on a record: a ticket's keywords, a contact's interests. There's no table of
labels to manage, and a new one is typed right in the form. For a vocabulary with data of its own
(a colour, a description, a label renamed once for every record), use a
[`many_to_many`](#many_to_many) field to an object of tags instead.

| Setting | Type | Rule |
|---|---|---|
| `options` | list of strings | the labels the input suggests, in this order; each one 1 to `maxLength` characters, no comma, no spaces around it, not twice (ignoring case) |
| `restrict` | bool | only the labels of `options` are allowed; needs `options` |
| `max` | int or null | the most labels a record holds, 1 to 100; null: no limit |
| `maxLength` | int | the longest label, 1 to 100 characters (default 50) |

```json
{"options": ["Urgent", "Later"], "max": 5}
{"options": ["Bug", "Feature", "Question"], "restrict": true}
```

- The value is a list of strings in the record arrays (callbacks, workflows, the API), or null.
  It's given as a list, or as one string of labels separated by commas (`"urgent, client x"`).
- Each label is trimmed and its inner spaces collapsed; empty labels are dropped. Labels are
  kept as typed and compared ignoring case: `Urgent` and `urgent` on the same record are one
  label, the first spelling wins, and a label matching a suggestion takes its spelling. A label
  can't hold a comma. No label at all is null, so a required tags field needs one.
- The form shows the labels as chips, with an input adding them: Enter or a comma adds one,
  Backspace on an empty input removes the last one. As you type, it suggests the field's
  `options`, then the labels the other records hold that contain the text typed (unless
  `restrict`). Without JavaScript it's a text input of labels separated by commas.
- The grid shows a badge per label, and the exports the labels joined with `", "`. A CSV import
  or a package seed separates them with `|` (see [Importing records](import.md) and
  [Packages](packages.md)).
- The grid's filter offers the suggestions, or without them the labels the records hold (up to
  200; past them, a text matched against each label). It finds the records holding any of the
  labels picked, ignoring case.
- The search box matches a record when one of its labels matches. A tags field is searched by
  default, like a text field.
- A tags field has no order of its own: it can't be sorted on, nor be the record label, unique,
  part of a virtual column, or the deciding field of a [condition](#conditions).

## `status`

A record's state, changed by its **transitions** only: an invoice is a draft, then sent, then
paid; whoever holds one of a transition's roles takes it, with a button on the record's page.

| Setting | Type | Rule |
|---|---|---|
| `states` | list of `{value, label}` | as a `select`'s options |
| `initial` | string or null | one of the states: a new record starts in it (null: the first) |
| `transitions` | list of `{name, label, from, to, roles}` | `name` lowercase letters, digits, underscores, unique; `from` states of the field, one at least; `to` a state; `roles` role names (`ROLE_…`), none for whoever may update the record |

```json
{"states": [{"value": "draft", "label": "Draft"}, {"value": "sent", "label": "Sent"}, {"value": "paid", "label": "Paid"}],
 "transitions": [
   {"name": "send", "label": "Send", "from": ["draft"], "to": "sent", "roles": ["ROLE_CLERK"]},
   {"name": "pay", "label": "Mark as paid", "from": ["sent"], "to": "paid", "roles": []},
   {"name": "reopen", "label": "Reopen", "from": ["sent", "paid"], "to": "draft", "roles": ["ROLE_BOSS"]}]}
```

On the field's page, the transitions are lines of a text box: `name | label | from, from | to |
roles, roles` (`send | Send | draft | sent | ROLE_CLERK`).

- **A new record starts in the initial state**: none given, it is set; another given, the write
  is refused.
- **Only its transitions change it**: read-only in the forms; an update that changes it some other
  way (a form, an import, a workflow's `update_record`) is refused, "Changed by its transitions
  only.". A package's seeds and upgrades, no one's writes, set it as they say.
- **A transition** is taken from one of its `from` states, by whoever may update the record
  (`record.<object>.update`) and holds one of its roles; the record's page shows a button for each
  transition its user may take now. It updates the record as any write: its workflows run, its
  rules apply.
- In grids it is a choice: its label shown, filtered by state.
- **Workflows** guard a transition before it (its conditions: a `refuse`), react after it, and
  take one with the `transition` step (see [Workflows](workflows.md#transitions)).
- Two transitions at once on a record: the second finds the state the first left (the row is
  locked while a transition writes), and is refused, "Its state changed meanwhile: try again."

## `password`

A secret, checked as typed and stored as a one-way hash (the `record_secret` hasher of
`security.yaml`: bcrypt or argon2).

| Setting | Type | Rule |
|---|---|---|
| `minLength` | int | 1 to 128 (default 8) |
| `requireMixedCase` | bool | an upper and a lower case letter |
| `requireDigit` | bool | a digit |
| `requireSymbol` | bool | a character that is neither a letter nor a digit |
| `confirm` | bool | the form asks twice and checks both match |
| `strengthMeter` | bool | a meter under the input shows how strong the password is while it is typed |
| `revealToggle` | bool | an eye in the input shows the password in clear, and hides it again |

```json
{"minLength": 8, "requireMixedCase": true, "requireDigit": true, "requireSymbol": true, "confirm": true, "strengthMeter": true, "revealToggle": true}
```

- **Never read back.** The hash stays in the column: records, forms, grids, exports, search and
  labels never see it. The edit form leaves the input empty ("Leave empty to keep the current
  password.").
- **Empty on update keeps it**, even when the field is required; given, it replaces it. On
  create, a required password must be given.
- **Spaces count**: a password is not trimmed; only a blank one is empty.
- **The confirmation is a form-only field.** With `confirm`, the form shows *Password* and
  *Repeat password* and refuses "The two passwords do not match."; only one value reaches the
  record, and nothing of the second input is stored. Code writing a record directly gives the
  password once.
- **The strength meter is a hint.** Four bars and a word (*Too short*, *Weak*, *Fair*, *Good*,
  *Strong*), computed in the browser: below `minLength` it is *Too short*; then each kind of
  character beyond the first (lower case, upper case, digit, symbol) and every 4 characters beyond
  `minLength` add a level. It decides nothing: the rules above are what the server checks. It
  watches the password typed first, never its confirmation.
- **The eye** switches the input between hidden and clear text (*Show password* / *Hide
  password* for screen readers). Like the meter, it is on the password typed first; leaving the
  page always hides it again.
- A password cannot be **unique**, **searched** (`metadata:object:search`) or the **label** of
  the records (`metadata:object:label`): the hash is salted, and a search or a sort on it would
  leak it. These are refused when configured, and the grid refuses to filter or sort on it.

## `file`

A document or an image uploaded with the record: a product's photo, its manual, a signed
contract.

| Setting | Type | Rule |
|---|---|---|
| `accept` | string | MIME types separated by commas, wildcards allowed: `application/pdf, image/*`. Empty (the default): any type |
| `maxSize` | int | the largest file, in MB, from 1 to 100 (default 10). 1 MB is 1,000,000 bytes |
| `image` | bool | images only, checked to be real images (JPEG, PNG, GIF, WebP...); `accept` may then name image types only |
| `multiple` | bool | several files, in the order chosen, instead of one (default false). Fixed once the field exists |
| `max` | int | with `multiple`: the most files the field holds, from 1 to 100. Empty (the default): no limit |

```json
{"accept": "application/pdf", "maxSize": 5}
```

- **The content decides the type**, not the name: a text file renamed `manual.pdf` is refused
  with "The mime type of the file is invalid ("text/plain"). Allowed mime types are
  "application/pdf".". `accept` also goes to the browser, so its file picker offers the right
  files first; that is a hint, the server checks every file.
- **The server's limits apply first.** PHP refuses an upload over `upload_max_filesize` or
  `post_max_size` before the field sees it; keep those above the largest `maxSize`.
- **The form** shows the current file (its name, a link to it, and its size; a preview for an
  image), an input to upload another one
  ("Choose a file to replace the current one."), and, when the field is not required, *Remove
  the file*. Saved without a new file, the record keeps the one it has. A required file can be
  replaced, never removed.
- **Stored files never change.** A new upload is a new file; the one it replaces stays in the
  storage (see [Architecture](architecture.md#schemas)). The column holds the id of a row of
  `core.file`, with a foreign key that refuses to delete a file a record still points at. The
  files no record holds any more (replaced, removed, unlinked from a list, or left by a purged
  field) are deleted by [`metadata:files:gc`](console.md#metadatafilesgc), run on a schedule.
  A record in the bin and an archived field keep their files.
- **From code**, a new file is a `FileUpload` (the path of a readable local file and the name to
  show); the id of a stored file is accepted only as the value the record already holds: an id
  of no stored file is refused ("This file does not exist."), the file of another record, or
  any id given to a new record, too ("This file is not the file of this record."), so a request
  cannot attach somebody else's file.
- **Downloading** goes through `/files/<id>`, and only for a user who may read a record holding
  the file (`record.<object>.read`); anybody else, and a file held only by records in the bin,
  gets a 404, as for a file that does not exist. JPEG, PNG, GIF and WebP images open in the
  browser; every other file, an SVG included, is downloaded under its original name. The
  responses forbid scripts (`Content-Security-Policy: sandbox`, `X-Content-Type-Options:
  nosniff`), and browsers keep them for an hour at most, in their private cache.
- **Thumbnails** of an image, at `/files/<id>/thumbnail/small` (64 px) and `medium` (240 px), fit
  the image in a square of that side without enlarging it. They are made on the first request
  and kept with the file. An image over 40 megapixels, or one that cannot be decoded, has none
  (404); the file itself is still served.
- A file field cannot be **unique**: every upload is a new file. It cannot be **searched** nor
  the **label** of the records either: its value is no text (refused when configured).
- **Several files** (`multiple: true`): the field has no column; its files are rows of a link
  table of its own, `data.l_<object>__<field>` (record, file, position), which follows the field
  when it is renamed, archived or purged, like the link table of a
  [`many_to_many`](#many_to_many) field.
  - **The value** is a list of file ids, in order; a record without files reads an empty list.
    Written from code, each item is a `FileUpload` (a new file) or the id of a file **the record
    already holds** (kept, possibly moved); any other id is refused ("One of the files is not a
    file of this record."), so a request cannot attach somebody else's file. The list given
    replaces the one stored, in the record's transaction: a file left out is unlinked, and stays
    in the storage like a replaced one. An empty list, or null, removes every file.
  - **Validation**: every new file is checked against `accept`, `maxSize` and `image`, as a single
    file is; `max` bounds the count ("Keep at most 3 files."); `required` asks for one file at
    least.
  - **The form** lists the current files in their order (a thumbnail or an icon, the name as a
    link, the size), each with buttons to move it up or down and *Remove*, then one input adding
    files, which go to the end of the list. The buttons need JavaScript (the `file-list`
    controller); without it the form keeps the files as they are and still adds new ones.
  - **Downloading** a file of a list follows the same rule as a single file: a user who may read
    a live record listing it.
  - **In the grid** the cell shows every file, in the field's order, as a single file is shown,
    separated by commas; the yes/no filter asks whether the record holds at least one file, and
    the export writes the names joined by ", ".
- **In the grid** a cell shows the original name of the file as a link to it, after the small
  thumbnail of an image or a document icon. An image opens in a new tab, any other file is
  downloaded. The filter is a yes/no on whether the record holds a file; the column never sorts,
  and it cannot be joined in a [virtual column](views.md#virtual-columns). The export writes the
  original name.
- **Not yet**: a file field in a form section, and removing the files no record uses
  any more.

## `relation`

A many-to-one link: the field stores the id of one record of the target object. The target sees
the other side (one-to-many) read-only: its edit page lists the records pointing at it.

| Setting | Type | Rule |
|---|---|---|
| `target` | string | an existing object (the same object for a hierarchy, e.g. a manager) |
| `onDelete` | string | `set_null` (default), `restrict` or `cascade` |
| `inverseName` | string or null | machine name of the inverse side; must not be a field or another inverse name of the target |
| `inverseLabel` | string or null | its title on the target's page; default "<Plural label> (<Field label>)" |
| `dependsOn` | string or null | for a cascade: the relation field of this object to choose first (see below) |
| `dependsVia` | string or null | with `dependsOn`: the relation field of the target pointing at the same object as `dependsOn` |

```json
{"target": "contact", "onDelete": "restrict", "inverseName": "pets", "inverseLabel": "Pets"}
```

What happens when the **target record is deleted**, per `onDelete`:

| Rule | Effect |
|---|---|
| `set_null` | The field is cleared on the records pointing at it. |
| `restrict` | The deletion is refused while live records point at it: "This record cannot be deleted: 2 Invoices (Customer) still refer to it." Nothing changes. |
| `cascade` | The records pointing at it are deleted too, applying their own rules in turn. Cycles (two records pointing at each other) terminate. |

Every rule of a deletion runs in one transaction: all or nothing. Records are soft deleted, so the
rules are applied by the application; the foreign key carries the same rule for the day rows are
purged physically.

Input and display:

- Input is a record id, of the type of the target's [key](#keys): a UUID (any case) or an
  integer (`7`, `007`, or the number 7). An id of another type is refused ("This value is not a
  valid record reference."), and so is the id of a missing or deleted record ("The selected record
  does not exist.").
- Records are shown by their label: the object's label field, chosen with `metadata:object:label`,
  or its first text field.
- The form offers an autocomplete over the target's records; the grid shows the label, sorts on it,
  and filters on one or several related records. Listed among the [searched
  fields](console.md#metadataobjectsearch), the field is searched on that label too.
- For a link to any number of records (a contact's tags), see [`many_to_many`](#many_to_many).

### Cascades (region, province, municipality)

A relation can depend on another relation field of the same object: only the records of the
target that point at the record chosen there can be picked. With `region`, `province` (pointing
at a region) and `municipality` (pointing at a province) as objects, a profile or a venue gets
three relation fields:

```bash
symfony console metadata:field:create venue region relation Region --settings='{"target":"region"}'
symfony console metadata:field:create venue province relation Province \
  --settings='{"target":"province","dependsOn":"region","dependsVia":"region"}'
symfony console metadata:field:create venue municipality relation Municipality \
  --settings='{"target":"municipality","dependsOn":"province","dependsVia":"province"}'
```

`dependsOn: region` names the venue's field to choose first; `dependsVia: region` the
province's field pointing at regions. They are checked when the field is created: `dependsOn`
must be a relation field of the object, created before, and `dependsVia` a relation field of the
target pointing at the same object.

- **The form** lists, in each field, the records of the one chosen before: the lookup is
  filtered (`/o/municipality/lookup?filter[province]=<id>`) and opens with the whole short list,
  without typing. Changing a field empties the ones depending on it, in turn (a new region empties
  the province and the municipality). Nothing is offered until the field before is chosen.
- **The server** refuses a record that does not belong to the one chosen before ("The selected
  record does not belong to the chosen region.") and a record chosen without it ("Choose the
  province first."), whatever the browser sent. On an update that writes one side only, the other
  is read from the record.
- Any depth and any data: Category → Subcategory → Product, Customer → Site → Contact.

The Italian regions, provinces and municipalities are public data (the ISTAT list of
municipalities, a CSV): there is no import command yet, so they are loaded with SQL.

## `many_to_many`

A link to any number of records of the target object: a contact has many tags, a tag has many
contacts. The target sees the other side read-only, as for a [`relation`](#relation).

| Setting | Type | Rule |
|---|---|---|
| `target` | string | an existing object (the same object too: "related tags"); fixed once the field exists |
| `onDelete` | string | `unlink` (default) or `restrict`; fixed once the field exists |
| `inverseName` | string or null | machine name of the inverse side; must not be a field of the target, nor the inverse name of another relation or many-to-many field pointing at it |
| `inverseLabel` | string or null | its title on the target's page; default "<Plural label> (<Field label>)" |
| `max` | integer or null | how many records may be linked, at least 1; null (default) for no limit |
| `through`, `throughSource`, `throughTarget` | string or null | a junction object and its two relation fields, all three or none (default): see [Through a junction object](#through-a-junction-object); fixed once the field exists |

```bash
symfony console metadata:field:create contact tags many_to_many Tags \
  --settings='{"target":"tag","inverseName":"contacts","inverseLabel":"Contacts"}'
```

What happens when a **linked record is deleted**, per `onDelete`:

| Rule | Effect |
|---|---|
| `unlink` | The links to it are removed; the records holding them stay. |
| `restrict` | The deletion is refused while live records are linked to it. |

There is no `cascade`: deleting a tag never deletes the contacts it was linked to.

**Storage.** The field has no column in its object's table. Its links live in a table of their
own, `data.l_<object>__<field>` (`data.l_contact__tags`), one row per link:

| Column | Holds |
|---|---|
| `record_id` | the record holding the link (`contact`), foreign key, deleted with it |
| `target_id` | the linked record (`tag`), foreign key, `RESTRICT` with `onDelete: restrict` |
| `created_at`, `created_by` | when, and by whom, the link was made |

The pair `(record_id, target_id)` is the primary key: a record is linked to another one at most
once. The table follows the field: it's renamed with the field or its object, kept while the field
is archived, dropped when the field or its object is purged (see [Renaming and
archiving](lifecycle.md)).

What a `many_to_many` field cannot be: unique, the label of the records, the field deciding a
[condition](#conditions), part of a cascade (`dependsOn`, `dependsVia`), the `via` of a
form section, a service field. It can have a condition of its own.

Input and display:

- The value is the list of the linked record ids, of the type of the target's [key](#keys); a
  single id counts as a list of one, duplicates count once. The order isn't kept: the links come back oldest first.
- Writing the field replaces its links: the ones missing are added, the others removed; a link
  kept keeps its date. An empty list (or null) removes them all; a write that leaves the field
  out keeps them. Changing the links alone marks the record as updated.
- Every id must name a live record of the target: "This value is not a valid record reference."
  for an id that isn't a key of the target, "One of the selected records does not exist." for a missing or
  deleted one. **Required** means at least one record; `max` refuses more ("Choose at most 3
  records.").
- The form offers an autocomplete over the target's records, picking any number of them; it
  works in [forms](forms.md) too. The record page shows the linked records by their
  label, and the target's page lists the records linking to it, as for a `relation`.
- A record whose condition stops applying loses its links, as any field loses its value.
- The grid shows the labels of the linked records, in alphabetical order, joined by ", "
  ("Press, VIP"); a record whose label is empty is shown by the first 8 characters of its id. The
  column filters on one or several records of the target, picked with an autocomplete, and keeps
  the records linked to **any** of them. It does not sort. The search box looks into it only when
  it's among the [searched fields](console.md#metadataobjectsearch): a record matches when one of
  its linked records' labels does. The export writes the same labels, joined by ", ". In a [grid view](views.md#grid-views) the
  field can be a column of its own, never part of a virtual column nor sorted.

### Through a junction object

When a link carries data of its own (a role, the date it starts), the links can be the records of
a **junction object** instead of a link table: an ordinary object with a `relation` field to each
side and any other field. It has its own grid, views, permissions, translations and lifecycle.

```bash
symfony console metadata:object:create person_tag "Person tag" "Person tags"
symfony console metadata:field:create person_tag person relation Person --required \
  --settings='{"target":"person","onDelete":"cascade"}'
symfony console metadata:field:create person_tag tag relation Tag --required \
  --settings='{"target":"tag","onDelete":"cascade"}'
symfony console metadata:field:create person_tag role text Role
symfony console metadata:object:unique person_tag person,tag
symfony console metadata:field:create person tags many_to_many Tags \
  --settings='{"target":"tag","through":"person_tag","throughSource":"person","throughTarget":"tag","inverseName":"people"}'
```

- `through` names the junction object, `throughSource` its relation field pointing at this object,
  `throughTarget` the one pointing at `target`. The junction must be an object of its own (not the
  object nor the target), and keep the two fields
  [unique together](#rules-common-to-every-type), alone or with others (`person, tag, role` lets
  the same tag come twice with different roles). Refused otherwise, with the command to run.
- The field has no link table: its links are the **live** records of the junction. A junction
  record deleted is a link removed. `onDelete` does not apply: the junction's relation fields carry
  the delete rules (`cascade` on both, typically: deleting a person or a tag deletes its junction
  records).
- It reads like any `many_to_many` field: its value is the list of the linked ids, the grid lists,
  filters and exports their labels, the target's page lists the records linking to it. The
  junction's records are not listed again on the record's page nor on the target's: the rows and
  that list show them already. A record
  read by itself (its page, a form, the record a write returns) also carries its
  **rows**: the junction's live records, oldest first (`RecordOutput::rows('tags')`).
- **The record form edits the rows inline**, one per line: the target (an autocomplete), then the
  junction's other fields (`role`), in columns headed by their labels, with "+" to add a row and
  "×" to remove one; a row added and
  left blank is not a link. The same rows appear where a form shows the field.
- **Writing the field** takes the rows, each a map of the junction's fields with the `id` of its
  junction record when it has one; the junction's field pointing at the record is never given, the
  record sets it:

  ```json
  {"name": "Ada", "tags": [{"id": "0193…", "tag": "0193…", "role": "editor"}, {"tag": "0193…", "role": "guest"}]}
  ```

  A row with an `id` updates that junction record, a row without one creates it, and a junction
  record of the record missing from the rows is deleted, with its own delete rules. An empty list
  deletes them all; a write leaving the field out keeps them. Everything is written in the
  record's transaction: one error and nothing changes.
- **Each row is checked as a record of the junction**, and its errors name the row and the field:
  `tags.1.role`. On top of the junction's own rules:

  | Error | When |
  |---|---|
  | This row does not belong to the record. | `id` names no live junction record of this record |
  | This row has no valid id. | `id` is not a key of the junction object |
  | This field is set by the record. | a row gives the junction's field pointing at the record |
  | This record is already linked. | two rows name the same target |
  | This value should be a list of rows. | the value is not a list of maps |

- **Required** means at least one row, **`max`** caps the rows, as for a plain `many_to_many`.
- **Permissions.** The rows are records of the junction, so they follow its permissions: with
  `record.<junction>.read` and its `create`, `update` and `delete` (and `delete` on the objects a
  junction record's deletion cascades to, as for the delete button of a record), they're
  editable; with less, they're shown read-only, and the form leaves them out of what it saves; without `read`,
  the form shows the labels of the linked records only, as the grid does ("Added and removed as
  records of Person tags.").
