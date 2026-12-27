# Plan: a visual editor for the views

Status: **approved** on 2026-12-27, with the recommended choices. Phase 1 is merged (branch `grid_view_editor`,
2026-12-27); phase 2 too (branch `form_view_editor`, 2026-12-27).

A grid view is written in YAML, whose keys one has to remember. The aim is to write one without
knowing the syntax, with the YAML still there for whoever prefers it. The type is chosen before the
definition (branch `record_views`), so each type can have an editor of its own.

## What there is to build on

- The dashboards' editor: two tabs, **Visual** and YAML, on one textarea. `dashboard_editor_controller.js`
  reads the YAML and writes each change back in it; `assets/dashboard/model.js` does it with the
  `yaml` library, so the comments and the keys not touched stay. Undo, dragging, buttons for the keyboard.
- `form-editor` (CodeMirror) and `admin/_yaml_editor.html.twig`, the YAML tab itself. The page of a view
  still has a plain textarea.
- `GridViewCompiler`, which checks a definition and reports every error at once. It stays the only judge:
  the editor offers, the server decides.

## Phase 1: the grid views

The page of a grid view gets the two tabs.

- **Columns**, a list in the order of the grid: dragged by a grip, or moved with buttons; removed with a button.
- **Add a column** offers the object's fields not listed yet. Passwords are not offered: they cannot be
  shown. **Virtual column** asks for a name, a label and a template, its fields chosen from a list.
- Each column, once chosen: label, **visible at first** (`hidden`), sortable, filter, renderer and its options.
  What a type does not allow (sorting on tags, files, many-to-many) is not offered.
- **Grid**: the initial sort and the rows per page.
- A new view starts with every field of the object, to take away from, rather than from an empty list.
- A key left at its default is not written: `- title`, not `- { field: title, hidden: false }`.
- **Preview**: the grid itself with the first records and the rights of whoever writes, a moment after the last change.
- A YAML with an error is corrected in its own tab first, as for the dashboards.

To do on the server: a catalogue for the editor (the fields with what each allows; the renderers with
their options, which `GridRendererCatalogInterface` does not describe today, only checks), and a
preview that compiles a definition without saving it.

Tests: the YAML written for each change, comments kept (JavaScript model); the catalogue and the preview over HTTP;
the preview showing no field its reader may not read.

### As delivered

- The preview is above the columns, as wide as the editor, not beside them: a grid needs the width. It has
  five records at most, and leaves out the columns hidden at first.
- `GridViewPreviewController` is in the Record module, where the grid is; `MetadataManagerInterface::readGridView()`
  compiles without saving. The renderers describe their options with `CellRendererInterface::options()`.
- What the two visual editors share was taken out of the dashboards' (`assets/editor/visual_editor.js`).
- The model has tests of its own, run by node through `ViewEditorModelsTest` (skipped where there is no node).

## Phase 2: the form views

- Done with phase 1: a layout without any `{field}` token is refused, with a
  message saying that a form view is HTML with tokens. Today a grid's YAML pasted there is saved, and shown as text
  above every field.
- The editor: groups with a title, side by side or one below the other, the fields dragged into them. It writes only
  the HTML it can read back (`fieldset`, `legend`, `md-columns`, tokens); a layout holding anything else
  is edited as HTML, so that nothing is lost.

### As delivered

- One group with every field to start from, as a new grid view starts with every column.
- The groups are drawn as the form lays them out, so there is no live preview: the **Preview** tab shows the
  view saved. A group may also put its fields side by side, and fields may go without a frame.
- `assets/form_view/model.js` reads the HTML without the browser's parser: a small grammar, all it does not know being
  refused. Its tests run by node with those of the grid (`ViewEditorModelsTest`).
- The HTML tab is CodeMirror without a language: the tags and the tokens are marked as inside a form's YAML.

## Phase 3, if asked

The same for the forms (`/admin/forms`): sections and relations make it a larger work, with a plan of its own:
[form-editor-plan.md](form-editor-plan.md).

## Decided (2026-12-27)

1. **The preview of a grid** is live, beside the editor: about a third of phase 1.
2. **A new grid view** starts with every field of the object.
3. **A form view without any token is refused** from phase 1. It also applies to `metadata:view:save` and to
   the packages: an installed package with such a layout could be refused at its next upgrade.
