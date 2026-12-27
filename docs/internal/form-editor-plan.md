# Plan: the Views page, forms from a view, the visual editor of the forms

Status: approved on 2026-12-27 with every recommended choice. It is phase 3 of
[view-editor-plan.md](view-editor-plan.md), with two additions asked with it.

## What was asked

1. The visual editor on `/admin/forms/new`, as on `/admin/objects/<object>/views/new/form`, and on the page of an
   existing form.
2. **Views** in the sidebar of Manage, after Objects and Forms: every view listed, and a new one created from there.
3. Possibly, a form created starting from a view.

## Today

- The views are reached one object at a time (`/admin/objects/<object>/views`).
- `/admin/forms/new` opens on an example about an `account` and a `profile`, objects the workspace may not have. The form is
  YAML only; **Preview** shows the saved form, so a new one has none.
- A form view is the layout of one object's record. A form has a root object, and sections holding the records of other
  objects. The layout of a form's node is written like that of a form view, so it can be copied.

## Phase 3a: the Views page, and forms that start from something

**Manage > Views** (`/admin/views`, permission `admin.metadata`), after Forms:

- one table for all objects: object, name, type (grid or form), whether it is the default; filters by text and by type;
- the name opens the view's editor; **Open** shows a grid view on the records;
- **Add view** asks the object and the type on one page, then opens the editor there is today;
- saving comes back to the page one started from: this one, or the object's Views page, which stays.

**A form from a view.** **Create a form** on a form view, in the list and on its page, and **Save and create a form**
on a view being written. It opens `/admin/forms/new?from=view:<object>.<name>` with a definition proposed and not saved:

- `object` is the view's object, `label` its singular;
- `layout` is the view's. It names the same fields with the same tokens;
- `fields` is left out (every field, as the view shows them), unless the view places a system field: then all are listed,
  since a form shows those only when named;
- no sections: they are added in the editor.

It is a **copy**: changing the view later does not change the form, nor the other way round.

**A new form** starts from a choice, as a new dashboard does: an object, a form view, or the commented example.
`?from=object:<name>` proposes the object with all its fields. Choosing again asks first when something is already written.

Tests: the page and its permission; both proposals saved as they are for each object of the test workspace; a view placing a system field.

### As delivered

- On a view's page there is one way only, **Save and create a form**, new view or not: a link would have lost
  the changes not saved.
- A view's page opened from the list carries `?list=1`, to come back to it.

## Phase 3b: the visual editor, structure

A **Visual** tab beside YAML, for new and existing forms. The YAML stays the only truth, as in the other editors:
each change writes its own value and the comments stay.

- **The tree**: the root and its sections, nested as in the page. Add, remove, move among siblings.
- **Add section** offers only what is possible under that node: the objects with a relation pointing at its object, each with
  its `via`. Label and machine name are proposed. No section is offered beyond the fourth level.
- **A node**: label, description; for a section one record or many, and with many `min` and `max`.
- **Its fields**: shown or not, their order, required by this form. Those the object requires cannot be taken away or made
  optional; the editor says why. The `via` field is not listed: the form sets it.
- **Service fields**: name, type, label, required, when it is asked. `settings` stay in the YAML, and are kept.
- **Arrangement**: 1 to 4 columns, or on one line for a section. A node with a `layout` says so; its arrangement comes
  with 3c.
- Values at their default are not written. A YAML with an error is corrected in its own tab first; a key the editor does not
  know is left as it is.

A field taken away, or a section removed, also leaves the `required` list and the `layout` that name it, or saving would be refused.
Where that layout is not one the editor can write back, the field stays and the editor says to change the layout first.

The cards **Form structure** and **Objects and relations** below the editor stay: they help whoever writes YAML.

Tests: the model by node, as for the views (each change on commented YAML, block and inline style, nested sections); the
catalogue over HTTP; a form with a nested section of rows built in the browser only.

### As delivered

- A field taken away leaves any layout, also one the editor could not write back: only its `{token}` goes, the HTML around
  it stays. So it is never held back by the layout, as planned at first.
- A name is written once it is whole (on leaving the field, Enter or Ctrl+S), since the layouts follow it, and refused when it is
  not valid or taken.
- A definition about an object the workspace does not have, as the example may be, asks for an object to start over.
- The writing in the YAML shared with the grid views is in `assets/editor/yaml_model.js`; the limits of a form are constants of
  `FormNodeDto`, for the compiler and the editor alike.

## Phase 3c: the visual editor, layouts and preview

- **Groups** is a third arrangement of a node: the groups editor of the form views, with the node's fields, its service fields and,
  in a section, its nested sections. Not in the root, whose sections are cards of their own.
- A layout holding other HTML is kept and edited in the YAML tab, as in the form views.
- `columns`, `inline` and `layout` exclude each other: choosing one removes the others, with a confirmation when a
  layout would be lost.
- **Preview** shows the form **as written, not as saved**, a new one too: drawn when the tab is opened, inputs disabled, nothing
  to submit. A definition with errors shows them there.

On the server: `MetadataManagerInterface::readForm()` compiles without saving, as `readGridView()` does, and a
preview controller in the Record module, for administrators only, draws it with the page of the forms. No record is read.

Tests: the preview of an unsaved definition saves nothing; its errors; who may not administer is refused.

### As delivered

- Choosing **In groups** starts with one group holding every field and service field, side by side if they were on columns.
- Removing the last group removes the layout, and two neighbours without a frame become one: the layout in the YAML has
  nothing to tell them apart.
- The groups are drawn by `assets/editor/groups.js`, for this editor and the one of the form views.
- The preview shows a row in every section of rows, also when none is asked, or their fields would not be seen.
- Its labels are not translated, since the translations belong to a saved form; the `{t:name}` texts are, by `FormLocalizerInterface`.
- It is at `/admin/form-preview`, since under `/admin/forms/` it would hide a form of that name.

## In every phase

No migration and no change to the YAML of forms and views, so nothing for the packages. Texts in English and Italian; `docs/forms.md`, `docs/views.md`,
the index of the admin pages, the changelog and `status.md`. A branch per phase, tried by the user before the next.

## Left out

- A view with sections of its own, defined apart from any form: a form already has its view (`/f/<form>/<id>`).
- A form that follows the view it comes from.
- `settings` of the service fields in the visual editor.

## Decided (2026-12-27)

The recommended choice in each.

1. **Order**: 3a, 3b, 3c. *Recommended*: 3a is the smallest, is useful alone, and gives 3b its starting point.
2. **A form from a view is a copy** (*recommended*), or stays linked to it. A link would let a change to a view
   break, or change unseen, a form that writes data.
3. **Which views can start a form**: form views only (*recommended*), or grid views too, taking just their fields. A
   grid often leaves out required fields, which the form would have to add back.
4. **Preview**: of what is written, when its tab is opened (*recommended*), or live beside the editor as for the grids. The
   tree and the fields already need the width, and a form is long.
