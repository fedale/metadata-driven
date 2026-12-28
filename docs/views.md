# Views

A view is a layout for an object's page, stored with the metadata. There are two kinds:

- a **form view** lays out the record form: HTML with a `{field}` token where each field goes;
- a **grid view** configures the record grid: which columns, in which order, how they are drawn,
  virtual columns joining several fields, the initial sort, the page size, the
  [board](#the-board) and the [options](#options-of-the-grid) of the grid. See
  [Grid views](#grid-views).

A form view decides where each field goes, in groups and columns, instead of one field after
another:

```html
<div class="md-columns">
    <fieldset>
        <legend>Book</legend>
        {title} {isbn} {summary}
    </fieldset>
    <fieldset>
        <legend>Sale</legend>
        {price} {published_on}
    </fieldset>
</div>
```

Views are defined at runtime, from the admin UI or the console, like objects and fields. No
deploy is needed.

## A first view

Take a `book` object with the fields `title`, `isbn`, `summary`, `price` and `published_on`.

**From the admin UI:** open `/admin/objects/book`, then **Views → Add a view** (or **Manage → Views → Add view**, which asks
for the object too). Choose
**Form** and give it a machine name (`main`). A new view starts with every field in one group: split it in
the **Visual** tab, or paste the layout in the **HTML layout** one, and save. **How it is written** lists
the tokens of the object. After saving, **Edit** on the view has a **Preview** tab: a new book form that
uses this view.

**From the console:** save the layout in a file, then:

```bash
symfony console metadata:view:save book main layouts/book.html
```

Open `/o/book/new`: the form follows the layout.

## The visual editor of a layout

The page of a form view has two tabs on one layout: **Visual**, and the HTML as it is saved.

- The groups are laid out as in the form: **Add a group**, then drag the fields into it. A field is dragged
  within its group, to another one, or to **After the layout**, the fields the layout does not place.
- Choose a group to change it: its title, its frame, whether it is beside the group before it, whether its
  fields are side by side, its order. **Add a field** and the arrows do what dragging does, with the
  keyboard or on a phone.
- The editor writes, and reads, only these elements: `<fieldset>`, `<legend>` with a text, `<div class="md-columns">` around
  groups or around fields, and the tokens. A layout holding anything else, such as a heading, a text or
  a class of its own, is not touched: the tab says so, and it is changed as HTML.
- The first change writes the whole layout again, one token a line.
- **Save and create a form** saves the view, then opens a new [form](forms.md#starting-a-form) with a copy of its layout.

## Writing a layout

### Tokens

- A token is the machine name of a field between braces: `{title}`. Spaces inside the braces are
  allowed: `{ title }`.
- A token is replaced by the whole **row** of the field: its label, its input, its help and its
  errors. The row is the same as in the plain form, so the field types work in a layout the same
  way: the autocomplete of a relation, the date picker, the choices of a select.
- Each field may appear **once**.
- To read the machine names off a form, open it as an administrator and press **Machine
  names** in its header: each label shows its name next to it.
- A layout says where the fields go, not which ones are shown: the fields it does not place are shown **after** it, in their usual order. A layout
  can name only the fields that matter, and the rest still shows up.
- A token goes in the text of the HTML, never inside a tag: `<div class="{title}">` is refused.
- A `{t:name}` token is not a field: it shows the text `text.<name>` in the user's language
  (`<legend>{t:sale}</legend>`). Define the text before saving the view; see
  [Languages](i18n.md#texts-in-layouts-tname).
- A `{block:name}` token shows a [block](admin.md#blocks-inside-the-content), a menu, a text or a tile of a
  dashboard, to whoever may see it: `{block:help}`. The block must be there when the view is saved.

### HTML

The layout is sanitized when it is saved, and what is stored is printed as it is. Most
structural and text elements are kept, as these were checked on the `view_layout` sanitizer:

| Kept | Removed |
|---|---|
| `div`, `section`, `fieldset`/`legend`, `details`/`summary`, headings, `p`, `ul`/`ol`/`li`, `table`, `strong`, `em`, `span`, `hr`, `br`, `a` (http/https links), `img` | `script`, `style`, `iframe`, `form`, `input`, `button` (it would submit the form) |
| the `class`, `id`, `title` and `alt` attributes | `style`, `on*` event attributes (`onclick`...), `data-*` attributes, `javascript:` links |

**Edit** on a view shows the layout as it was stored, so you can see what the sanitizer removed.

### Styling

The layout is placed in a `<div class="md-view-layout">` inside the form. The stylesheet gives a
layout these tools:

- `<fieldset>` with a `<legend>`: a framed group of fields;
- `class="md-columns"`: responsive columns, as many as fit side by side (at least 18rem
  each), one below the other on a narrow screen.

The fields themselves are rendered by the form theme of fedale/gridview-bundle, with its
`gv-form-*` classes, and coloured by its `--gv-*` design tokens: see
[Styles](architecture.md#styles). Any other class only has an effect if a stylesheet defines
it: add the rules to `assets/styles/app.css`, under `.md-view-layout`.

## Which view a page uses

An object can have several views. Each view has a **kind**, which says where it is used (`form`
or `grid`), and a name that is unique within its kind.

- `/o/<object>/new` and `/o/<object>/<id>/edit` use the object's **default** form view.
- `?view=<name>` uses another one, e.g. `/o/book/new?view=quick`. When no view has that name, the
  page answers 404. The query string stays on the form's URL, so the form is submitted with the
  same view and shows its errors there. **Save and new** on a new record reopens an empty form
  in the same view.
- When the object has no default view, the form shows the fields one after another, as before
  views existed.
- The grid works the same way, with a path instead of `?view=` (see [Grid views](#grid-views)):
  `/o/<object>` uses the default grid view, `/o/<object>/grid/<name>` another one.

The default is set as follows:

- The first view of a kind becomes its default.
- Marking another view as default (the **Default view** checkbox, or `--default` from the
  console) takes the flag off the previous one. Unticking the box on the default view does not
  remove the flag: mark another view instead.
- Deleting the default view leaves the object without one, until another view is marked as
  default.

A user who may read the records but not update them sees the same layout, with every input
disabled.

## Grid views

A grid view is written in YAML. It lists the columns of the grid, in order:

```yaml
columns:
  - title                                                 # a field: its label, filter and sort
  - { field: price, label: Price (€) }
  - { field: summary, renderer: truncate, options: { length: 60 } }
  - { field: status, renderer: badge, options: { tones: { published: success, draft: warning } } }
  - { field: published_on, renderer: date, options: { format: d/m/Y } }
  - { field: isbn, hidden: true }                          # off until the user turns it on
  - { name: author, label: Author, template: '{first_name} {last_name}' }   # a virtual column
sort: { published_on: desc }                               # optional: the initial order
page_size: 50                                              # optional: else the grids' settings, else 25
board: { group_by: status }                                # optional: the records in lanes too
options: { show_export: false }                            # optional: over the grids' settings
```

**From the admin UI:** **Views → Add a view → Grid**: a new view starts with every field of the object,
and is changed in the **Visual** tab or in the YAML itself (see [The visual editor](#the-visual-editor)).
**From the console:** `metadata:view:save book main grid.yaml --kind=grid`. The admin shows the
definition as it was written, comments included.

### The visual editor

The page of a grid view has two tabs on one definition: **Visual**, and the YAML as it is saved.

- On top, the first five records as the grid shows them, a moment after each change. They are read
  with your rights: a record or a field you may not read is not there. An error of the definition is
  told in their place. Nothing is saved until **Save**.
- The columns, in order: drag one by its grip, or choose it and use the arrows. **Add a column** offers
  the fields not listed yet, without the passwords, which cannot be shown; **Add a virtual column**
  makes one that joins several fields.
- Next to them the settings of the column chosen: heading, **Visible at first** (`hidden`), sorting,
  filter, folding order (`priority`), renderer with its options. **Grid settings** has the initial order, the rows per page and the
  [board](#the-board) and, folded by group, the [options](#options-of-the-grid) this view decides itself; the
  records on top stay a table, without the options.
- A change is written in the YAML and leaves the rest of it as it is, comments included. A setting at its
  default is not written. A YAML with an error is corrected in its own tab first.

### Columns

A column is a field name, or a map:

| Key | Description |
|---|---|
| `field` | The field shown. Its type gives the column its filter, its sort and its rendering |
| `name` + `template` | A **virtual column**: a name of its own (not a field's) and a text with a `{field}` token per field, e.g. `'{last_name}, {first_name}'` |
| `label` | The heading. Default: the label of the field, in the user's language (the name, for a virtual column). It may hold `{t:name}` tokens: `label: '{t:author}'` |
| `renderer` + `options` | How the cells are drawn, instead of the field type's rendering (see below) |
| `hidden` | `true`: the column is in the grid but off; the user turns it on from the **Columns** menu |
| `sortable` | `false`: the heading does not sort. Default `true` |
| `filter` | `false`: no filter for the column. Default `true` |
| `priority` | 0 to 100. Where the grids [fold their columns](settings.md#the-grids) on a narrow screen, the highest folds first, and `0` never does. Default: the column's position, so the first stays and the last folds first |

The fields a view leaves out are not in the grid: unlike a form view, a grid view is the whole
list. A write-only field (a password) cannot be listed. A
[`many_to_many`](field-types.md#many_to_many) field can: it shows the labels of the linked
records and filters on them, but it never sorts (`sortable: true` is refused, and so is a `sort`
on it); its renderer, if any, gets the labels as its text. A [`file`](field-types.md#file) field
follows the same rules: it shows a link to the file (with a thumbnail for an image), filters on
whether there is one, never sorts, and its renderer gets the original name as its text. With
`multiple`, the cell shows each file in turn, and a renderer gets the names joined by ", ".
A [`tags`](field-types.md#tags) field shows a badge per label, filters on the labels it holds
and never sorts; its renderer gets the labels joined by ", ".

### Virtual columns

A virtual column shows several fields as one: `'{first_name} {last_name}'` reads "Ada Lovelace".
A column of a field the user may not read ([restricted](access.md#restricting-a-field)) is left
out of their grid, and so is a virtual column joining one, with the initial sort on either.

- It **sorts** on its fields, in the order of the template: last name, then first name for
  `'{last_name} {first_name}'`.
- Its **filter** is a text filter on its fields joined by spaces, empty ones skipped: "lovel"
  and "ada lov" both find Ada Lovelace. A select is matched on its stored value, not its label.
- Its fields cannot be relations, `many_to_many`, `file` or `tags` fields: show them in a column of
  their own, where they filter on the related records, or on whether there is a file.

### Renderers

A renderer is PHP code registered under a name; a view only picks one and passes its options,
so a view never carries code.

| Renderer | Options | Draws |
|---|---|---|
| `truncate` | `length` (1–1000, default 80) | The text cut to `length` characters with "…"; the whole text in the tooltip |
| `badge` | `tones`: value → `neutral`, `info`, `success`, `warning` or `danger` | A badge (`gv-badge` of fedale/gridview-bundle) with the text shown (a select's label); the tone chosen by the stored value. Dark mode included |
| `date` | `format` (PHP date format, default `d/m/Y`) | A date, or a date and time, formatted: the view's format over the user's [date format](settings.md); a date and time in the user's time zone |

A developer adds a renderer with a class implementing
`App\Module\Record\UI\Grid\Renderer\CellRendererInterface` (`name()`, `options()`, `optionErrors()`,
`render()`): it is registered by itself, and accepted by the views from then on. `render()`
returns HTML, so it escapes what it prints. `options()` describes the options for the visual editor;
the texts it shows are `admin.view.editor.renderers.<name>` and `admin.view.editor.options.<option>` in
`translations/messages.<locale>.yaml`, the names themselves until they are there. `optionErrors()` returns texts or messages
(`App\Shared\Message\Message`, translated in `translations/errors.<locale>.yaml`): a message
is shown in the user's language, a text as it is written.

### The board

A `board` shows the records of a grid view as cards, in a **lane** per value of a field: the deals by
stage, the requests by state. The table stays one click away, on the switch above the grid.

```yaml
columns:
  - name
  - { field: stage, renderer: badge, options: { tones: { won: success, lost: danger } } }
  - amount
  - owner
sort: { close_date: asc }
board:
  group_by: stage                          # a select or status field: a lane per value
  title: name                              # optional: the column heading a card
  total: { field: amount, by: currency }   # optional: a total per lane, one for each currency
  default: true                            # optional: opens as a board (false: as a table)
```

| Key | Description |
|---|---|
| `group_by` | Required. A [`select`](field-types.md#select) or [`status`](field-types.md#status) field with 20 values at most. Its values are the lanes, in their order and with their labels; their colours are the `tones` of its column, when the view draws it as a badge. It needs no column of its own |
| `title` | The key of a column. Default: the first one shown, the lanes' own aside |
| `total` | `field` is a number (a computed one too), added up in each lane. `by` is a `currency` or `select` field: a lane has a total for each of its values, and none of them all |
| `default` | `true`: the grid opens as a board; `false`: as a table. Left out, the [grids' settings](settings.md#the-grids) decide, and a table when they say nothing. In any case `?view=board` or `?view=table` opens either |

- **Amounts in several currencies need `by`**: without it they are added together, whatever they are
  in. An amount without a currency is a total of its own, `50.00 (Currency: –)`.
- The filters, the search, the sort and the reader's rights are the grid's. A lane shows 20 cards, then
  **Load more**; its count and its totals are of all its records.
- The page takes the whole window, and the lanes share it: six fit in a window 1440 pixels wide. Those
  that don't are reached by scrolling the board sideways.
- A record with no value in the field, or with one no longer among its options, is in no lane: a notice
  above the board counts them.
- A reader who may not read the `group_by` field sees the table only. One who may not read the number,
  or what tells its amounts apart, sees no totals.
- The export is the grid's: every record of the filters.
- A card changes lane by dragging it, or from its **Move to…** menu: see below.

#### Moving a card

Moving a card writes the `group_by` field of its record, as saving its form would: the same
[permissions](access.md), [workflows](workflows.md) before and after, and history. Whoever may not
update the object's records, or not write that field, sees a board to read only.

- **A `select`** takes the value of the lane.
- **A `status`** takes the [transition](field-types.md#status) that leads there. With more than one, the
  board asks which; with none the user may take, the card goes back and says so.
- **Required fields of the new lane** are asked first, in a dialog: with `reason` required and its
  [condition](field-types.md#conditions) on `stage: lost`, moving a deal to **Lost** asks for the reason alone, and
  cancelling leaves the deal where it was. As in the form, a field whose condition is no longer met
  is emptied: a deal taken out of **Lost** loses its reason.
- **A refusal** (a workflow's `refuse`, a role that may not change that record) puts the card back and
  shows its message.
- **When someone else moved it first**, the card goes back and the board is read again.
- The order inside a lane is the view's sort: a card cannot be placed between two others.

### Options of the grid

`options` decides for this view alone what the [grids' settings](settings.md#the-grids) decide for an object, a
workspace or every one. A view wins over them all, and what it does not say is still theirs.

```yaml
columns: [title, stage]
page_size: 100
options:
  pagination_mode: infinite
  show_export: false
  page_sizes: [50, 100, 200]
  renderer: card
  renderers: [table, card]
  empty_text: { en: Nothing to do, it: Niente da fare }
```

- The keys are those of the table in [The grids](settings.md#the-grids), with the same values. Yes and no are `true` and
  `false`, a list is a YAML list, and a text is one for every language or a map of them: a language
  left out shows the text of the default one.
- `page_size` is not among them: it stays next to `columns`.
- `renderer` says how the grid opens. With a board, its `default` says it too: a view has one or the other.
  `renderer: board` needs a `board`.
- The settings of the object name, under each field, the views that decide it themselves.
- Hiding a control is not a permission, here as in the settings.
- An older version of the application refuses a view with `options`: a package that has one must
  [require](packages.md) the version that brought them.

### One grid per view

- `/o/<object>` shows the **default** grid view; `/o/<object>/grid/<name>` any one. The grid's
  sort, page and filter links stay on that page. (`?view=` is not used for grids: the grid
  itself uses it to switch between the table, the cards, the list and the [board](#the-board): which of them
  it offers is in the [grids' settings](settings.md#the-grids).)
- The **Views** page of Records (`/views`) lists the grid views of every object the user may read.
- When an object has several grid views, the page shows them side by side above the grid, the
  default one first.
- Each view other than the default has its own saved searches and column preferences: they
  name columns the other views may not have.
- The export follows the view: its columns, its renderers (as text: "owner…" for a truncated
  e-mail), its virtual columns. In Excel, a number field is a number, whatever the separators on the
  page, unless a renderer draws it; every other field is text, so a code such as `00184` keeps its zeros.
- Without a grid view, the grid shows a column per field, as before views existed.

### Rules checked on save

Every error is reported at once, under the definition:

```
Column #1: object "book" has no field "nickname".
Column "author": "author" is a field of "book": a virtual column needs a name of its own.
Column #3: "renderer" must be one of badge, date, truncate.
"sort": "isbn" is no sortable column of the grid (nor created_at, updated_at).
```

Also refused: a field listed twice, a write-only field, a package without tokens or with a
relation, a `many_to_many` or a `file` field, a `many_to_many` or `file` column marked
`sortable: true`, unknown keys
and renderer options, a sort direction other than `asc`/`desc`, a
`page_size` outside 1–500, an `options` key that is no setting of the grids or has a wrong value, a `priority` outside 0–100, a `board` on a field that makes no lanes or has more than 20 values, its `title`
no column of the grid, its `total` no number.

## Rules checked on save (form views)

| Rule | Error |
|---|---|
| The name is a machine name: 2 to 50 lowercase letters, digits and single underscores, starting with a letter | `Invalid name "Main view"...` |
| The layout is not empty, at most 20,000 characters | `This value should not be blank.` |
| Every token names a field of the object | `View "main": object "book" has no field "nickname".` |
| Every `{t:name}` token names a defined text | `View "main": {t:sale} is no text: define "text.sale" in en first (Manage > Translations > Custom text).` |
| At least one field is placed: a layout without tokens is most often the YAML of a grid | `View "main": the layout places no field. A form view is HTML with a {field} token...` |
| A field is placed once | `View "main": the field "title" is placed more than once.` |
| Tokens are in the text, not inside a tag | `View "main": {field} tokens go in the text, not inside a tag or an attribute.` |

Saving a view with the name of an existing one (same kind) replaces its layout. A view's name
and kind cannot be changed: create a new view and delete the old one.

## Console

```bash
# Create or replace; the layout comes from a file, or from the standard input with "-"
symfony console metadata:view:save book main layouts/book.html
echo '<fieldset><legend>Quick</legend>{title} {price}</fieldset>' \
    | symfony console metadata:view:save book quick - --default

symfony console metadata:view:delete book quick

# A grid view: --kind=grid, the definition in YAML
symfony console metadata:view:save book main grids/book.yaml --kind=grid
symfony console metadata:view:delete book main --kind=grid
```

See [`metadata:view:save`](console.md#metadataviewsave) and
[`metadata:view:delete`](console.md#metadataviewdelete) for every option.

## Renamed fields

Renaming a field rewrites the views of its object: the `{field}` tokens of a form view (the rest of
the HTML stays as written), the columns, `{field}` tokens and sort of a grid view (its YAML is
written again: its comments are lost). A field placed by a view cannot be archived until the view
no longer places it. See [Renaming and archiving](lifecycle.md).

## Under the hood

| Piece | Where |
|---|---|
| Storage | `core.metadata_view`: `object_id` (cascade on delete), `kind`, `name`, `source` (form: the sanitized HTML; grid: the YAML as written), `definition` (grid: the compiled definition, JSONB), `is_default`; unique on `(object_id, kind, name)` |
| Model | `ViewDefinition`, part of the `ObjectDefinition` aggregate like the fields; `ObjectDefinition::saveView()` checks the tokens and keeps one default per kind |
| Sanitizing | `SaveViewHandler`, with the `view_layout` sanitizer of `config/packages/html_sanitizer.yaml` |
| Grid definitions | `GridViewCompiler` (Metadata) checks and compiles them; renderer names and options are checked through `GridRendererCatalogInterface`, implemented by `GridRenderers` (Record), and the options of the grid through `GridOptionCatalogInterface`, implemented by `GridOptions` (Record), which reads the declared settings |
| Visual editor of a layout | `form_view_editor_controller.js`, with `assets/form_view/model.js`, which reads the HTML into groups or says it cannot, and `assets/editor/groups.js`, which draws them; both are the forms' editor's too; what it offers comes from `FormViewEditor` (Admin) |
| Visual editor of a grid | `grid_view_editor_controller.js`, which reads and writes the YAML through `assets/grid_view/model.js`; what it offers comes from `GridViewEditor` (Admin), the preview from `GridViewPreviewController` (Record), which compiles the definition with `MetadataManagerInterface::readGridView()`. The controls are shared with the dashboards' editor (`assets/editor/visual_editor.js`) |
| Read side | `ObjectDefinitionDto::$views` and `view(ViewKind $kind, ?string $name)`, served from the cached metadata snapshot; a change drops the cache like any metadata change. A grid view carries `ViewDefinitionDto::$grid` (`GridViewDto`, `GridColumnDto`) |
| Rendering | Form: the Twig function `record_form_layout(form, layout)` (`RecordFormLayout` in the Record module), called before `form_rest()` in `templates/record/form.html.twig`. Grid: `RecordGridFactory::create($object, $view)` builds the columns; `DbalRecordGridSource` filters a virtual column on its fields (passed in the grid's model, checked against the object) |
| API | `MetadataManagerInterface::saveView()` / `deleteView()`, the same calls the admin UI uses |

The record pages read the views through the localized registry, with the `{t:name}` tokens
already replaced in the user's language: see [Languages](i18n.md#under-the-hood).

Layouts are not Twig. Only the `{field}` and `{t:name}` tokens are replaced: `{{ }}`, `{% %}`, filters and
functions are kept as plain text. A layout written in the admin UI therefore cannot run code on
the server.

A form is laid out the same way, with a `layout` in its definition: see
[Forms](forms.md#layouts).

## Not yet

- Views of other pages: a record's detail of its own, cards (a form's records are read on its
  [view](forms.md#the-view-of-a-form)). `ViewKind` is the place where such kinds
  will be added.
- Grid views: virtual columns over relations or many-to-many fields. (Counts and sums of related
  records are [rollup](field-types.md#rollup) fields, columns as any.)
