# Changelog

What changes from one version of the application to the next, the newest first. How the versions are
numbered and released: [docs/releasing.md](docs/releasing.md).

## Unreleased

## 1.23.0

- **The application speaks French, Spanish and German too**, next to English and Italian: the pages, the emails, the errors, the
  grids, the calendars and the numbers. Everybody picks theirs in the menu of their account, and who has picked none gets the
  browser's: somebody with a French browser, who read English until now, reads French. The labels of your objects stay as they are
  until you translate them, under Manage > Translations. To offer fewer languages, see
  [docs/i18n.md](docs/i18n.md#configuring-the-languages).
- A long name takes two lines in the menu on the left: it was cut, with the arrow that opens it.
- The log of a failed command masks a password with a `=` in the address of a server, and the secrets in a JSON list or in the query of an address, too.

## 1.22.0

- **The variables stay while a workflow is being written**: in the visual editor and in the YAML tab, the fields of the record left the
  list as soon as a step was added, and came back once it was complete.
- **The roles of a package are there as soon as it is installed**: installed from the admin, they were in no list, so nobody could be
  given one, until another role was changed. The same could happen with an upgrade or an uninstall.
- The stack of the public image makes the key of OpenID Connect too: "Sign in with Telaium" on another site works without a setting
  ([docs/api.md](docs/api.md#openid-connect)).
- **`user:password`** gives an account a new password from the command line: for the administrator who forgot theirs where no email is
  set up ([docs/console.md](docs/console.md#userpassword)).
- Going back to a backup on the same server empties Redis too: the settings and the roles changed after it stayed in force
  ([docs/deployment.md](docs/deployment.md)).
- **A password given to a command that fails is no longer in the application's log**: `user:create --password=…` and
  `workspace:create --admin-password=…`, refused, were logged as typed. The log now has the command's name and what it was given, the secrets as `***`.
- cbor-php 3.5.2, which reads the passkeys: a crafted answer could keep the server busy for seconds and exhaust its memory.

## 1.21.2

- **A list filtered on a related record keeps its filter**: its box went back to "All" while the filter was on, and the next filter
  or search dropped it without a word, showing records of the others too. The box now says how many are chosen, and the funnel removes
  them (gridview-bundle 1.16.3).

## 1.21.1

- The stack of the public image keeps the password of the database's superuser out of the application's containers.
- SVG logos: a copy of copies is dropped however its address is written.

## 1.21.0

- **The application is called Telaium**: in the title of the pages, the top bar and the footer (a workspace's own name and logo still
  take its place), as the sender of the emails, and in the authenticator app of who turns two-factor authentication on from now on.
  The packages' format keeps its name, `metadata-driven/v2`: nothing to change in them.
- **A roomier record page**: as wide as its title, the fields on two columns, the groups of a layout without a box of their own, the
  related records side by side. Its title names the record, "Edit Ada Lovelace", no longer "Edit person". Its header, with Save, stays in view as the page scrolls.
- **Blocks for the assistants**: `list_blocks`, `get_block`, `preview_block` (as a role, too), `save_block` and `delete_block`, over MCP and
  in the assistant of the application. Placing a block stays with you ([docs/mcp.md](docs/mcp.md#changing-the-model-in-place)).
- **Check** on a formula field shows its result: the browser dropped it, and the button seemed to do nothing.
- "Unsaved changes" on a field's page shows only once something is changed.
- **A deleted record can come back**: **Deleted records**, above the grid of an object, lists them with who deleted them and when, and
  **Bring back** returns one with its values, its files and the records deleted with it. For whoever may delete the object's records
  ([docs/history.md](docs/history.md#bringing-a-deleted-record-back)). The history of the REST API has a new action, `restore`.
- The list of an object's fields tells their settings in words, no longer as JSON.
- **Open source, under the MIT licence.** The library that cleaned the SVG logos was under the GPL: a sanitizer of our own takes its
  place. It keeps what draws a still picture; an SVG that is not well-formed, or that declares entities, is refused. The logos already uploaded stay.
- **An image to download**, in preparation: `docker/standalone/compose.yaml` starts everything and makes its own secrets
  ([docs/deployment.md](docs/deployment.md#from-the-public-image)). Not published yet.
- **The history names fewer records**: "because Acme was deleted" shows only to whoever may read that very record, by the rows of their
  role too, no longer to everyone reading its object ([docs/history.md](docs/history.md#who-sees-what)).
- Security updates of three libraries: `egulias/email-validator`, `league/commonmark`, `nette/utils`.

## 1.20.1

- The image of the production stack builds again: with 1.20.0 it stopped, `cache:clear` taking more than the 128 MB PHP allows. Only
  the build has more; a running container keeps its limit.

## 1.20.0

One migration: `doctrine:migrations:migrate`.

- **Blocks inside the content**: a tile of a dashboard as a block, in any region but the header, for whoever may see it;
  and `{block:name}`, which places a block in a text or in the layout of a form or of a form view
  ([docs/admin.md](docs/admin.md#blocks-inside-the-content)).
- **Blocks in the packages**: exported (`--block`, or ticked on the page), installed, upgraded and uninstalled as the rest. A
  package never changes the layout: after an install, a link takes you to place the blocks it brought. An export with a form that
  places a block asks for that block too ([docs/packages.md](docs/packages.md#blocks)).
- The production stack keeps an **access log**, in the `logs` volume: a line per request, for 7 days, without what follows the
  `?`, cookies or the secrets of the links. It holds IP addresses: `ACCESS_LOG=` turns it off, `ACCESS_LOG_KEEP` changes how long
  ([docs/deployment.md](docs/deployment.md#the-access-log)).
- In a short conversation the menu of `@` keeps within the page, under the text if there is more room: its first names were out
  of reach. On a phone the text of a message has the whole width, and the form that edits one opens with its buttons in view.
- **Messages from a workflow**: the new step `send_message` writes to members, roles or a group in the name of whoever activated
  the workflow, and says so on the message ([docs/workflows.md](docs/workflows.md#messages)).
- **Messages for assistants**: four tools of the MCP server read and send them, for a token made with **Messages too** or an
  application given the messages' scopes ([docs/mcp.md](docs/mcp.md#messages)). The assistant in the application can send one, after your
  yes, and reads none.

## 1.19.0

One migration: `doctrine:migrations:migrate`.

- **A visual editor for your own blocks**, in Manage → Blocks: a menu is made from the list of what the workspace has, dragged
  in order and set in a panel; a text is written in a plain field. The preview shows the block, before it is saved, as a role
  sees it. The YAML stays, in its own tab ([docs/admin.md](docs/admin.md#your-own-blocks)).
- **Grids** among the admin pages of an object, next to its Views: the options of its grids, which only the **Settings** above
  a grid opened ([docs/settings.md](docs/settings.md#the-grids)).
- **Naming things in a message**: `@` names a member, who is told at once, or an object, a view, a record, a dashboard or a workflow, by a name
  that shows only to whoever may see it ([docs/messages.md](docs/messages.md)).
- **Messages over the REST API**: `/api/v1/conversations` and `/api/v1/messages`. A personal token opens them only if made
  with **Messages too**, an application only with the new scopes `messages:read` and `messages:write`: those that exist
  don't. An application given these scopes alone reads no record ([docs/api.md](docs/api.md#messages)).
- **Real time**: messages, reactions and notifications show on the open pages as they arrive, in the Docker stack. It is on after
  an update, with nothing to set: the hub is in the web server's image, which takes longer to build this once
  ([docs/deployment.md](docs/deployment.md#real-time)). Elsewhere the pages ask, as before.
- A checkbox with a help text has it underneath, where the box was pushed to the right of it.

## 1.18.2

Security corrections, no migration: update as soon as you can. The address of a request was checked as it was written, while
the application opens it decoded, so one written with encoded letters (`/%61pi/` for `/api/`) went past these checks:

- A **read-only token**, or an application without `records:write`, could write records, within the permissions of its
  member.
- Someone signed in to a **portal** could open the pages of another portal, and put off a password change asked of them.
- The **limit of requests** of the API was not counted.

The console's pages were reached on a workspace's host too, where their role still kept everyone out. If you use read-only
tokens or more than one portal, look in the web server's log for addresses with a `%` in their first part, such as
`/%61pi/` or `/api%2F`.

## 1.18.1

- **Fold the columns on narrow screens**: a row opened with its **+** stays open, where it closed at once (gridview-bundle
  1.16.2).
- On a phone, **Leave** and **Remove** on the page of a group of messages are in view, and on a small one the **Add** button of
  Manage → Blocks → Layout is no longer cut.

## 1.18.0

Three migrations: `doctrine:migrations:migrate`. Then `workspace:run --all -- access:sync`, for the new permission.

- **Blocks of your own**: a menu, whose items open objects, views, forms, dashboards, pages or outside addresses, or a text in
  Markdown, written in YAML in Manage → Blocks and placed like the others. An item shows only to whoever may open it, and
  `visible_to` hides a block or an item from whoever has none of the roles or permissions listed. Their texts are translated
  with the others ([docs/admin.md](docs/admin.md#your-own-blocks)).
- **Messages** between the members, at `/messages`: conversations of two and groups, replies, edits, reactions, an emoji list, what is unread, told by the
  bell after five minutes. For the roles given `messages.use`; a conversation is read by its participants only, no admin
  included ([docs/messages.md](docs/messages.md)).
- On a phone there is **one menu**: the button of the top bar opens the sidebar's blocks too, which had a **Menu** button of
  their own, and no link shows twice ([docs/architecture.md](docs/architecture.md#page-layout)).
- The **Settings** above an object's grid hold 26 options, such as the rows per page, the pagination, the filters and which
  parts of the grid to show. They are kept once per object and count for all its views; what a view says still wins, and the
  form names the views that do. A value saved before on a view that is not the default one is no longer read: it is listed,
  and can be deleted, in `/console/settings/stored` ([docs/settings.md](docs/settings.md#the-grids)).
- The same options for a whole workspace, on **Settings → Grids** (`/admin/settings/grids`, for whoever holds
  `admin.settings`), and for every workspace, on the console (`/console/settings/grids`). An empty field names what it
  inherits and from where; the workspace's page lists the objects with settings of their own. The window above a grid no
  longer has **All grids**: `admin.metadata` alone changes one object at a time.
- Record grids can also show **cards** and a **list**, not only the table and the board: the settings choose which ones to
  switch between, and which one opens. Nothing changes until they do.
- On narrow screens a grid can **fold its columns** under the row instead of scrolling sideways, the last ones first; a view
  orders them with `priority` on a column ([docs/views.md](docs/views.md#columns)). Off until a setting turns it on.
- The **text when nothing is found** and an object's **table caption** can be written in each language.
- A grid view decides any of these options for itself, with **`options`** in its YAML or in the visual editor's grid settings,
  and wins over its object, the workspace and the system ([docs/views.md](docs/views.md#options-of-the-grid)). A package
  whose views have `options` needs this version.
- A view with a board chooses how it **opens**: as a board, as a table, or as the settings say.
- A view can ask for more than 100 rows per page: they were cut to 100.
- On a phone, the **Per page** selector under a grid shows its number, which was squeezed out of view (gridview-bundle 1.16.1).

## 1.17.0

One migration: `doctrine:migrations:migrate`.

- Every page of a workspace has the **same sidebar**: Objects, Forms, Views and Dashboards, then **Manage**, the admin's
  sections, folded outside the admin. The grids, the records, the forms and the imports, which had none, have it too; what a
  page adds of its own (My account, an object's admin pages) comes first. On a phone it is behind a **Menu** button.
- **Manage → Blocks**: the menus around the pages are blocks, and the admin says where each goes: in the header, the sidebar,
  above or below the content, the footer; on every page, or on those of Records, the dashboards, Manage or My account. A layout
  gives no access to anyone. `blocks:reset` brings the standard one back
  ([docs/admin.md](docs/admin.md#blocks--adminblocks)).
- A wide table no longer makes the whole page scroll sideways on a phone.
- A package's **Details** has **Install now**, which installs it without the trial, in half the time; **Try and preview…** is
  still there for whoever wants to see first what it brings ([docs/admin.md](docs/admin.md#packages--adminpackages)).
- On a phone, the top bar is one row: a menu button unfolds its links and the workspaces
  ([docs/architecture.md](docs/architecture.md#page-layout)). The notifications no longer stick out of the window.
- On a touch screen, fields are written at 16px at least, so that Safari on iOS does not zoom in on them.

## 1.16.0

- **Manage → Packages → Installed** offers **Upgrade to …** beside a package's version when an index has a newer one, as
  Available does.

## 1.15.0

One migration: `doctrine:migrations:migrate`.

- A package can carry **sample records**, examples to try it with, apart from those it needs. Installing it asks whether to
  load them: a checkbox in the admin, `--with-samples` on the console. No upgrade touches them, their dates may count
  from the day they are loaded, and `metadata:package:export --sample` writes them
  ([docs/packages.md](docs/packages.md#sample-records)). A package with samples needs this version.
- The sample records of an installed package can be **loaded later and removed**, from the Installed page or with
  `metadata:package:samples:load` and `metadata:package:samples:remove`. By default only those nobody changed go, and no other
  record is touched; `--all` takes the others too, after a preview
  ([docs/packages.md](docs/packages.md#loading-them-later-and-removing-them)).
- Installing a package from the admin names its two steps: **Try and preview…** runs the trial, which changes nothing, and
  **Confirm and install** installs it. Both links used to read "Install"
  ([docs/admin.md](docs/admin.md#packages--adminpackages)).

## 1.14.1

No migration.

- A page showing a board takes the whole window, so that more lanes are in view without scrolling, and the words of
  **Move to…** stay on one line in a narrow card ([docs/views.md](docs/views.md#the-board)).

## 1.14.0

No migration.

- A grid view can show its records on a board, a lane per value of a select or status field, next to the table: each lane
  with its count, its cards and, on request, a total per currency. It is a `board` key of the view, in the visual editor too
  ([docs/views.md](docs/views.md#the-board)).
- A card changes lane by dragging it or from its **Move to…** menu: an update as any other, with its permissions, workflows
  and history. A status takes its transition, and a lane that needs more, such as the reason of a loss, asks for it first
  ([docs/views.md](docs/views.md#moving-a-card)).

## 1.13.0

No migration.

- **Manage > Views** lists the views of every object, with a search and a filter by type. **Add view** asks for the object
  and the type, and what is opened from there comes back there ([docs/admin.md](docs/admin.md#views--adminviews)).
- A new form starts from an object, with all its fields, or from a form view, whose layout is copied; the commented example is
  still there. **Create a form** on a form view does it in one step
  ([docs/forms.md](docs/forms.md#starting-a-form)).
- A form has a visual editor next to its YAML: sections to add from the relations there are, fields to choose, order and
  require, service fields, columns, rows, and groups with a title to drag the fields into. The YAML keeps its comments; a layout
  with other HTML is still written there ([docs/forms.md](docs/forms.md#the-visual-editor)).
- The **Preview** of a form shows it as it is written, before saving, a new one too, or the errors that would refuse it
  ([docs/forms.md](docs/forms.md#the-preview)).

## 1.12.0

No migration.

- A record can be read through a form: `/f/<form>/<id>` shows it with its related records, laid out as the form does,
  with the values in place of the inputs. **View** leads there from the grid, the record and the form
  ([docs/forms.md](docs/forms.md#the-view-of-a-form)).
- **Records** has a **Views** page with every grid view one may open. The views of the workspace's sections move there
  from **Objects**, where an object listed only through a view is now under **Other**
  ([docs/getting-started.md](docs/getting-started.md#the-home-page)).
- **Add a view** asks for the type first, grid or form, then for its definition, with the help and the example of that
  type only. "Used for" is now "Type" ([docs/admin.md](docs/admin.md#views--adminviews)).
- A grid view has a visual editor next to its YAML: columns to drag, hide and rename, virtual columns, renderers, the
  initial order, with a preview of the first records. A new one starts with every field of the object
  ([docs/views.md](docs/views.md#the-visual-editor)).
- A form view has a visual editor next to its HTML: groups with a title, side by side or one below the other, and the
  fields to drag into them. A layout with anything else in it is still edited as HTML, untouched. A new one starts with
  every field in one group ([docs/views.md](docs/views.md#the-visual-editor-of-a-layout)).
- A form view whose layout places no field is refused, with a message saying what a layout is. It applies to
  `metadata:view:save` and to the packages too; a view already saved stays until it is saved again.

## 1.11.0

No migration.

- The **Details** of an available package show its category and tags too, each leading to the packages that share it.

## 1.10.0

No migration.

- **Manage → Packages → Available** shows each package's category and tags, and filters on them, for the indexes that
  classify their packages, as the package catalog does ([docs/admin.md](docs/admin.md#packages--adminpackages)).

## 1.9.0

No migration.

- The visual editor of a workflow asks what starts it with a card each: a record event, a webhook, a schedule, another
  workflow or someone, by hand ([docs/workflows.md](docs/workflows.md#the-page)). The definitions do not change.
- **Add workflow** asks for a name and one of these cards, and opens the visual editor on an empty draft; the whole
  definition can still be written in YAML there. The system console has its own cards, one for each platform event.

## 1.8.0

No migration.

- **Manage → Packages → Available** says what each package is for, and how many objects and records it holds. Its
  **Details** list everything it creates, what is installed along with it, about how long it takes, and its author's
  README, before anything is installed ([docs/admin.md](docs/admin.md#packages--adminpackages)).

## 1.7.0

No migration.

- A package can be uninstalled, with everything it created and every record of its objects: by a super admin from
  **Manage → Packages → Installed**, or with `metadata:package:uninstall` ([docs/packages.md](docs/packages.md#uninstalling-a-package)). It shows what goes and asks for the
  package's name; it is refused while something that stays uses it.
- While a package is checked, installed or upgraded in the admin, a dialog says that it is running and for how
  long, what it is at (its items and records, in **Details**), and stops it with **Cancel** ([docs/admin.md](docs/admin.md#packages--adminpackages)). Hovering an **Install…** link no longer starts the trial install,
  and the page of a trial says that nothing is installed yet.
- A large package no longer runs out of PHP's time or memory when it is installed from the admin, and the user's other
  tabs no longer wait for it. A download from an index is cut after two minutes. Writing its records takes little more than half the time. In debug, the profiler keeps a request's first 1,000 queries only.

## 1.6.0

No migration.

- A filter of a dashboard's tile can be on days that move with today, as "this month" or "the next 30 days"
  (operator `period`, [docs/dashboards.md](docs/dashboards.md#filters)). The periods have three more, for the filters of a page
  too: the last 7 days, the next 7 and the next 30. An earlier application refuses a package that uses either.
- The editor of a dashboard or a form shows its Format button with the YAML tab only.

## 1.5.0

No migration.

- A dashboard's bars and lines can have several series, a value of a second field each (`split_by`): the amount by
  month, split by stage ([docs/dashboards.md](docs/dashboards.md#several-series)). An earlier application refuses a
  package whose dashboard has a `split_by`.
- The admin's lists with nothing in them all say so in the same way, with an icon, and so does a grid whose filters
  find nothing.

## 1.4.0

No migration.

- Whom a personal dashboard is shared with gets a notification ([docs/dashboards.md](docs/dashboards.md#sharing-one)).

## 1.3.0

Two migrations (`Version20270104100000`, `Version20270105100000`), then `access:sync` in each workspace (`workspace:run --all -- access:sync`)
for the new permission.

- A member with the permission `dashboards.personal`, given to no role at first, makes dashboards of their own, on
  what they may read and seen by nobody else ([docs/dashboards.md](docs/dashboards.md#dashboards-of-ones-own)).
- They can share one with members and roles, to read only, each with their own rights
  ([docs/dashboards.md](docs/dashboards.md#sharing-one)).
- They can start from a copy of any dashboard they see; who manages the model can make one of their own the
  workspace's ([docs/dashboards.md](docs/dashboards.md#copying-a-dashboard)).

## 1.2.0

No migration.

- A dashboard's tile downloads its rows, for Excel or as CSV ([docs/dashboards.md](docs/dashboards.md#downloading-the-rows-of-a-tile)).
- A dashboard refreshes by itself, every 1 to 60 minutes, where its definition says so (`refresh`): the filters stay,
  a tab not in view reads nothing, the reader can pause it ([docs/dashboards.md](docs/dashboards.md#refreshing-by-itself)).
  An earlier application refuses a package whose dashboard has a `refresh`.
- The Excel export of a grid writes the number fields as numbers in every language, and leaves the texts
  alone: 1.234 written in Italian became 1.234, the code 00184 became 184, and a text such as `a <b c`
  was cut ([docs/views.md](docs/views.md#one-grid-per-view)).

## 1.1.0

Three migrations: the Docker stack runs them as it starts; elsewhere, `composer install`, then
`doctrine:migrations:migrate`.

- Dashboards: pages of tiles on the records of one or more objects (a number, a bar, line or pie
  chart, a table of counts and sums, a list of records), with filters common to the page kept in its
  address and the records behind each value one click away, made at `/admin/dashboards` with a visual
  editor (tiles added, dragged and resized with a live preview) or in YAML, from a first one proposed for
  an object or a form if wanted, seen at `/dashboards` by every
  member or by the roles chosen, each with their own rights ([docs/dashboards.md](docs/dashboards.md)).
  The sections of the navigation list them, their texts are translated with the other labels, and a
  package carries them (package format 2.13: an earlier application refuses such a package).
  An assistant reads them, and proposes, previews and saves them ([docs/mcp.md](docs/mcp.md#dashboards)).

- Passkeys: an account adds them on its security page and signs in with a fingerprint, a face or a PIN
  instead of the password and the code of two-factor authentication, on the installation's own hosts
  ([docs/access.md](docs/access.md#passkeys)). An email tells of each one added, and resetting a
  forgotten password removes them all. They belong to `WORKSPACE_BASE_HOST`: changing it later makes
  them useless.

- ChatGPT connects to the MCP server: a client whose metadata document asks for an authentication this
  server does not offer, but may do without one, is taken as a public client
  ([docs/api.md](docs/api.md)).

## 1.0.0

The first numbered version: everything built until then, the version itself included (`VERSION`,
`system:version`, the footer of the admin and of the system console, the MCP server's `serverInfo`).
