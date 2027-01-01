# Admin UI

The no-code builder at `/admin`, **Manage** in the top bar (its first link), does what the [console commands](console.md) do, from the browser.
Every change takes effect at once, in one transaction with the DDL it triggers, exactly as from the
console. It needs the `admin.metadata` permission (or `ROLE_SUPER_ADMIN`), see
[Users and permissions](access.md).

The admin's sections are in the sidebar of every page, under **Manage** (open on the admin's own
pages, closed elsewhere), each entry shown to whoever holds its permission: **Objects**
(**List**, `/admin/objects/list`, the first page `/admin` leads to, and **Groups**, `/admin/objects/groups`), **Forms**, **Views**, **Dashboards**, **Translations**, **Navigation**, **Blocks**, **Packages**
(`admin.metadata`), **Members** (`admin.members`), **Roles** (`admin.roles`), **Workflows**
(`admin.workflows`), **History** (`admin.history`), **API** (`admin.api`), **Settings**
(`admin.settings`); the page open is marked.
Next to each page's title, its **Add …** button where it makes something: **Add object**, **Add
form**, **Add view**, **Add dashboard**, **Add package** and **Add workflow** open their page, **Add group**, **Add section**, **Add member**, **Add
role** and **Add key** lead to the form at the bottom of the page. **Settings** is also linked in
the top bar.

## Objects — `/admin/objects/list`

The list of objects, with their machine name, table, number of fields and number of records (the
deleted ones left out), and **Show records**, their grid. **New object** asks for the machine name, the two labels and the **Key**, the type of the
records' id: a UUID made by the application (the default), or an integer the database numbers (1,
2, 3…), fixed once the object exists (see [Field types](field-types.md#keys)). The labels are written in
the default language (English); **Translations** gives them their text in the other languages.
Under them, the **Database tables**, greyed: the tables loaded into the data schema by hand that
no object owns yet, with their columns, an estimate of their rows, and whether they can become an
object; each one has a page at `/admin/tables/<table>` (see [Tables loaded into the
database](database-tables.md)); with none, the section says where to load them. A table that
can become an object has **Make it an object…**: the field each column becomes, tried first, then
adopted (see [Adopting a table](database-tables.md#adopting-a-table)). Then the **Archived** objects, each with **Restore** (see [Renaming and archiving](lifecycle.md)).

## An object — `/admin/objects/<object>/…`

An object has five pages, one per entry of their sidebar (**Fields** and **Views** with how many
there are, the current one marked): `/admin/objects/<object>/fields`, `/views`, `/grids`, `/label-search` and
`/other`; `/admin/objects/<object>` leads to the fields. Whoever holds `admin.portal` gets a sixth,
**Portal** (`/portal`): whether the object's records sign in to the [portal](portal.md), and its
email field. Next to the title, **Return to Objects**
(back to `/admin/objects/list`) and **Show records** (its grid). A change made on a page comes back to it.
**New object** (`/admin/objects/new`) has **Return to Objects** next to its title too.

| Page | Part | What it does | Console equivalent |
|---|---|---|---|
| Fields | Fields | Every field with its column, type, rules and settings; **Add a field**, **Edit** (label, rules, settings, condition, restriction, machine name, archive); the archived fields, with **Restore** | `metadata:field:create`, `metadata:field:rules`, `metadata:field:condition`, `metadata:field:restrict`, `metadata:list <object>` |
| | Pointed at by | The relation and `many_to_many` fields of other objects pointing at this one, with their delete rule | |
| Views | Views | The layouts of the record form and the columns of the record grid; **Add a view**, **Edit**, **Delete** (see [Views](views.md)) | `metadata:view:save`, `metadata:view:delete` |
| Label & Search | Labels | Rename the singular and plural labels | |
| | Record label | The field that names the records in relations and lookups | `metadata:object:label` |
| | Search | The search handler and the searched fields (a relation or a many-to-many field, ticked, is searched on the labels of its records); the search indexes follow | `metadata:object:search` |
| Other | Unique together | The sets of fields no two records may share all the values of, each with **Remove**; **Make unique together** adds one from the fields ticked (at least two) | `metadata:object:unique` |
| | Table | Whether the table matches the metadata; **Apply** adds what is missing | `schema:sync <object>` |
| | Machine name | Renames the object, its table and everything named after it | `metadata:rename <object> <new-name>` |
| | Archive | Takes the object out of the application, its records kept; refused while a relation or a form uses it | `metadata:archive <object>` |

The **Table** section never drops anything: differences that would lose data (a column the metadata
does not define, a column defined differently) are listed, and only
`schema:sync --allow-destructive` applies them.

## A new field

1. **Add a field** shows the field types with a one-line description.
2. The form of the chosen type asks for the machine name, the label, *required* and *unique*, then
   the type's own settings: maximum length for a text, decimals for a number, the options of a
   choice (one per line, `value | label`), the related object and the delete rule of a relation...

The settings part of the form is generated from the settings each field type declares
(`FieldTypeInterface::settingDefinitions()`): a new field type shows up in the admin with its
settings without any change to the admin. Its name, description and settings are shown as the
field type declares them, in English, until `translations/field_types.<locale>.yaml` translates
them (see [Languages](i18n.md#the-texts-of-the-application)).

Errors appear next to the input they concern: an invalid or taken name, a missing label, a
setting the field type refuses (duplicated option, decimals out of range, unknown related object).
They're in the administrator's language (see [Languages](i18n.md#error-messages)).

## Views — `/admin/views`

The views of every object in one table, with their object, type and whether each is the default. A search box filters them
by name or object, a menu by type. A name opens the view's page, **Open** shows the records with a grid view, and
**Create a form** starts a [form from a form view](forms.md#starting-a-form). **Add view** asks for the object and the
type, then opens the page of the new view. What is opened from here comes back here once saved or deleted.

An object's own views are also on its **Views** page (`/admin/objects/<object>/views`). There **Add a view** takes two steps: first the type, **Grid** (the columns of the record grid) or **Form**
(the layout of the record form); then a machine name, the definition, and whether it is the default
view. A form view is an HTML layout with a `{field}` token per field, with a
[visual editor](views.md#the-visual-editor-of-a-layout) of its groups; a grid view is a YAML list of
columns, with a [visual editor](views.md#the-visual-editor) too and a preview of the first records, and may show them in lanes ([board](views.md#the-board)); a new one starts with every field. **Change the type** goes back to
the first step; the type of a saved view does not change. **How it is written** lists the fields of the object. **Edit** changes the definition and the default
flag, links to a preview (a new record with the form view, the grid with the grid view) and has
the **Delete** button; on a form view, **Save and create a form** goes on to a form with the same layout. A grid view's errors are all shown at once under its definition. See
[Views](views.md) for how to write a view and which view a page uses.

The object's **Grids** page (`/admin/objects/<object>/grids`), next to its Views, sets how all its grids look and behave: the
same options as **Settings** above a grid (see [The grids](settings.md#the-grids)).

## Forms — `/admin/forms`

The forms: one form writing a record and the records related to it. A new form starts
from an object, from a form view, or from a commented example (see [Starting a form](forms.md#starting-a-form)). A form's page is its editor, in these tabs:
**Visual**, with a card per section to add, fill with fields, lay out in groups and set up (see [The visual editor](forms.md#the-visual-editor)), and the YAML with line numbers,
colours, Format and full screen; a third tab is a [preview](forms.md#the-preview) of the form as written, before it is saved. Under it the structure of the saved
definition, the objects with their fields and relation fields (the form's own first, searchable),
and **Delete form**. Saving reports every error of the definition at once, those of the `layout`s
included. See [Forms](forms.md#admin-ui-and-console) and its [Layouts](forms.md#layouts).

## Dashboards — `/admin/dashboards`

The dashboards: pages of tiles showing numbers, charts, tables and records of the objects. A dashboard's page
is its editor, in two tabs: **Visual**, where tiles are added, dragged, resized and set up with a live
preview, and the same YAML editor as a form's; under them, every object with its fields and their
types, an example, and **Delete dashboard**. **Propose a dashboard**, on the page of an object or of a
form, opens a first one ready to change. Saving reports every error at once. The dashboards members make
[for themselves](dashboards.md#dashboards-of-ones-own) are not here. See [Dashboards](dashboards.md).

## Groups of objects — `/admin/objects/groups`

Named sets of objects, under **Objects** in the sidebar as **Groups**. Each group has a name
(lowercase, `shop`, fixed once created) and a label, and holds any objects you choose; an object
may be in any number of groups. The page shows a card per group, by label:

- **Add group**, over the page, asks for a label and a name in a dialog.
- A group's card: its label, which you edit in place and save with **Rename**, its name, and on
  the right the bin to delete it (its objects stay, out of it).
- Its objects, one a row, with × to take one out; an archived object stays in its groups, marked
  as such, and can't be added until it's restored.
- **Add to this group…**, at the card's foot, offers the objects the group doesn't hold yet.

A group points at its objects by id: a rename keeps an object in it, a purge takes it out. Groups
don't change the Records page yet: that is still the [navigation](#navigation--adminnavigation)'s.

## Navigation — `/admin/navigation`

The sections of the Records page (the home page), linked from the admin as **Navigation**. Each
section has a name (lowercase, `shop`, fixed once created) and a label, and lists objects (their
records), grid views of an object, forms and [dashboards](dashboards.md), in an order you choose. The page shows a card per
section, then the objects in no section:

- **Add section**, over the page, asks for a label and a name in a dialog; the section goes last.
- A section's card: its label, which you edit in place and save with **Rename** (shown while you
  edit it), its name, and on the right ↑ and ↓ to reorder the sections and the bin to delete it
  with its items (what they open stays, an object back under **Other**).
- Its items, one a row: an icon for the kind (object, grid view, form, dashboard), the label and machine
  name, and on the right ↑ and ↓, a section to move it to with →, and × to take it out.
- **Add to this section…**, at the card's foot, offers what no section holds yet, by kind.
- **Objects in no section**: the Records page lists them under **Other**. Tick **Hidden** to leave
  one out, a junction or a lookup list nobody opens on its own, and **Save**. A hidden object
  can't go into a section, and an object in a section can't be hidden. Any other row picks a
  section and **Add to section** puts the object at its end.
- Over that list, in small text: **Select all**, **Select none** and **Invert selection** tick the
  rows shown; **View all** and **View selected (N)** show every row or only the ticked ones; the
  search box keeps the rows whose label or name holds what you type. None of them saves: **Save**
  does.

An item points at its object, view, form or dashboard by id: a rename keeps it in place, a deletion takes it
out. A section's label is translated like the other labels, under `navigation.<name>` on the
**Metadata** tab of the translations. Without sections the home page lists every object, **Forms**
every form and **Dashboards** every dashboard. See [the home page](getting-started.md#the-home-page).

A package can bring sections of its own, and hide its objects: they're yours to change like the
others, and an upgrade keeps what you did with them where it can (see
[Packages](packages.md#navigation)).

## Blocks — `/admin/blocks`

What is around the content of the pages, the menus, is made of **blocks**. A block belongs to no place:
**Blocks** lists those there are, with where each one is, and **Layout** (`/admin/blocks/layout`) says
where they go.

| Block | What it shows |
|---|---|
| Records | Objects, Forms, Views, Dashboards |
| Manage | The admin's sections, each for whoever holds its permission |
| Shortcuts | The links of the top bar: Manage, Records, Members, Workflows, Settings |

The Layout page draws the **regions** where they are on a page: the **Header**, the **Sidebar**, **Above**
and **Below the content**, the **Footer**. In each, add a block, move it up or down, or remove it; the
same block may be in several. The change shows at once, to everyone.

- **Every page** is the layout of the whole workspace. **Records**, **Dashboards**, **Manage** and **My
  account** may have their own, region by region: until its first change, a region is *as on every page*;
  **Back to every page's** undoes it.
- In the sidebar, **What the page adds** is the place of the entries of the page itself (those of My
  account, of an object's page here). It moves, but can't be removed: these pages have no other links.
- **A layout gives no access**: a member sees only the links they may open, and a block with none isn't
  shown.
- The brand, the workspaces, the messages, the notifications and the account menu are always in the header. If you
  remove both Manage and Shortcuts, only the address `/admin/blocks/layout` leads here: the page warns
  you. **Return to the standard layout**, there, undoes everything, and so does
  [`blocks:reset`](console.md#blocksreset) from the console.

The sign-in pages, the portals and the system console have no blocks.

### Your own blocks

**New menu**, **New text** and **New tile of a dashboard**, on the Blocks page, make a block of the workspace: a machine name, set once,
and what it holds. It is on no page until you place it from **Layout**, like the others.

The **Visual** tab writes it for you:

- **Add an item** lists what a menu may open; **Add a web address** adds a link elsewhere. Drag the items by
  their grip, or move the one chosen with its arrows.
- The panel has the settings of the item chosen: what it opens, its label, **Who sees it**. **Block settings**
  has those of the block. A text has its title and its Markdown there, a tile the list of those there are.
- **Preview** shows the block before you save it. **As it is shown to** picks a role: you see what a member with
  that role alone would, its links and what is hidden from them. The figures of a tile stay those you see.

The **YAML** tab has the same block as text; a change in one shows in the other:

```yaml
type: menu
label: Sales
visible_to: [ROLE_SALES, admin.members]     # optional: every member when omitted
folds: true                                 # optional: folded under its label, but on its own pages
items:
  - { object: deal }                        # its label, unless you give another
  - { view: deal.won, label: Won }          # a grid view: <object>.<view>
  - { form: order }
  - { dashboard: sales }
  - { page: members, visible_to: [admin.members] }
  - { url: 'https://example.com/help', label: Help }
```

```yaml
type: text
label: Welcome                              # for this page and screen readers; not shown
text: |
  **Welcome!** See the [guide](https://example.com/guide).

  {block:sales_menu}                        # another block: see "Blocks inside the content"
```

```yaml
type: tile
label: Open deals                           # as a text's; the page shows the title of the tile
dashboard: sales
tile: Open deals                            # its title, as written in the dashboard
```

- A menu has 1 to 50 items, each opening one thing, once: an `object`'s records, a grid `view`, a `form`, a
  `dashboard`, a `page` of the application, or a `url` (`https` only, with its label). **What it may name**,
  under the editor, lists them all.
- The `page`s are `records`, `forms`, `views`, `dashboards`, `manage`, `translations`, `packages`, `members`,
  `roles`, `workflows`, `history`, `api` and `settings`.
- A text is Markdown, up to 5,000 characters. HTML in it is shown as text, never run.
- **An item shows only to whoever may open it**: whoever reads the object, may fill the form in, sees the
  dashboard, holds the page's permission. You repeat none of this in the block.
- **A tile shows to whoever may open its dashboard and read its records**, and to no one else; each sees the
  figures of the records they may read. It has the tile's title, its download and its links, not the filters of
  the dashboard. It goes in every region but the header, which has no room for it.
- A dashboard's tile has no name of its own but its title: change it in the dashboard, and the block follows,
  wherever the tile moves. Of two tiles with the same title, the block shows the first.
- **`visible_to` hides, and never opens**: roles and permissions, one of which is enough, on the block, on an
  item or on both. The page behind a link keeps its own checks, so hiding the link protects nothing. A
  menu with no item left isn't shown.
- An object that a block opens (or a view of it) can't be archived until you take the item out; a renamed
  object or role is renamed in the blocks too. A view, a form or a dashboard deleted takes its items away; the
  next time you save the block, the editor asks you to remove them.
- A deleted role stays in `visible_to`: taken out, the last one would show the block to everyone.
- The labels and the texts are translated in [Translations](#translations--admintranslations), under
  *Block <name>*. An item without a label has its target's, already translated.
- **Delete the block** takes it out of every region. While a text or a form places it, it is refused, and says
  which: take the token out first.

### Blocks inside the content

A `{block:name}` token places a block, one of yours or `records`, `manage`, `shortcuts`:

- **In a text block**, on a line of its own, with an empty line before and after. **Place a block in the text**,
  in the visual editor, writes it. A block that places others can't be placed in a text.
- **In the layout of a form view** ([Views](views.md#tokens)) **or of a form**
  ([Forms](forms.md#layouts)), once, outside the tags. Their visual editors have the blocks in
  **Add a field…**, for a group. In a form, only its own layout places blocks, not that of a section.

What a member sees of it is the same as anywhere: a menu shows the links they may open, and a block with nothing
for them leaves no trace. A form on a portal's page shows no blocks.

A [package](packages.md#blocks) carries your blocks, and the forms that place them. It never changes your layout: after an
install, the page names the blocks it brought and links to **Layout**, where you place them.

An assistant connected to the workspace makes, tries and changes blocks too ([MCP](mcp.md#changing-the-model-in-place)); placing them is
yours to do.

## Translations — `/admin/translations`

**Translations**, in the admin's sidebar, opens to **Everything** and **Custom text** (in the
accent colour), then each object by label, with its icon (see
[Languages](i18n.md#the-admin-pages)):

- **Everything** (`/admin/translations/<locale>`): every label of the metadata, by object, by
  form and by dashboard, with its original text, an **Edit** link to where that text is defined, and an input for
  one language (a switch picks it when there are several). Saving stores the inputs that
  changed; emptying one removes its translation. An object keeps the page to its own labels
  (`?object=<name>`), and saving to them.
- **Custom text** (`/admin/texts`): your own texts, placed by `{t:name}` tokens, an input per
  language side by side and the views and forms placing them; **New text** creates one.
  Emptying the default-language text removes the text, unless a token still places it.

The language of the pages themselves is picked by each user in the account menu, under their avatar in the
top bar (**EN / IT / FR / ES / DE**).

## Packages — `/admin/packages`

A model packaged to be installed in one go, and upgraded later (see [Packages](packages.md)).
**Packages**, in the admin's sidebar, opens to a page each:

- **Install** (`/admin/packages/install`): **From an archive**, the upload of one (below); **From
  an index**, a package named `vendor/name` or `vendor/name@1.0.0`, from any index or one of
  them, whose trial install opens as for **Try and preview…**.
- **Installed** (`/admin/packages`, the first page): each package, its version, when it was
  installed and upgraded, the index it came from, and its [sample records](packages.md#sample-records), to load or remove. **Export a package…** and **Add package**
  (to Install) are over the list.
  **Upgrade to …**, beside the version, opens the same page as **Upgrade from …** on Available. It appears a moment
  after the page, once the indexes are read, when the index the package came from has a newer version. A package
  from elsewhere (an archive, a directory, an index removed since) is looked for in every index, and has the link when only one offers
  it. A line under the list says when an index could not be read.
- **Available** (`/admin/packages/available`): the newest version of every package the indexes
  offer, with its title, what it is for, how many objects, records and sample records it holds, and the packages it
  requires; then **Details**, and **Try and preview…**, or **Upgrade from …** when an older version is
  installed. **Details** has **Install now** too. **Details** (`/admin/packages/available/<index>/<vendor>/<name>`) is the package's page,
  read without installing anything: each object with its fields and records, the forms, dashboards,
  workflows, roles, sections and languages, the missing packages installed along with it, about how
  long the install takes, a trial first doubling it (from the records; the server decides), and its
  author's `README.md`, without its images. An index lists names and versions only: the rest is read
  from the package's archive, downloaded and checked once per version, then kept for 30 days.
  The categories over the list, and the tags under each package, filter it; the choice is in the
  page's address (`?category=geography&tag=italy`). They come from the index, when it
  [classifies its packages](packages.md#categories-and-tags). **Details** shows them too, as links to
  the list filtered.
- **Indexes** (`/admin/packages/indexes`): where packages come from, signed or accepted
  unsigned, with **Remove** (what was installed from an index stays); **Add an index** takes its
  name, the address of its `index.json`, and either its public key or the box accepting it
  unsigned.

The previews of an install and of an upgrade, and the export, keep the sidebar: an install marks
Install, an upgrade Available, the export Installed.

**Try and preview…** runs a trial install, rolled back: the page lists what installing creates
(objects, fields, views, forms, translations, records), or every reason it cannot. **Confirm
and install** on that page installs it for real. When the package has
[sample records](packages.md#sample-records), examples to try it with, a checkbox over the button loads them too: it is
not ticked. If they do not fit this workspace, the page says why, and the package installs without them. A package requiring others this instance doesn't have comes with them:
the page lists each, requirements first, with the index it comes from, and the button installs them all together (see
[Packages requiring packages](packages.md#packages-requiring-packages)).

**Install now**, on a package's **Details**, does without the trial and takes half the time: a confirmation names what comes
along, then the package is installed. If it cannot be, the page says every reason and nothing is changed. It loads no sample
records: load them later from **Installed**, or go through the trial. It is not there when a package it requires cannot be had.

While a package is checked, installed or upgraded, a dialog over the page says what is running and
for how long, the trial first (step 1 of 2: nothing is installed until you confirm on the page it
opens), then the install: every record of the package is written, twice when there is a trial, which
takes minutes for thousands of them. Keep the page open, the result shows in it. A line says what it is at (`Records of vehicle_model: 3,214 of
16,499`), and **Details** lists the items it came to, kind by kind. **Cancel** stops it at the
next record and rolls everything back; an upload cancelled is removed. PHP's limits of a
page are raised meanwhile (30 minutes, 512 MB), but a proxy's do: behind one that gives up on a slow
answer (Cloudflare does after about 100 seconds), install a large package from the console.

**Uninstall…**, on **Installed**, is for the workspace's super admins only: whoever holds `admin.metadata`
installs, but this deletes everyone's records. Its page lists what goes, with the records and
fields added here, and what stays; the package's name, typed back, uninstalls it. When something that
stays uses it, the page says what instead. If anything changed since the page was opened, nothing is
deleted and the new list is shown. See [Uninstalling a package](packages.md#uninstalling-a-package).

**Load…** and **Remove…**, on **Installed**, are for the [sample records](packages.md#loading-them-later-and-removing-them)
of a package, shown when it has some. **Remove…** lists how many go and how many stay, by object: at first those nobody
changed go, and no other record is touched. A super admin can follow **Remove all of them, those changed here too…**: that page
says how many other records are deleted or lose a reference, and asks for the package's name. If anything changed since the page was
opened, nothing is removed and the new numbers are shown.

**Upgrade from …** lists the changes the new version brings, then each **conflict**, an item
both the new version and this instance changed: this instance's version and the new one side by
side, and a choice, item by item, of which stays (this instance's, by default). The button
applies the upgrade with those choices. A change the upgrade cannot make, or a version number
that does not fit its changes, is shown instead of the button.

**Export a package…** (`/admin/packages/export`) asks the package's name (`vendor/name`), its
version, title, description and license, then the objects (with their fields and views), the
objects whose **records** go too (as seeds, named by their first unique field), the forms, the
workflows, the roles, the dashboards and the sections of the navigation. **Download the archive** writes it as `metadata:package:export` would, packed as
`<vendor>-<name>-<version>.tar.gz`; an export the format refuses (an object pointing at one not
exported, an object without a unique field to name its records by, a role giving a right the package can't
carry) is shown on the page instead.

**Upload and try it** takes an archive (`.tar.gz`, exported from another instance or packed with
`metadata:package:pack`): it is unpacked and checked (the limits of a download: 50 MB, 200 MB
unpacked), then the page of its trial install opens, as for **Try and preview…**; **Confirm and install** installs it
(its source reads `upload: <file>`), **Give it up** removes it. An upload neither installed nor
given up is removed a day later. A package requiring others this instance doesn't have is
refused, the missing ones named: install them first. An uploaded archive does not upgrade an
installed package: that is `metadata:package:upgrade` with its directory.

Packages are otherwise named on these pages (`vendor/name@version`), never given as a directory
of the server: installing or upgrading from a directory, and packing, are console commands
([`metadata:package:*`](console.md)).

## Workflows — `/admin/workflows`

For whoever holds `admin.workflows`: what runs when a record is written, or when someone runs it
from a record's page (a manual workflow, its permission then given on the roles page). The list
sets the order in which the workflows of one event run; a workflow's page edits its draft,
visually or in YAML, and activates it once checked, every problem listed by its place in the
definition; its versions and its runs are a link away. In the sidebar, **Workflows** opens to
**Add & List** (the list, and the pages of a workflow) and **Secrets** (`/admin/workflows/secrets`,
the tokens and keys the requests use). See [Workflows](workflows.md).

## A formula field

The form of a `formula` field (new, or on its page) has its formula in a monospaced text area and
a **Check** button: the formula is checked against the object's fields without being saved, and
the page shows its error (where it is) or the values it gives for the first three records. See
[`formula`](field-types.md#formula).

## Settings — `/admin/settings`

For whoever holds `admin.settings`, linked as **Settings** in the top bar and in the admin's
sidebar, where it opens to a page each: **General** (`/admin/settings`), the workspace's **Theme**
and **Language**, and its **Formats** (time zone, date, time, number, first day of the week), the
defaults of its members and of its sign-in page; **Branding** (`/admin/settings/branding`: a
colour, a logo, the pictures of its sign-in page, a favicon, a public note, see
[Branding](settings.md#branding)); **Layout** (`/admin/settings/layout`: the pages' width, the
header's height, see [Layout](settings.md#layout)); and **Grids** (`/admin/settings/grids`: how the grids
of its objects look and behave, see [The grids](settings.md#the-grids)). Each select starts
with the system's value (**System's · Dark**), which the workspace inherits until it chooses its
own; a member's own choice, on their account page, comes first. See [Settings](settings.md), and
`preferences:set` for the same from the console.

## History — `/admin/history`

For whoever holds `admin.history`, linked as **History** in the admin's sidebar: every write of the
workspace's records, newest first, filtered by object, action, path, person and time, each line
leading to its record's history. As far as your other permissions let you read the records: see
[A record's history](history.md#the-workspaces-history).

## API keys — `/admin/api-keys`

For whoever holds `admin.api`, under **API** in the admin's sidebar (**API keys**, next to **Applications**): the keys that let systems outside
the workspace call its [REST API](api.md). Each key acts as a role you may give, with the token
shown once. Keys can expire and can be revoked. The members' [personal tokens](api.md#personal-tokens--accountapi-tokens)
are listed there too, with their owner and access, and can be revoked. See
[API keys](api.md#api-keys--adminapi-keys).

**Applications** (`/admin/api-apps`, linked from the keys page) turns on the applications members
may allow to act for them through OAuth 2, such as claude.ai, lists them with how they came,
registers one by hand and revokes one. See
[Applications (OAuth 2)](api.md#applications-oauth-2--adminapi-apps). At the bottom of that page,
**MCP server** turns on `/mcp`, where assistants read and write the records, run the manual
workflows, and build or change the model as these pages do, for whoever administers it: see
[The MCP server](mcp.md).

## Assistant — `/admin/settings/assistant`

For whoever holds `admin.settings`, under **Settings** in the sidebar: turns on the
[assistant in the application](assistant.md), a chat panel on every page for the members holding
`assistant.use`, and shows the tokens it used this month against the plan's. It cannot be turned
on while the installation names no model (`ASSISTANT_DSN`); once it does, the page names it.

## Members — `/admin/members`

Who may sign in to this workspace, and with which of its roles: invite someone (a link they accept),
tick their roles, remove them, or create an account for someone (a welcome link or a password
they change). **Members**, in the sidebar, opens to **Members**, **Invitations**, **Invite** and
**Create account**, a page each. It needs the
`admin.members` permission rather than `admin.metadata`, and it is linked from the top bar. See
[The members page](access.md#the-members-page--adminmembers).

## Roles — `/admin/roles`

What each role of the workspace gives: create a role with permissions you hold, or including other
roles (it gives what they give, marked on its grid), change or delete one within your reach; **Roles & Permissions**, in the sidebar, opens to **Roles**, **Add role** and
**Permissions** (each permission and the roles giving it), a page each. It needs `admin.roles`. See [The roles page](access.md#the-roles-page--adminroles).

A role's permissions are a grid, a row per object and a column per action. A click on a cell opens
its menu: **Allow**, **Deny** or **Custom…**, the action allowed with conditions. Custom… opens a
page of its own (`/admin/roles/<role>/permissions/<object>/<action>`), for a role already saved:

- **Rows**: which records, by a rule on their fields or on who is signed in;
- **Fields**: which fields;
- **Field validation** and **Field presets**: what a write must match, and what it fills in.

Each action shows the parts it has. The cell then turns orange, its conditions in its tooltip. See
[Conditional permissions](access.md#conditional-permissions) for the parts, the variables
(`$CURRENT_USER`, `$TODAY`) and what each condition does.

## A field — `/admin/objects/<object>/fields/<field>`

One of the object's pages: the object's sidebar stays, with **Fields** marked. Its parts are a row
of buttons over the content, one part shown at a time, each a card with what it's for
(`?tab=general`, `validation`, `settings`, `condition`, `access`, `advanced`); saving a part
comes back to it. Once a form is changed and not saved, **Unsaved changes** shows at the row's
end, and leaving the page asks first. A system field has no **Who reads and writes it** and no
**Advanced**; a type without settings outside validation has no **Settings**.

- **General**: the field's type, column and when it applies; **Label** renames it.
- **Validation**: whether it's **Required** and **Unique**, saved with **Save the rules**; a rule
  the field can't have is shown, not offered. A rule is added only when the records already
  follow it, and refused with the reason otherwise: see [Changing the
  rules](field-types.md#changing-the-rules). Then the settings deciding which values are
  accepted: a text's length and pattern, a number's bounds, a password's rules, a file's types
  and size, how many tags or linked records. Saved apart from the other settings: each keeps its
  value when the other part is saved.
- **Settings**: the type's other settings, with the current values; those that shape the column
  are shown disabled (see [Changing settings](field-types.md#changing-settings)). A formula's
  **Check** is here.
- **Condition** makes it apply only while another field holds some values: choose the deciding
  field (the object's choice and yes/no fields are offered, each with its values in the help),
  type the values separated by commas, and save; **Always** removes the condition. See
  [Conditions](field-types.md#conditions).
- **Who reads and writes it** says who does (whoever reads or changes the object's records, or
  the roles giving the field's permissions; a formula or a rollup restricted through what it
  reads says so) and restricts the field: none, for writing, or for reading and writing. See
  [Restricting a field](access.md#restricting-a-field). Under it, a table of every role with
  whether it reads and writes the field, from the permissions it gives and those of the roles it
  includes; read only, each role links to its page, where they change. A condition on the
  records (a role's policy) may still narrow which records.
- **Advanced**: the column, **Machine name**, which renames the field, its column and what names
  it (views and forms included), and **Archive**, which takes it out of the forms and grids, its
  values kept. See [Renaming and archiving](lifecycle.md).

## What cannot be changed

Once a field exists its type is fixed, and so are the settings that shape its column; its label,
its rules, its other settings, its condition and its machine name can change. Objects and fields
are archived from the admin, and only deleted for good from the console (`metadata:purge`), see
[Renaming and archiving](lifecycle.md).
