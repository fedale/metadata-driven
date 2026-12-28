# Packages

A package packages a model: objects with their fields, their form and grid views, forms,
their translations, records to start with (seeds), workflows, roles, [dashboards](dashboards.md), [blocks](admin.md#your-own-blocks) and sections of the navigation. You write one from the objects you built, keep it in version
control, share it, validate it without a database, and install it on another instance.

**Today** a package can be exported, validated, packed, published in a signed index, and
installed and upgraded from a directory or by its name, its records included, from your own
indexes or from the [package catalog](#the-package-catalog). From the admin, a package can also be
exported as an archive to download, and installed from an archive uploaded (see [Admin
UI](admin.md#packages--adminpackages)). A package can require other
packages: exported, installed, upgraded and published with them (see [Packages requiring
packages](#packages-requiring-packages)). An assistant connected through the
[MCP server](mcp.md#building-the-model) writes a package as a draft, validates it, tries it and
installs it, with the same checks; such an install is recorded with the source `draft <name>`.

## Exporting a model

```bash
symfony console metadata:package:export acme/shop 1.0.0 packages/shop \
  --object=category --object=tag --object=product --form=catalogue \
  --label="Shop" --description="Products, their categories and their tags." --license=MIT
```

This writes the package into `packages/shop`, a directory that must not exist yet or be empty:

```
packages/shop/
  package.yaml                       # the manifest: name, version, license, what it requires
  objects/category.yaml
  objects/product.yaml
  objects/tag.yaml
  views/product.form.main.yaml
  views/product.grid.main.yaml
  forms/catalogue.yaml
  translations/en.yaml               # the {t:name} texts of the layouts
  translations/it.yaml               # the labels in Italian, and the texts
```

| Argument or option | Meaning |
|---|---|
| `name` | The package's name, `vendor/name`: lowercase letters, digits and hyphens (`acme/geo-italy`) |
| `release` | Its version, `major.minor.patch` (`1.0.0`) |
| `directory` | Where to write it |
| `--object` | An object to export, with its fields and views. Repeat it for each object |
| `--form` | A form to export. The objects it writes must be exported too |
| `--label`, `--description` | The title of the package (default: from its name) and a line about it |
| `--license` | An SPDX identifier such as `MIT` (default `proprietary`) |
| `--seed` | Export the records of an object as a seed: `category`, or `category:title` to name its key (default: its first unique field). Repeat it for each object |
| `--sample` | Export the records of an object as [sample records](#sample-records), instead of `--seed`. Repeat it for each object |
| `--workflow` | A workflow to export, by name (see [Workflows](#workflows)). Repeat it for each workflow |
| `--role` | A role to export, by name (see [Roles](#roles)). Repeat it for each role |
| `--section` | A section of the home page to export, by name (see [Navigation](#navigation)). Repeat it for each section |
| `--dashboard` | A dashboard to export, by name (see [Dashboards](#dashboards)). Repeat it for each dashboard |
| `--block` | A block of the workspace to export, by name (see [Blocks](#blocks)). Repeat it for each block |

With `--seed`, the records of the object go into `seeds/<object>.csv`, each relation written as
the key of its record and each file copied into `files/<object>/<file id>/<name>`. Every object
its records point at needs its own `--seed`: `The records of "product" point at records of "tag"
(tags): export its records too.` Every record needs its key, and passwords are left out (their
hash is never read back). The sample records loaded with an installed package are left out, and
a record pointing at one is refused.

With `--sample`, they go into `seeds/<object>_sample.csv`, each named by a `_key` made for it
(`company-1`), without their files. The dates are written as they are: change them by hand into
relative ones.

An export is refused when an exported item points outside it: a relation or a many-to-many field
whose target is not exported (`Object "product" points at "category" (category.target), which is
not exported: add it to the objects.`), or a form writing an object that is not exported.
Archived fields are left out.

Pointing at an object of an **installed package** is the exception: the export then requires
that package (see [Exporting a package that requires
others](#exporting-a-package-that-requires-others)).

## The format

Every file is a YAML document with the same four keys:

```yaml
format: metadata-driven/v2        # the version of the format
kind: Object                      # Package, Object, Form, View, Translations, Seed, Workflow, Role, Dashboard, Block or Navigation
id: acme.product                  # the item's identity in the package
spec:                             # the item, as its kind describes it
  name: product
  label: Product
  plural: Products
  label_field: acme.product.name
  fields:
    - id: acme.product.name
      name: name
      type: text
      label: Name
      required: true
    - id: acme.product.category
      name: category
      type: relation
      label: Category
      settings:
        target: acme.category
        onDelete: restrict
```

- **Ids, not names.** Inside the app, items point at each other by name; in a package, by id:
  a relation's `target`, a condition's `field`, the `label_field`, the search fields, the
  `object` and `via` of a form. An id is made of the package's vendor and the item's
  names (`acme.product.name`) the first time an item is exported, and the app remembers it:
  rename the field to `title` and the next export still calls it `acme.product.name`, with
  `name: title`. That is how an upgrade will tell a renamed field from a new one.
- **Only what differs from the defaults.** A field's `required` and `unique` are written when
  true, its settings when they differ from their default: the file stays short enough to read
  and edit.
- **A restricted field** (format 2.11): a field [restricted](access.md#restricting-a-field)
  for writing says `restricted: write`, one restricted for reading `restricted: read`; one that
  follows its object's rights leaves it out. The install restricts it once the label fields are
  chosen, with the app's rules (a required field without a default, or a field a label field
  reads, is refused with its reason); an upgrade lifts a restriction before the label fields
  change and adds one after.
- **The key** (format 2.4): an object whose records have an integer [key](field-types.md#keys)
  says `key: integer`; a UUID one leaves it out (the default), so its file reads as before. The
  install makes the object with that key. The seeds name records by a field, never by id, so they
  install whatever the key.
- **Views and forms as the app stores them.** A form view's `source` is its HTML layout, a grid
  view's is its YAML, both written as literal blocks; inside them, fields are named by name,
  within their object. A form's `definition` is the YAML it was saved with, `object`
  and `via` turned into ids (its comments are lost).
- **Computed fields name what they read by name**, as the app stores them: a
  [rollup](field-types.md#rollup)'s `source`, `field` and `where` (`source: deal.company`), a
  [formula](field-types.md#formula)'s `expression`. The install and the upgrade create them after
  every other field, so it doesn't matter which file, or where in it, declares them.
- **Translations, per language.** The labels in every language but the default one (in the
  default language the metadata itself is the text), and the `{t:name}` texts the exported
  layouts use, in every language.

The JSON Schema of each kind is in `vendor/fedale/metadata-driven-package-format/src/Resources/schema/v2/`:
point your editor at it for autocompletion. The settings of each field type are described in
`vendor/fedale/metadata-driven-package-format/src/Resources/field-types.v1.json`.

**Format v1 is still read.** Until 2026-11-15 the format was v1: the manifest was `package.yaml`,
of kind `Package`, and a view's layout was its `package`. A package of format v1, from a
directory or from an index, installs and upgrades as before: it is read as its v2 equivalent.
Everything the app writes (an export, a pack) is v2. An index lists each version with the format
it is written in, and offers the v1 and the v2 ones alike.

## Seeds

A seed holds records of one object, written when the package is installed: reference data
(countries, categories) or examples. It holds no value for a [formula](field-types.md#formula)
or a [rollup](field-types.md#rollup): the export leaves them out, and they are computed there. `metadata:package:export --seed` writes them from the
records of the instance. To load a CSV file into an object outside packages, use
[`record:import`](console.md#recordimport). One `Seed` document per object, in `seeds/`:

```yaml
format: metadata-driven/v2
kind: Seed
id: acme.seed.category
spec:
  object: acme.category          # the object, by id
  key: title                     # a unique field: it names each record
  records:                       # inline...
    - { title: Chairs }
    - { title: Tables }
```

```yaml
format: metadata-driven/v2
kind: Seed
id: acme.seed.product
spec:
  object: acme.product
  key: sku
  source: seeds/products.csv     # ...or in a CSV file of the package
```

```csv
sku,name,kind,seats,category,tags,photo
OSL-01,Oslo chair,chair,4,Chairs,new|wood,files/products/oslo.png
BRG-02,Bergen table,table,,Tables,wood,
```

- **Fields by name.** Inline, each record maps field names to values; a CSV file has a header
  of field names, then one record per line (quotes as spreadsheets write them; UTF-8, a byte
  order mark is fine). An empty cell, or a field left out, is no value: the field's default
  applies.
- **References by key.** A relation holds the key of a record of the target's seed (`Chairs`);
  a many-to-many field a list of keys, separated by `|` in a CSV cell. The target object must
  have a seed in the package. A record may point at a record of its own seed written after it
  (a category's parent): it is set once the whole seed is written.
- **Files from the package.** A file field holds a path inside the package
  (`files/products/oslo.png`); a field of several files, paths separated by `|`. Each file is
  checked and stored as an upload is: its content decides its type.
- **Codes and times.** A `country`, `language` or `currency` field holds its code (`IT`), or
  its name in the installing user's language or in English (`Italy`); the export writes codes,
  which read the same in any language: prefer them. A `time` field holds `14:30`.
- **Labels.** A `tags` field holds a YAML list (`labels: [urgent, client x]`), or labels
  separated by `|` in a CSV cell. An upgrade compares them as a set: another order changes
  nothing. An export refuses a label holding `|`, which would read back as two.
- **`mode`**: `once` (the default), `managed`, or `sample` (see [Sample records](#sample-records)). The first two are written at install. A `managed` seed
  is kept in line with new versions of the package; the records of a `once` seed belong to the
  user from then on (see [Upgrading the records](#upgrading-the-records)).

`metadata:package:validate` checks the seeds too: the key is a unique field, every record has
one and only one record has it, every column names a field, every reference names a record of
the target's seed, every file is in the package. Whether a value fits its field (a number, a
pattern) is checked at install, record by record, with the rules of the object; a refused
record names its line (`seeds/product.yaml: seeds/products.csv:3: sku: ...`) and rolls back the
whole install.

### Sample records

A package can bring examples to try it with, beside the records it needs: invented customers and
orders, so that its lists, boards and dashboards are not empty. Whoever installs it chooses whether
to have them, and no upgrade touches them. They go in a seed of `mode: sample`, one per object, besides the
object's other seed if it has one:

```yaml
format: metadata-driven/v2
kind: Seed
id: acme.seed.order_sample
spec:
  object: acme.order
  mode: sample
  records:                       # or source: a CSV file, _key being a column
    - { _key: first, title: First order, customer: ada, due: '+12 days' }
```

- **`_key`** names a record within the package, for the references to it. It is no field and isn't
  stored: the object needs no unique field, and the seed has no `key`. It differs from the keys of the object's
  other seed.
- **References**: a sample points at samples and needed records of the package, and at the needed
  records of the packages it requires. A needed record never points at a sample, nor does
  another package: it may not be there.
- **Relative dates**, in a `date` field: `today`, `+12 days`, `-3 weeks`, `+1 month`, `-1 year`, then
  a time if the field has one (`+2 days 14:30`). They count from the day the samples are loaded, in
  the workspace's [time zone](settings.md#time-zones) (else the system's, else UTC). Any other date is
  written as in the other seeds.
- **No files**: a sample gives no value to a `file` field.
- They are written as every seed is, with no workflow run: what a workflow would write (a history)
  must be among them.

#### Loading them later, and removing them

```bash
symfony console metadata:package:samples:load acme/desk
symfony console metadata:package:samples:remove acme/desk --dry-run   # what would go
symfony console metadata:package:samples:remove acme/desk             # those nobody changed
symfony console metadata:package:samples:remove acme/desk --all       # the changed ones too
```

Or **Load…** and **Remove…** on **Manage → Packages → Installed** ([admin](admin.md#packages--adminpackages)).

**Loading** writes the samples of the version installed, all or none, under the names the objects and fields
have here now. The installation keeps them: the package is not downloaded again. It is refused while samples loaded
before are still here, when an object they go in is archived or deleted, or when one no longer fits (a field made
required since, a unique value taken).

**Removing** knows the samples by id, so a record of yours that looks like one is never taken for it. There
are two ways:

| | Those nobody changed (the default) | All of them (`--all`) |
|---|---|---|
| A sample changed here | stays | goes |
| A sample that a record of yours points at | stays, and so does what it points at | goes, and the relation's [delete rule](field-types.md#relation) applies: your record is deleted with it (`cascade`) or loses the reference (`set_null`) |
| A sample held by a `restrict` relation | stays | stays, with every sample whose delete would take it along |
| Your records | none is touched | some may be deleted: the preview says how many, by object |
| Who, in the admin | whoever installs packages | the workspace's super admins, typing the package's name |

- Changed means different in a field of the package; a rename, or a computed field, does not count.
- A record of an archived object counts as one that points at a sample: it may be restored.
- Those that stay remain known as samples: a later removal finds them, an upgrade leaves them alone.
- No workflow runs, and the records' [history](history.md) names the package.
- Removed, they can be loaded again: unlike those of other deleted records, their
  [unique](field-types.md#rules-common-to-every-type) values are free.

Which records should be needed, and which samples? A package useless without its records (the regions of a
country) needs them. A model that works empty, and only looks better full, has samples. An application before
this version refuses a package with samples.

## Workflows

```bash
symfony console metadata:package:export acme/shop 1.1.0 packages/shop --object=product --object=tag \
  --workflow="Restock" --workflow="Tag name"
```

A workflow goes into `workflows/<name>.yaml`: its name, its description, and its definition as
its draft reads (else its active version), the object of its trigger, of its steps and of a
`notify` step's `link`, and the workflow each `run_workflow` step calls, turned into ids (its
fields stay named by name, within their object, as in a layout):

```yaml
format: metadata-driven/v2
kind: Workflow
id: acme.workflow.restock
spec:
  name: Restock
  description: A product with no seats left gets a tag.
  definition:
    trigger: { on: updated, object: acme.product, when: after, fields: [seats] }
    steps:
      - { key: empty, type: filter, when: { field: $trigger.record.seats, op: eq, value: 0 } }
      - { key: name, type: run_workflow, workflow: acme.workflow.tag_name, input: { sku: '{{ $trigger.record.sku }}' } }
      - { key: tag, type: create_record, object: acme.tag, values: { name: '{{ name.tag }}' } }
```

- **Exported** with what it names: each object it names, and each workflow it calls, exported
  too or belonging to an installed package, which the export then requires. A workflow of another
  installed package is exported with that one. A draft that does not read is refused: fix it first.
- **A `notify` step's link** names its object by id (`link: { object: acme.product, id: … }`, format
  2.12), so it leads to the right page whatever the object is called in the workspace. Before, a
  package could only write the object's name (`product`): it is still read, as the package's
  object of that name, then as one of the packages it requires, else as an object of this
  workspace, which nothing checks before the activation. The name and the id are the same link:
  going from one to the other is no change and no conflict (for an object of a required package,
  its author's version number must be a minor). An application before 2.12 refuses a package with
  the id, and an export naming an object it does not carry is refused, as for a step's.
- **Installed as a draft**, always: a workflow runs with the permissions of whoever activated
  it, and an install has no one to lend them (a command, a new workspace's packages). An admin
  reads it on the workflows page, tests it and activates it; its steps' roles and permissions are
  checked then, as for any workflow. An install is refused when this instance has a workflow of
  the same name, or when the app refuses a definition's structure.
- **Upgraded as a draft**: a workflow the new version changed becomes the workflow's draft (renamed
  if it was); its active version keeps running until an admin activates the draft. What an admin
  changed (its draft, else its active version) and the new version did not is kept; both changed
  is a conflict, resolved by `--strategy` as the other items. A definition written another way
  (an order of keys, a default left out) is no change. A workflow the new version removes is
  deactivated and left to this instance, its versions and runs with it.
- **Version numbers**: a workflow added, or its definition changed, needs a minor version; its
  description changes in a patch; removing or renaming one (the workflows calling it name it)
  needs a major.
- The platform's events (`workspace_created`, `member_added`) are the system admin's: no package
  carries a workflow on them. Its `$secrets` are the workspace's: set them there.

## Roles

```bash
symfony console metadata:package:export acme/shop 1.2.0 packages/shop --object=category --object=product \
  --workflow="Discontinue" --role=ROLE_SHOP_VIEWER --role=ROLE_SHOP_CLERK
```

A role goes into `roles/<name>.yaml`: its name, its label and description, what it may do with
the records of each object, the restricted fields it may read or write, the manual workflows it
may run, and the roles it includes, all named by id:

```yaml
format: metadata-driven/v2
kind: Role
id: acme.role.shop_clerk
spec:
  name: ROLE_SHOP_CLERK
  label: Clerk
  description: Keeps the catalogue.
  records:
    - { object: acme.product, actions: [read, create, update] }
  fields:                                     # restricted fields (format 2.11)
    - { field: acme.product.cost, actions: [read, write] }
  workflows: [acme.workflow.discontinue]      # the run permission of a manual workflow
  includes: [acme.role.shop_viewer]           # its child roles
```

- **What a package's role can give**: the record permissions (`read`, `create`, `update`,
  `delete`; not `share`, which an export leaves out) of its objects and of those of the packages it requires, the permissions of their
  restricted fields (`read` for one restricted for reading, `write`), the run permission of
  their manual workflows, and their roles as children. Never an `admin.*` permission: a
  package gives rights on data and workflows, not the administration of a workspace. An admin
  adds one by hand if they want.
- **Conditions aren't exported**: a role allowed an action
  [with conditions](access.md#conditional-permissions) is exported as allowed the action, so where
  it's installed it reaches every record and field. Set its conditions again there before giving
  it to members.
- **Exported** when every right it gives is on an item exported, or on one of another installed
  package, which the export then requires; a role it includes is exported too, or another
  package's. Anything else refuses the export rather than leaving a right out (`Role
  "ROLE_MANAGER" gives permission "admin.members", which a package exporting these items can't
  give: add it to the export, or take it from the role first.`). A role of another installed
  package is exported with that one.
- **Installed assigned to no one**, after the workflows: give it to members on the members page
  (see [Roles](access.md#roles)). The run permission of a workflow it names is made at once,
  although the workflow is a draft. Its label goes into the role's description on the roles
  page, followed by its description after " — ". An install is refused when this instance has a
  role of the same name (`roles/clerk.yaml: spec.name: This instance already has a role
  "ROLE_SHOP_CLERK".`): rename yours first.
- **Upgraded three-way**, its label, description, rights and children compared as the other
  items. What an admin gave a package's role that no package can say (an `admin.*` permission,
  rights on an object of their own, a child role of their own) is kept and never compared: an
  upgrade only takes away what the installed version gave and the new one doesn't. A rename
  keeps the role's members and the roles including it.
- **A role the new version drops stays**, with its permissions and its members, no longer the
  package's: removing it would take access away from people in the middle of an upgrade. Delete
  it on the roles page if nobody needs it.
- **Version numbers**: a role added, or its rights changed, needs a minor version; its label and
  description change in a patch; removing or renaming one needs a major.

## Dashboards

```bash
symfony console metadata:package:export acme/shop 1.3.0 packages/shop --object=category --object=product \
  --role=ROLE_SHOP_VIEWER --dashboard=overview
```

A [dashboard](dashboards.md) goes into `dashboards/<name>.yaml` (format 2.13): its name, and its
definition as the editor writes it, with the objects and the roles named by id. The fields stay named by
name, as in a workflow:

```yaml
format: metadata-driven/v2
kind: Dashboard
id: acme.dashboard.overview
spec:
  name: overview                              # opens at /d/overview
  definition:
    label: The shop at a glance
    roles: [acme.role.shop_viewer]            # every member when omitted
    filters:
      - { name: category, type: record, label: Category, object: acme.category, fields: { acme.product: category } }
    tiles:
      - { type: number, label: Products, object: acme.product }
      - { type: table, label: By category, object: acme.product, group_by: category, values: [count, sum.seats] }
```

- **Exported** when every object it shows and every role that sees it is exported too, or of another
  installed package, which the export then requires (`Dashboard "buying" names object "supplier", which
  is not exported: add it to the export, or take it out of the dashboard first.`). Its translations go
  along. A dashboard of another installed package is exported with that one.
- **Installed** after the roles and checked as when it is saved by hand: a field that is not there, or a
  sum of a text, refuses the install (`dashboards/overview.yaml: spec.definition: …`). So does a
  dashboard of the same name in this instance: rename or delete yours first.
- **Upgraded three-way**, as one item: its name and its whole definition. Changed here and by the new
  version, it's a conflict. A rename keeps its place in the navigation. When a tile's title changes, the
  translations of the old one go, and the package's of the new one come.
- **A dashboard the new version drops is deleted.** It holds no data of its own.
- Its `refresh` needs version 1.2.0 of the application, or later, and a tile's `split_by` version 1.5.0; the
  operator `period` in a tile's filter, and the periods `last_7_days`, `next_7_days` and `next_30_days`, version
  1.6.0. An earlier one refuses the package.
- **Version numbers**: a change of a dashboard goes in a patch, its name included; a new one needs a minor
  version, removing one a major.
- **An application before this one** refuses a package with a dashboard, or with a section listing one.

## Blocks

```bash
symfony console metadata:package:export acme/shop 1.4.0 packages/shop --object=category --object=product \
  --role=ROLE_SHOP_VIEWER --dashboard=overview --block=shop_menu
```

A [block of the workspace](admin.md#your-own-blocks), a menu, a text or a tile of a dashboard, goes into
`blocks/<name>.yaml` (format 2.15): its name, and its definition as the editor writes it, with what it opens
and who sees it named by id:

```yaml
format: metadata-driven/v2
kind: Block
id: acme.block.shop_menu
spec:
  name: shop_menu                             # {block:shop_menu} places it
  definition:
    type: menu
    label: Shop
    visible_to:                               # everyone when omitted
      - acme.role.shop_viewer                 # a role
      - { object: acme.product, action: read }
      - { permission: admin.members }         # a permission of the application
    items:
      - { object: acme.product }
      - { view: acme.product.grid.main }
      - { form: acme.catalogue }
      - { dashboard: acme.dashboard.overview }
      - { page: members }                     # a page of the application, by name
      - { url: 'https://example.com/help', label: Help }
```

A tile names its dashboard by id and the tile by its title. The translations of a block go under
`block.<name>`, an item's under the id of what it opens (`block.shop_menu.item.object.acme.product`).

- **The layouts of the workspace are not in a package.** A block installed is placed in no region: the admin's
  page says which blocks came and links to [**Blocks → Layout**](admin.md#blocks--adminblocks), where you put
  them. What a package does place is a `{block:name}` token, in its own forms, form views and texts.
- **Exported** when everything it opens, everyone who sees it and every block it places is exported too, or of
  another installed package, which the export then requires. So is a form or a form view that places a block:
  export the block with it. The built-in blocks (`records`, `manage`, `shortcuts`) are in every workspace, and
  need nothing. A block of another installed package is exported with that one.
- **Installed** and checked as when it is saved by hand (`blocks/shop_menu.yaml: spec.definition: …`). A block
  of the same name in this instance refuses the install: delete yours, or make it again under another name.
- **Upgraded three-way**, as one item: its whole definition. Where you placed it doesn't change. A name is for
  good: a version that renames a block is refused; the package drops it and adds another, in a major version.
- **A block the new version drops is deleted**, and taken out of the regions. It is refused while a text, a form
  or a form view of yours places it: take the token out first.
- **Version numbers**: a change of a block goes in a patch; a new one needs a minor version, removing one a major.
- **An application before this one** refuses a package with a block.

## Navigation

```bash
symfony console metadata:package:export acme/shop 1.2.0 packages/shop --object=category --object=product \
  --object=tag --form=catalogue --section=shop --section=catalog
```

The sections a package adds to the home page (see [Navigation](admin.md#navigation--adminnavigation))
go into one document, `navigation/<package>.yaml`, with the objects of the package nobody opens
on their own:

```yaml
format: metadata-driven/v2
kind: Navigation
id: acme.navigation
spec:
  sections:
    - id: acme.navigation.shop
      name: shop                                  # its translations go under navigation.shop
      label: Shop
      items:
        - { object: acme.product }                # the records of an object
        - { view: acme.product.grid.main }        # a grid view of an object
        - { form: acme.catalogue }                # a form to fill in
        - { dashboard: acme.dashboard.overview }  # a dashboard (format 2.13)
    - id: acme.navigation.catalog
      name: catalog
      label: Catalog
      items: [{ object: acme.category }]
  hidden: [acme.tag]                              # left out of the home page's Other
```

- **Exported** by name: everything a section lists is exported, or of another installed
  package, which the export then requires (`Section "office" lists object "supplier", which is
  not exported: add it to the export, or take it out of the section first.`). A section listing
  nothing is refused, and so is a section of another installed package: export it with that
  one. The hidden objects among those exported go along with the sections; without
  `--section`, nothing of the navigation is exported.
- **Installed** after the dashboards, each section after the workspace's own, in the package's order.
  An install is refused when this instance has a section of the same name
  (`navigation/shop.yaml: spec.sections.1.name: This instance already has a navigation section
  "catalog".`): rename yours first. A section's label is translated like the other labels, with
  the package's translations under `navigation.<name>`.
- **Upgraded three-way**, each section on its own: its name, label, place and items compared as
  the other items. What an admin did that no package can say is kept: a section of their own,
  and its place between the package's; an item of their own (a local object) in a package's
  section, after the package's items; an item they moved to a section of their own. Whatever
  they did is kept, too, when the new version doesn't change that section: the order of its
  items, an item taken out. When both changed the same section, it's a conflict, as for any
  item. The hidden objects are compared as one item.
- **A section the new version drops is deleted** with its items: what they open stays, under
  **Other** on the home page.
- **Version numbers**: the navigation is shown only, any change of it goes in a patch.

## Validating a package

```bash
symfony console metadata:package:validate packages/shop
```

```
 [OK] Package acme/shop 1.0.0 follows the format (8 documents).
```

It checks the structure only, without touching the data: the only thing it reads from this
instance is the packages the one checked requires, as installed (see
[Packages requiring packages](#packages-requiring-packages)).

- each file's envelope and its spec against the schema of its kind;
- every field's type, and its settings against that type: unknown settings, values out of
  range, choices outside their values;
- ids and names: unique ids per kind, field ids unique in the package, one object or form per
  name, one view per object, kind and name;
- every reference: an object id must name an object of the package, a field id a field of the
  right object (a cascade's `dependsVia` a field of the target, a junction's `throughSource` a
  field of the junction object).

Each problem names its file and where in it:

```
objects/product.yaml: spec.fields.5.settings.target: No object of the package has the id "acme.colour".
objects/product.yaml: spec.fields.6.settings.maxSize: Must be between 1 and 100.
```

Whether a form fits its objects, or a grid view names fields it can show, is checked
by the app when the package is installed.

## Installing a package

```bash
symfony console metadata:package:install packages/shop --dry-run   # check, change nothing
symfony console metadata:package:install packages/shop
symfony console metadata:package:list                                # what is installed
```

The install goes through the same rules as the admin: every object gets its table, every field
its column, every form and view is compiled against the objects. It runs in one transaction:
when the app refuses one step, nothing of the package is left behind. `--dry-run` goes through
the whole install, then rolls it back, so it finds everything a real install would.

It is refused, before anything is written, when:

- the package does not follow the format (the same checks as `metadata:package:validate`);
- it is already installed (`acme/shop is already installed, in version 1.0.0.`): upgrading
  comes later;
- this instance already has an object, a form, a workflow, a role, a dashboard, a block or a section with one of its names,
  archived objects included: an install never touches items it did not create;
- a translation names something the package does not bring: the label of a local object
  (`Names no object or form of the package.`), or a `{t:name}` text this instance already has
  (`This instance already has the text "identity".`);
- a package it requires is not installed, or is installed in a version its constraint doesn't
  allow (see below).

A step the app refuses is reported on its document, e.g.
`views/product.form.main.yaml: spec: …`, with the app's own message.

The records of the seeds come last, once every table and field exists. A dry run writes them
too before rolling back: the files they upload are left in the storage, without a record, for
[`metadata:files:gc`](console.md#metadatafilesgc).

The [sample records](#sample-records) are loaded only with `--with-samples` (in the admin, a
checkbox on the page of the trial), and only those of the package named, not of the ones
installed along with it. A dry run goes through them whatever is asked: when they don't fit, it says so, and
the package can still be installed without them.

Translations in a language this instance does not have are left out, with a warning; the rest
is installed. The permissions of the new objects (`record.<object>.read`, …) are created with
them; give them to the users who need them (see [Users and permissions](access.md)).

The instance records what it installed: the version, where it came from, the documents as they
were (the base of a future upgrade), and the id each object, field, view and form has in the
package. Exporting the same objects again under the same name gives the package back, ids
included.

### Packages requiring packages

A package may build on another one: a `registration` package pointing its profiles at the
regions of `fedale/geo-italy`. It names the package it requires in its manifest, with a
version constraint:

```yaml
spec:
  requires:
    format: metadata-driven/v2
    fedale/geo-italy: ^1.0
```

The constraints are `^1.2` (from 1.2.0 up to, not including, 2.0.0; `^0.3` stays below 0.4.0),
`~1.2` (from 1.2.0 up to, not including, 1.3.0) and an exact `1.2.3`.

It then names the required package's objects and fields by their ids, where it would name its
own: a relation's or a many-to-many field's `target`, a cascade's `dependsVia`, a form's
`object` and `via`. Its seeds point at the records of the required seeds by their keys,
as they do within a package:

```yaml
# objects/profile.yaml
    - id: fedale.profile.region
      name: region
      type: relation
      label: Region
      settings:
        target: fedale.region              # an object of fedale/geo-italy

# seeds/profile.yaml
  records:
    - { email: ada@example.com, region: '01' }   # the ISTAT code of a region, its seed's key
```

It only references them: it adds no field to a required object, doesn't relabel or translate
it (`Names no object or form of the package.`), and its own ids must differ from those of the
packages it requires.

#### Exporting a package that requires others

You don't write `requires` by hand: export objects pointing at an installed package's, and the
export requires it.

```bash
symfony console metadata:package:export fedale/registration 1.0.0 packages/registration --object=profile --license=MIT
```

```
 ! [NOTE] It requires fedale/geo-italy ^1.0.
```

- The references to its items are written with their ids: a relation's `target`, a cascade's
  `dependsVia`, a form's `object` and `via`.
- The constraint goes from the version installed up to its next major (`^1.0` for 1.0.0). A new
  version of a package that requires it already keeps the constraint it has while that still
  allows the version installed: an export doesn't narrow what you chose.
- Seeds point at the required records by their keys. They may only point at records the
  required package seeds: an instance installing the export has only those (`The records of
  "profile" point at record … of "region" (region), which the package owning "region" does
  not seed: …`).
- The objects of an installed package are never exported in another one: they belong to it
  (`Object "region" belongs to the installed package fedale/geo-italy: export it with that
  one.`). Nor can the export point at a field you added to one of them: the instance installing
  the export wouldn't have it.

Named from an index, a package comes with the packages it requires that this instance
doesn't have yet:

```bash
symfony console metadata:package:install fedale/registration --dry-run
```

```
 ! [NOTE] fedale/registration requires packages this instance does not have: they are
 !        installed first, fedale/geo-italy 1.0.0 from
 !        https://fedale.github.io/metadata-driven-packages/index.json.
 …
 [OK] Packages fedale/geo-italy 1.0.0, fedale/registration 1.0.0 can be installed. Dry run: nothing was changed.
```

Each requirement is the newest version its constraint allows, yanked versions left out, found
first in the index the requiring package comes from, then in the others (then only one of
them may offer it). The note says which index each one comes from: a requirement can come
from another index than the package you named, so check you trust it before you go ahead. Its
own requirements follow, as deep as they go, up to 20 packages for one install; packages
requiring each other are refused. They're all installed in one transaction, requirements
first: when one is refused, none is installed, and the reason names it (`fedale/geo-italy
1.0.0: objects/…`). **Manage → Packages** previews the whole chain the same way, with the index
of each.

A requirement installed already is never upgraded along the way: when its version doesn't fit
the constraint, the install is refused, and upgrading it is up to you. A package installed
from a directory comes alone, there being no index to take its requirements from: install them
first. Either way the install checks the requiring package against its requirements as
installed:

```
package.yaml: spec.requires.fedale/geo-italy: fedale/geo-italy is required: it must be installed, or given to check against.
package.yaml: spec.requires.fedale/geo-italy: fedale/geo-italy 2.0.0 does not fit ^1.0.
```

The references are resolved through the ids recorded when the required package was installed,
never by name: a region object renamed `area` since keeps every reference to it. A seed
pointing at a record the user has deleted since is refused, with the key it names.
`metadata:package:list` shows what each package requires.

Upgrades keep to the same rules, in both directions:

- **Upgrading a package that requires others**: its new version is checked against its
  requirements as installed, never upgraded along the way. A new version requiring
  `fedale/geo-italy: ^1.3` while 1.2.0 is installed is refused (`fedale/geo-italy 1.2.0 does
  not fit ^1.3.`): upgrade `fedale/geo-italy` first.
- **Upgrading a package that others require**: the new version is checked against each
  installed package requiring it, as this instance holds that package now. What it would
  break refuses the upgrade, named after the package it breaks: a version past their
  constraint, an object or field they reference removed.

  ```
  fedale/registration 1.0.0, which requires fedale/geo-italy: package.yaml: spec.requires.fedale/geo-italy: fedale/geo-italy 2.0.0 does not fit ^1.0.
  ```

  Removing or renaming an item takes a major version anyway, so a requiring package with a
  `^` constraint waits for its own new version, the one allowing the new major. A rename keeps
  every reference (they're resolved by id), so only removals are named beyond the constraint.

## Upgrading a package

```bash
symfony console metadata:package:upgrade packages/shop-1.1.0 --dry-run
symfony console metadata:package:upgrade packages/shop-1.1.0
```

An upgrade applies only what the new version changed, and keeps what was changed on this
instance. It compares, item by item (an object's labels and settings, each field, each view,
each form, each translation), three states: the version installed, the new one, and what the
instance holds now.

| The new version... | This instance... | The upgrade |
|---|---|---|
| changed the item | did not | applies the new version |
| did not | changed it | keeps this instance's |
| changed it | changed it too, differently | stops: a **conflict** |
| added an item | — | creates it |
| removed an item | did not change it | removes it: a view, form, dashboard, block or section is deleted, a field or object archived (its data kept), a workflow deactivated, a role left to this instance |

- **Renames keep the data.** Items are matched by their id, not their name: a field renamed in
  the new version is renamed here, its column, values and every reference following.
- **Conflicts** stop the upgrade, listed, unless you choose: `--strategy=keep` keeps this
  instance's version of each, `--strategy=overwrite` takes the new one. A conflict resolved
  once is not asked again until a version changes that item again.
- **What was changed here stays this instance's**, upgrade after upgrade: the version installed
  is remembered as the package has it, not as the instance changed it, so a later version that
  changes the same item is a conflict too. An item deleted here does not come back by itself
  either. A package upgraded before 2026-12-24 is the exception: those upgrades took a change made
  here for the package's, and a later version that changes the same item overwrites it. Look for
  such items in the preview's changes before its next upgrade.
- **What the package does not own is never touched**: a field you added to one of its objects,
  your own objects, views and forms.
- **All or nothing**, as an install: one transaction, a step the app refuses rolls it all back,
  and `--dry-run` goes all the way then rolls back.
- **A field made required or unique, or no longer**, follows the [rules of a change by
  hand](field-types.md#changing-the-rules); the list of changes says so (`change field
  acme.product.seats (now required)`). A rule is taken away before anything is written, and added
  at the end: a migration step or a seed of the same version may fill the field first, and a form
  of the version ask for it. If the records don't follow it even then, or one of your forms
  doesn't ask for a field made required, the upgrade is refused with the reason, and nothing
  changes. A workflow the new version removes no longer keeps a field unique.
- **Refused before anything changes**: a version that is not newer than the installed one; a
  new object or form named like one of this instance's; a new field named like one you added to
  the same object (`objects/product.yaml: field acme.product.weight: object "product" already
  has a field "weight" of this instance: rename it first.`: your field stays yours, rename it
  and upgrade again); and the changes the app cannot make to
  an existing item yet: a field's type, an object's icon, a field moved to another object
  (`objects/product.yaml: field acme.product.seats: its type changed from number to text, which
  an upgrade cannot do yet: change it by hand first.`); a requirement as installed that the new
  version doesn't allow, and a new version that would break a package requiring it (see
  [Packages requiring packages](#packages-requiring-packages)). A change of an object's `key` is
  refused even in a new major version, which the format allows (`objects/product.yaml: object
  acme.product: its key changed from uuid to integer: the key of an object is fixed once it
  exists.`): every table pointing at the object holds keys of its type.
  The app's own rules apply too: a setting fixed once a field exists (a text's `maxLength`)
  cannot change.

### Upgrading the records

Records are matched by their key.

- A **seed new in this version** is written, as at install: a record whose key this instance
  already has is a conflict.
- A **`managed` seed**: a record the new version added is created, one it changed is updated
  (an empty value then clears its field), one it removed is deleted. A record the user changed
  since it was written (in a field of the package; a field of their own does not count), or
  deleted, is a conflict, resolved by `--strategy` as the other items are.
- A **`once` seed**: nothing happens; its records are the user's.
- A **`sample` seed**: nothing happens, whether its records were loaded or not. When the new version has
  sample records and none were loaded here, the upgrade says how many:
  [load them](#loading-them-later-and-removing-them) afterwards if you want them.

A field or an object renamed, by the new version or on this instance, changes no record: rows are
compared by the fields' ids, and written under the names they have here. The values of a field
archived here are left out.

The instance keeps a fingerprint of every record a seed wrote, as written: that is how it tells
whether the user changed it. An upgrade that does not write a record the user changed leaves its
fingerprint as it was: the record stays the user's.

### Migration steps

A change the comparison cannot infer, such as moving values from a field the new version
removes into the field replacing it, is a step of the manifest:

```yaml
spec:
  version: 2.0.0
  migrations:
    '2.0.0':
      - { op: copy_values, from: acme.product.phone, to: acme.profile.phone }   # one object only
```

Steps run once, for every version after the one installed up to the new one, in version order:
after the new fields exist, before the removed ones are archived. `copy_values` copies the values
of a field into another field of the same object, record by record, through the object's rules;
files are not copied. It is the only operation so far.

### Version numbers

The new version's number must fit what it changed since the version installed:

| Version | May |
|---|---|
| Major (`2.0.0` after `1.4.2`) | change anything: remove, rename, carry migration steps |
| Minor (`1.5.0`) | add items, change settings, conditions, a field's restriction (added, lifted or changed), search, unique sets, a workflow's definition, a role's rights |
| Patch (`1.4.3`) | change labels, layouts, forms, dashboards, blocks, the navigation, translations, a workflow's description and a role's label and description only |

`objects/tag.yaml: field acme.tag.colour: an addition needs a new minor version, 1.0.1 is not
one.` Who installs a minor version expects to lose nothing.

## Uninstalling a package

```bash
symfony console metadata:package:uninstall acme/shop --dry-run   # what would go, and what prevents it
symfony console metadata:package:uninstall acme/shop
```

Or **Uninstall…** on **Manage → Packages → Installed** ([admin](admin.md#packages--adminpackages)), for the workspace's super admins.

Uninstalling removes from the workspace everything the package created, in one transaction: all of
it goes or nothing does. Installed again, it is as the first time. There is no way back other than a
backup of the database, so you are first shown what goes and asked to type the package's name.

| Goes | Stays |
|---|---|
| Its objects: their tables, **every record, those you added or changed included**, the fields you added to them, their views, translations, permissions, history and portal identities | The packages it required, named when no other package requires them |
| Its forms, and the `{t:name}` texts nothing else places | Texts one of your forms or views places |
| Its workflows, with their versions and their runs | Your workflows, and the runs of theirs |
| Its blocks, taken out of the regions you had put them in | Your blocks, without the items that opened something gone |
| Its dashboards and navigation sections | What you had put in one of its sections: an object is listed under "Other" again |
| Its roles, taken from whoever holds them | Its roles you changed: they are your workspace's now, without the rights on what is gone |

The items you made and only exported under the package's name stay too: they were never installed by it.

It is refused, every reason listed at once, while:

- another installed package requires it: uninstall that one first;
- something that stays uses one of its objects: a relation, a many-to-many or a rollup of another object
  (an archived one too: its foreign key needs the table), a form, an active workflow, a dashboard, a block;
- a text, a form or a form view of yours places one of its blocks (`{block:name}`);
- an active workflow of yours calls one of its workflows;
- one of its workflows has a run [waiting](workflows.md#waits) to be resumed;
- something else is using its tables and does not let go within 5 seconds: try again.

The members' [own dashboards](dashboards.md#dashboards-of-ones-own) do not prevent it: the preview says how many show
its objects, and their tiles are then not available. A role that stays, or a text, keeps its name: installing the
package again needs it renamed or deleted first.

The files of the deleted records stay in the storage until the next
[`metadata:files:gc`](console.md#metadatafilesgc).

A record counts as changed when it differs in any field of the package from what the install wrote,
computed ones included: a rollup over records you added makes its record count too.

## Packages and workspaces

Every workspace installs and upgrades its packages on its own: an install creates the definitions
in the workspace's rows and the record tables in its data schema, and the other workspaces see none of
it. Workspaces may stay on different versions, each keeping its own changes.

```bash
symfony console metadata:package:install fedale/registration --workspace=acme
symfony console workspace:create globex --package=fedale/registration     # at creation
symfony console workspace:run --all -- metadata:package:upgrade fedale/registration --strategy=keep
```

[`workspace:run`](console.md#workspacerun) upgrades every workspace in a process of its own and carries on
past one that stops (a conflict, a field in the way): its output under the workspace's slug says
what to resolve there, with `--workspace=<slug>`.

## Publishing and downloading

A package travels as a `.tar.gz` archive, listed in an **index**: a JSON file any web server can
host, which says, for every version, where its archive is and its checksum.

```bash
# The author, once: a key pair; the secret key stays with the author, out of any repository
symfony console metadata:package:keygen ~/.acme-packages.key
# Every version: pack it, list it in the index (created if missing), signed
symfony console metadata:package:pack packages/shop acme-shop-1.0.0.tar.gz --index=index.json --sign=~/.acme-packages.key
# then put index.json and the archive on a web server, side by side, and publish the public key
```

```json
{
  "format": "metadata-driven/index/v1",
  "packages": {
    "acme/shop": {
      "1.0.0": { "url": "acme-shop-1.0.0.tar.gz", "sha256": "…", "requires": { "format": "metadata-driven/v2" } }
    }
  }
}
```

Until 2026-11-15 the index listed the same under `packages`; such an index is not read any
more: `pack` it again, or rename the key.

```bash
# Who installs: add the index once, with the author's public key, then name packages
symfony console metadata:package:repo add acme https://packages.acme.example/index.json --key=<public key>
symfony console metadata:package:search shop
symfony console metadata:package:install acme/shop            # the newest version
symfony console metadata:package:install acme/shop@1.0.0      # a given one
symfony console metadata:package:upgrade acme/shop            # from the index it came from
```

- **Signatures.** An index added with `--key` vouches for every version with an Ed25519
  signature of its name, version and checksum: a version without a valid one is refused, at
  `repo add` (every entry is checked) and again at each download, so an index replaced on its
  server by someone without the secret key installs nothing. An index without signatures is
  added only with `--unsigned`: its checksums then prove an archive is the one it lists, not who
  wrote the index.
- **Not the private network.** Indexes and archives on private, loopback or link-local
  addresses are refused, redirects included: an index cannot make the server request its own
  network. An index on an intranet needs `app.package.allow_private_networks: true` in
  `config/services.yaml`.
- **https only**, redirects included; an index over 5 MB, an archive over 50 MB or files over
  200 MB once unpacked are refused (`app.package.max_download_mb`,
  `app.package.max_unpacked_mb` in `config/services.yaml`).
- **The checksum first.** An archive whose sha256 differs from the one its index lists is refused
  before anything is unpacked. An archive holding anything but files and directories (a link, a
  device), or a path leaving the package (`..`, an absolute path), is refused too; and so is an
  archive whose package is not the name and version its index says.
- **Versions.** Without `@version`, the newest version is taken, skipping the ones the index
  marks `"yanked": true` (withdrawn: still installable by naming them) and those of another
  format.
- **One index per package.** When two indexes offer the same name, say which with
  `--repo=<name>`. An installation records the address of its index, and an upgrade looks there
  first.
- **The package catalog** is an index too, looked into before the others, as `catalog` (see
  [below](#the-package-catalog)).
- **Per workspace, or for every workspace.** `metadata:package:repo` manages the indexes of the
  command's [workspace](architecture.md#workspaces) (`--workspace=<slug>`). The system admin offers an index
  to every workspace with `system:package:repo add …` (same arguments): each workspace then lists it
  next to its own, marked "every workspace", and may not remove it. No two indexes a workspace sees
  share a name.
- `metadata:package:pack` writes reproducible archives: the same package gives the same
  archive and checksum, whatever the machine or the dates of its files.
- **Withdrawing a version**: `metadata:package:yank index.json acme/shop 1.1.0 --sign=<key>`
  marks it yanked (`--undo` lists it again). The signature covers the flag: without the key,
  nobody can list a yanked version again. It does not cover the index as a whole: an old copy
  of the index, from before the version was yanked, still verifies, until the catalog signs its
  indexes with an expiry.
- **In the admin**: **Manage → Packages** has a page each for installing, the installed
  packages, those the indexes offer, and the indexes; it previews an install or an upgrade, and resolves an upgrade's conflicts item by item
  (see [Admin UI](admin.md#packages--adminpackages)).

### Categories and tags

An index may say what its packages are about, for the admin's **Available** page to filter on, in a
`search.json` beside its `index.json` (the same address, with that file name). The package catalog
publishes one; for an index of your own, write:

```json
{
    "categories": { "commerce": "Commerce" },
    "packages": [
        { "name": "acme/shop", "category": "commerce", "tags": ["products", "orders"] }
    ]
}
```

A category is one of those listed, with its label, in the order to show them; categories and tags are
lowercase letters, digits and hyphens. The file is optional and not signed: it helps browsing, and
nothing is installed on its word. Without it, or when it cannot be read within 5 seconds, every
package is listed without a category.

## The package catalog

The central catalog is the GitHub repository
[fedale/metadata-driven-packages](https://github.com/fedale/metadata-driven-packages): it
holds the sources of every published version, and publishes them as a signed index on GitHub
Pages. Every instance uses it out of the box: `.env` sets

```bash
PACKAGE_CATALOG_URL=https://fedale.github.io/metadata-driven-packages/index.json
PACKAGE_CATALOG_KEY=ta4QYEX/ZmCA9xA0yPP4sRZLeqYqBvmCXazwXiGadEc=
```

The key is the catalog's public key (its `catalog.pub`), not a secret: the catalog is always
signed, and an entry whose signature does not match it is refused. To use another catalog, set
both in `.env.local`; to use none, set both empty (the tests do, in `.env.test`). Then name its
packages as any other:

```bash
symfony console metadata:package:search geo
symfony console metadata:package:install fedale/geo-italy
```

### Publishing to the catalog

Publishing is a pull request to the catalog adding the package's source directory: every pull
request is checked automatically, then reviewed by a maintainer before anything is listed. Your
vendor (`acme` in `acme/shop`) must be registered there first, in a pull request of its own (see
the catalog's README). Then, with a checkout of the catalog up to date next to this repository:

```bash
git clone git@github.com:fedale/metadata-driven-packages.git ../metadata-driven-packages
symfony console metadata:package:export acme/shop 1.1.0 /tmp/shop --object=… --license=MIT
symfony console metadata:package:publish /tmp/shop --dry-run   # what the catalog would refuse
symfony console metadata:package:publish /tmp/shop             # copied into the checkout
```

`metadata:package:publish` runs, against the checkout, what the catalog's check would refuse:
the format, a registered vendor, a package not removed, a version higher than the published
ones whose number fits what it changed (see [Version numbers](#version-numbers): the catalog
applies the same rules), 20 MB at most, no links; the packages it requires published in the
catalog, each in a version fitting its constraint and not yanked, the package checked against
the highest one (as an installation takes it), with no cycle of requirements. A package can't
be published together with one it requires: publish the required one first, in a pull request
of its own. Then it copies the directory to
`packages/<vendor>/<name>/<version>/` in the checkout and prints the git commands to propose
it: a branch, a commit, a push, a pull request against `main`. It never runs git itself. Who
owns the vendor is checked by the catalog, which knows the pull request's author.

A `README.md` in the package's directory is copied too: the catalog shows it on the
package's page, and so does the admin, in the package's **Details**
(see [Admin](admin.md#packages--adminpackages)).

## Not yet

- **Installing in the background**: an install from the admin runs in the request, however long it
  takes (see [Admin](admin.md#packages--adminpackages)). A worker, as for the large CSV imports,
  would free the page and pass a proxy's time limit; until then, the console installs a large one.
- **Packages requiring packages**: an upgrade never brings in a missing requirement (install
  it first); extensions (adding fields to a required object), optional requirements, and
  requirements on a version of metadata-driven itself aren't planned yet.

See the plan in [internal/package-plan.md](internal/package-plan.md).
