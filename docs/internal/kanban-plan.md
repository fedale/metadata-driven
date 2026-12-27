# Plan: kanban, as a renderer of gridview-bundle

Status: **approved** on 2026-12-27, with every recommended choice. Phase 1 done in gridview-bundle (branch
`board_renderer`, not released); phase 2 done (branch `board_views`); phase 3 done (the bundle's
branch `board_move`); phase 4 written (the application's branch `board_move`), awaiting review. None is
merged: the application waits for the bundle's 1.15.0. See "Phase 4 as delivered" at the end.

Asked on 2026-12-26, for the pipeline of `fedale/crm`: the opportunities in a column per stage, with
totals per currency and a filter on the owner. The user prefers a renderer in gridview-bundle to a
package of its own.

## The idea

A board is another way of showing a grid. gridview-bundle already has that notion: `table`, `list` and
`card` are renderers, chosen by `display.renderer`, switched by the user with `{viewSwitcher}` and kept in
the URL (`?view=`). The board is a fourth one, `board`: same columns, filters, search, sort and
permissions, with the cards laid out in **lanes**, one per value of a field.

What it adds to the other three, and why a template is not enough:

- **It reads by lane.** The others show one page of rows. A page of 25 split by stage would show whatever
  stages those 25 have, so each lane needs its own rows, count and "show more".
- **It can write.** Dragging a card changes a value. The bundle only says "this row, from this lane to
  that one"; the application writes it, or refuses.

"Lane" is the word in the code: "column" already means a grid's column.

## Who does what

| gridview-bundle | metadata-driven |
|---|---|
| Lanes, cards, counts, "show more" | Which field makes the lanes (YAML of the grid view) |
| Shows the totals it is given | Computes them, per currency, within the reader's rights |
| Drag, "Move to…" menu, putting a card back | Writes through `RecordManager`: rights, workflows, history |
| Shows the refusal's message, or the form it is sent | Says why it refused, or asks for the missing fields |
| `gv-board*` styles, dark mode, en/it texts | Nothing of its own beyond the options |

## In the bundle

### Options

```php
'display' => ['renderer' => ['default' => 'board', 'map' => [
    'board' => [
        'laneField'  => 'stage',
        'lanes'      => [['value' => 'new', 'label' => 'New', 'tone' => 'neutral'], /* … */],
        'laneSize'   => 20,          // cards read at a time in a lane
        'titleField' => 'name',      // as in `card`; `template` too
        'move'       => ['url' => '…', 'token' => '…'],   // absent: read-only
    ],
    'table' => [],
]]],
```

`GridOptionsValidator` checks this bag (today a renderer's bag is not checked), and `RendererUiSetting`
gets the new name, with its en/it labels.

### Reading

- For each lane, the grid's own `GridQuery` plus one criterion, `laneField = value`: `count()`, then
  `fetch()` of `laneSize` rows. **Any existing `GridDataSourceInterface` works as it is.**
- `LaneSummaryInterface`, optional on a source: the count and the totals of every lane in one query.
  Without it, a count per lane and no totals.
- Records whose value is in no lane (none, or an option since removed) are counted in a notice above the
  board, so that none disappears silently.
- "Show more" asks `?_lane=<value>` with the next page, through the grid's own route, and gets the cards
  as an HTML fragment, as `?_children=` does: a Turbo Stream would not work on a grid with Turbo off. A
  value that is not one of the configured lanes is refused.
- `{pagination}`, `{pageSize}` and `{columnVisibility}` render nothing on a board, as the last one
  already does on cards. The export is unchanged: every row of the filters.

### Moving

- A new `gridview-board` Stimulus controller, with native HTML5 drag and drop as the reordering of the
  columns has. That does not work on touch screens nor from the keyboard, so every card also has a
  **"Move to…"** menu, and a live region announces the outcome.
- The card moves at once and is marked as saving. The request carries the row's id, `from`, `to` and the
  token. The answers:

| Answer | The board |
|---|---|
| 204 | Reads both lanes again: counts, totals, order, and a card the filters now exclude |
| 422 with a message | Puts the card back and shows the message |
| 409 | Someone moved it first: puts it back, reads both lanes again |
| 200 with HTML | Opens it in the bundle's dialog; closing it puts the card back |

## In the application

### The grid view

```yaml
columns: [name, company, amount, currency, close_date, owner]
sort: { close_date: asc }
board:
  group_by: stage                          # a select or a status field
  title: name                              # optional: a column, the first by default
  total: { field: amount, by: currency }   # optional
  default: true                            # optional: opens as a board, not as a table
```

- `board` is a new optional key of the existing `grid` kind, not a new `ViewKind`: the table stays one
  click away, and the views, exports and navigation links work as they do.
- Lanes are the field's options, in their order, with their translated labels. The colours are the
  `tones` of that field's `badge` renderer, when the view has one.
- The visual editor of grid views (v1.13.0, after this plan was written) offers the key in **Grid settings**;
  its preview stays a table.
- `GridViewCompiler` checks the key. A field's renaming follows it (`DefinitionRewriter::gridField()`), and
  its archiving is held back (`MetadataUsages`). A view compiled before has no `board`: no migration.

### Totals, never across currencies

- `by` makes one amount per currency in each lane: `EUR 12,000 · USD 4,500`. There is no converted nor
  grand total.
- `RecordFinderInterface::aggregate()` groups by one field only, and its filters are not the grid's. So
  `DbalRecordGridSource` implements `LaneSummaryInterface` with a query of its own, on the same filtered
  rows as the cards, grouped by lane and currency.
- A reader who may not read the amount **or the currency** sees no total: without the currency, the
  amounts would be mixed.

### Permissions

- A lane field the reader may not read: no board, the table only.
- No update permission on the object, or no write permission on the lane field: a board without moves.
- Conditions on records (row policies) are checked on the move, as for any update.

### The move

A `POST` route on the object, behind the same permission as an edit:

1. The record's current value is read under a lock (`DbalRecordStore::lockedValue()` exists). If it is no
   longer `from`: 409.
2. A **select** is written with `RecordManager::update()`, so the `before` workflows, the history and the
   `after` workflows run as from the form. The rules of the CRM hold with no code of theirs here.
3. A **status** field changes by its transitions only: the move takes the transition between the two
   states (`RecordTransitionsInterface::apply()`). None: 422. More than one: the dialog asks which.
4. If the new value makes other fields required (`condition` in the metadata) and they are empty, the
   answer is a small form with those fields alone: moving to *Lost* asks for the reason. It comes from the
   metadata, so it works for any object.
5. A refusal, by a workflow or a validation, is a 422 with its message in the reader's language.

## Phases, a branch each

1. **Bundle, the board to read**: renderer, lanes, "show more", summaries, styles, texts, docs. Data
   sources only (choice 3).
2. **App, the board to read**: the `board` key, the lanes, the totals, the permissions; docs of the views,
   the admin's help and the MCP guide. Usable from here.
3. **Bundle, the move**: the controller, the menu, the answers. Release 1.15.0 with phase 1.
4. **App, the move**: the route, selects and statuses, the form of the missing fields.
5. **The CRM**: a `pipeline` grid view with its navigation link, and the README's "There is no kanban"
   removed.

Phases 2 and 4 are developed against a linked bundle and merged after its release: the application's
`composer.json` must name a published version.

## Tests

- Bundle, unit: the query of each lane, the refused lane, the option checks, the fallback without
  `LaneSummaryInterface`, the records in no lane.
- App, HTTP: lanes and counts under filters and row scopes; totals of two currencies never added up; no
  total without the right to the currency; a move refused by a workflow leaves the record as it was; 409;
  a status move with none, one and two transitions; the missing reason asked for, then written.
- CRM: a move to *Won* sets the probability, the closing date and a line of the stage history.
- In a browser, on a throw-away database: drag, the menu from the keyboard, a narrow screen, dark mode.

## Choices (the user took the first of each, on 2026-12-27)

1. **Where the board is declared**: a `board` key in a grid view; or a new view kind, `board`, which would
   repeat columns, sort and filters and need a change of the package format.
2. **Dragging**: native, plus the menu, with no dependency; or SortableJS, which adds dragging on touch
   screens for one more library in the bundle.
3. **Doctrine entity grids**: later, if a host needs them, the renderer falling back to the table there; or
   in phase 1, which also means lane queries and summaries for `EntityDataProvider`.
4. **The CRM's version**: the board goes into 1.0.0, not published yet, which then waits for phase 5; or
   1.0.0 is published now and the board comes with 1.1.0.
5. **Fields that make lanes**: `select` and `status`; or also relations (a lane per owner), whose lanes
   are unbounded and need a limit and a search.

## Limits known at the start

- No manual order within a lane: the cards follow the grid's sort. It would need a position on every
  record.
- One query for the total, one for the summaries and one per lane with records at each load. At most 20 lanes: a field with more options
  is refused when the view is saved.
- No live update when someone else moves a card: the 409 covers the conflict. The bundle's Mercure refresh
  does not serve data-source grids.
- An application older than phase 2 refuses to install a package whose view has `board` ("unknown key").
  The format does not change, since a view's source is free text to it, so the package's README must name
  the version it needs.

## Left out

Limits on the cards of a lane, lanes across (a second grouping), collapsing lanes, adding a card from a
lane, editing on the card, several pipelines. None is needed for what was asked.

## Phase 4 as delivered

- One route for every board, `POST /o/{object}/move/{field}`: the field makes the lanes, so the view is
  not named. Its token is a session one (`record_move`): the stateless `submit` needs the script that
  completes it in a form.
- **The missing fields are asked before anything is written.** An update validates only the values it
  carries, so a stage sent alone to *Lost* would pass without its reason: `RecordMover::missing()` looks at
  the required fields whose condition the new value meets and that are empty. Conditions do not chain, so
  one question is enough. A field the user may not write is not asked, as their form does not.
- `RecordTransitionsInterface::apply()` takes other values to write with the transition.
- The lane is checked twice: when the move arrives, and again on the locked row before the write.
- A refusal by a workflow, a policy or a restriction is a message; only an error on a field of the dialog
  shows in the dialog's form.
