# Console commands

Every command runs through the Symfony CLI, which hands PHP the database URL of the Docker
container:

```bash
symfony console <command> [arguments] [options]
symfony console <command> --help        # the same reference, from the command itself
```

| Command | Purpose |
|---|---|
| [`metadata:object:create`](#metadataobjectcreate) | Create an object, and its table |
| [`metadata:field:create`](#metadatafieldcreate) | Add a field to an object, and its column |
| [`metadata:field:settings`](#metadatafieldsettings) | Change some settings of an existing field |
| [`metadata:field:rules`](#metadatafieldrules) | Make an existing field required or unique, or no longer |
| [`metadata:field:condition`](#metadatafieldcondition) | Make a field apply only while another field holds some values |
| [`metadata:field:restrict`](#metadatafieldrestrict) | Restrict a field for writing, or for reading and writing, or lift its restriction |
| [`metadata:object:label`](#metadataobjectlabel) | Choose the field that names the records of an object |
| [`metadata:object:search`](#metadataobjectsearch) | Choose how the records of an object are searched |
| [`metadata:object:unique`](#metadataobjectunique) | Make a set of fields unique together, or no longer |
| [`metadata:view:save`](#metadataviewsave) | Create or replace a view: an HTML layout of the record form, or the YAML columns of the record grid |
| [`metadata:view:delete`](#metadataviewdelete) | Delete a view |
| [`metadata:form:save`](#metadataformsave) | Create or replace a form from its YAML definition |
| [`metadata:form:delete`](#metadataformdelete) | Delete a form (its records stay) |
| [`metadata:translation:set`](#metadatatranslationset) | Translate a text of the metadata into a language, or define a text of your own |
| [`metadata:translation:list`](#metadatatranslationlist) | List the translation keys, with their texts in a language |
| [`metadata:rename`](#metadatarename) | Give an object, or one of its fields, a new machine name |
| [`metadata:archive`](#metadataarchive) | Take an object or a field out of the application, its data kept; `--restore` brings it back |
| [`metadata:purge`](#metadatapurge) | Delete an archived object or field for good, its data with it |
| [`metadata:list`](#metadatalist) | List the objects, or the fields of one object, and what is archived |
| [`metadata:table:list`](#metadatatablelist) | List the tables of the data schema no object owns, loaded into the database by hand |
| [`metadata:table:adopt`](#metadatatableadopt) | Make one of those tables an object, its records and keys kept |
| [`metadata:files:gc`](#metadatafilesgc) | Delete the stored files no record references any more |
| [`workflow:run`](#workflowrun) | Run a manual workflow, on a record or none, with the answers of its form |
| [`workflow:secrets:key`](#workflowsecretskey) | Print a new key for `WORKFLOW_SECRETS_KEY` |
| [`workflow:runs:gc`](#workflowrunsgc) | Delete the runs of the workflows older than the days they are kept |
| [`record:import`](#recordimport) | Import the rows of a CSV file into an object, all or nothing |
| [`record:history`](#recordhistory) | Print the history of a record: who created, changed and deleted it, which fields from what to what |
| [`portal:object:enable`, `portal:object:disable`, `portal:identity:invite`, `portal:identity:list`, `portal:identity:deactivate`](#portalobjectenable-portalobjectdisable-portalidentityinvite-portalidentitylist-portalidentitydeactivate) | Make an object a portal object, give a record access to the portal, list and deactivate the identities |
| [`api:key:create`, `api:key:list`, `api:key:revoke`](#apikeycreate-apikeylist-apikeyrevoke) | Make an API key acting as a role (its token printed once), list the keys, revoke one |
| [`metadata:package:export`](#metadatapackageexport) | Write objects, their fields and views, forms and their translations as a package |
| [`metadata:package:validate`](#metadatapackagevalidate) | Check that a package follows the format, without installing it |
| [`metadata:package:install`](#metadatapackageinstall) | Install a package: its objects and their tables, fields, views, forms and translations, all or nothing |
| [`metadata:package:list`](#metadatapackagelist) | List the packages installed, with their versions |
| [`metadata:package:keygen`](#metadatapackagekeygen) | Make a key pair to sign the packages of an index with |
| [`metadata:package:pack`](#metadatapackagepack) | Pack a package into an archive, and list it in an index |
| [`metadata:package:repo`](#metadatapackagerepo) | List, add or remove the indexes packages are downloaded from |
| [`metadata:package:search`](#metadatapackagesearch) | Find packages in the indexes, with the version installed here |
| [`metadata:package:yank`](#metadatapackageyank) | Withdraw a version from an index, or list it again |
| [`metadata:package:publish`](#metadatapackagepublish) | Prepare a package version for the central catalog: copied into a checkout of it, ready for a pull request |
| [`metadata:package:upgrade`](#metadatapackageupgrade) | Upgrade an installed package to a new version: only what it changed, what this instance changed kept |
| [`metadata:package:uninstall`](#metadatapackageuninstall) | Uninstall a package: everything it created and every record of its objects, all or nothing |
| [`metadata:package:samples:load`](#metadatapackagesamplesload) | Load the sample records of an installed package, all or nothing |
| [`metadata:package:samples:remove`](#metadatapackagesamplesremove) | Remove the sample records of a package: those not changed here, or all of them |
| [`schema:sync`](#schemasync) | Align the record tables with the metadata |
| [`system:version`](#systemversion) | Print the application's version |
| [`mail:test`](#mailtest) | Send a test email, to check `MAILER_DSN` and `MAILER_FROM` |
| [`notifications:gc`](#notificationsgc) | Delete the notifications older than the days they are kept |
| [`oauth:gc`](#oauthgc) | Delete the applications' expired OAuth codes and tokens, and the unused applications that came by themselves |
| [`oidc:key:generate`](#oidckeygenerate) | Generate an RSA private key for signing OpenID Connect ID tokens |
| [`portal:gc`](#portalgc) | Delete the portal sign-ups whose confirmation link expired |
| [`record-activity:gc`](#record-activitygc) | Delete the lines of the records' activity older than the days they are kept |
| [`system-log:gc`](#system-loggc) | Delete the lines of the system admins' log older than the days they are kept |
| [`workspace:create`](#workspacecreate), [`workspace:list`](#workspacelist), [`workspace:rename`](#workspacerename), [`workspace:suspend`, `workspace:resume`](#workspacesuspend-workspaceresume), [`workspace:reset`](#workspacereset), [`workspace:delete`](#workspacedelete), [`workspace:plan`](#workspaceplan), [`workspace:domain:*`](#workspacedomainset-verify-remove-check), [`workspace:run`](#workspacerun) | Create, list, rename, suspend, resume, reset and delete workspaces, put one on a plan, give one a domain of its own; run a command for several of them |
| [`workspace:files:move`](#workspacefilesmove) | Move the files stored before workspaces had directories into their workspace's directory, once |
| [`preferences:show`, `preferences:set`](#preferencesshow-preferencesset) | Show or set the theme, the language and the formats of a workspace, or of the system with `--system` |
| [`branding:set`, `branding:clear`](#brandingset-brandingclear) | Set or remove the style, the colour, the note, a file or the layout of a workspace's branding |
| [`blocks:reset`](#blocksreset) | Put the blocks of a workspace's pages back in the standard layout |
| [`setting:list`, `setting:set`, `setting:delete`, `setting:scoped:set`, `setting:scoped:delete`](#settinglist-settingset-settingdelete) | List, write and delete any setting of `fedale/setting-bundle`, of the system or of a workspace |
| `system:admin` | List, grant or revoke the system admins who may enter the system console — see [Workspaces](workspaces.md#the-system-console) |
| `system:package:repo` | List, add or remove the package indexes offered to every workspace — see [Packages](packages.md#publishing-and-downloading) |
| `user:create` | Create a user who can sign in, a member of the command's workspace; for someone else, with a welcome link (`--send-link`) or a password to change (`--must-change`) — see [Users and permissions](access.md#usercreate) |
| [`user:deactivate`, `user:activate`](#userdeactivate-useractivate) | Stop an account from signing in anywhere, its data kept; let it sign in again |
| [`user:delete`](#userdelete) | Delete an account for good, in every workspace |
| [`user:password`](#userpassword) | Give an account a new password, without its old one nor an email |
| [`user:2fa:disable`](#user2fadisable) | Turn an account's two-factor authentication off (a lost phone and backup codes) |
| [`user:2fa:key`](#user2fakey) | Print a new key for `SECURITY_TOTP_KEY` |
| [`session:gc`](#sessiongc) | Delete the expired PHP sessions kept in the database (`SESSION_DSN=postgres`) |
| [`user:sessions:gc`](#usersessionsgc) | Delete the sessions ended longer ago than the days they are kept, and the expired "keep me signed in" tokens |
| `workspace:member:add`, `workspace:member:remove`, `workspace:member:list` | Let a user sign in to a workspace, or no longer; list a workspace's members — see [Users and workspaces](access.md#users-and-workspaces) |
| `access:sync` | Create the permissions of every object, the admin permission and the super admin role — see [Users and permissions](access.md#permissions) |
| `rbac:*` | Roles, permissions and assignments (`fedale/rbac-bundle`) — see [Users and permissions](access.md#roles) |

## The commands that change the system are logged

A command that changes the system, rather than a workspace's data, is recorded in the
[system admins' log](workspaces.md#the-system-console), as the console's pages are: the
`workspace:*` commands that change a workspace, `system:admin`, `user:create`, `user:activate`,
`user:deactivate`, `user:delete`, `user:password`, `user:2fa:disable`, `workspace:member:add` and `remove`, the
`setting:*` and `setting:scoped:*` commands that write, `preferences:set`, `branding:set` and
`clear`, `blocks:reset`, `system:package:repo`, `workspace:files:move`, `api:key:create` and `api:key:revoke`, `portal:object:enable`
and `disable`, `portal:identity:invite` and `deactivate`. Each run is one line, `command.<name>`,
with the arguments and options you typed (a secret's value shown as `***`), the shell's user and
machine, and its outcome: done, refused (exit code 2, invalid input) or failed. The commands that
only read, and the routine `*:gc` ones, aren't logged.

Any command that fails is in the application's log too, with its error and what it was given, its
secrets masked in the same way.

## Which workspace a command works for

Every command takes a global `--workspace=<slug>` option. The application's commands (`metadata:*`,
`schema:sync`, `record:*`, `user:*`, `access:*`) and the bundles' `rbac:*` work for the default
workspace, `default` unless `WORKSPACE_DEFAULT` says otherwise, when you leave it out:

```bash
symfony console metadata:list                   # the default workspace's objects
symfony console metadata:list --workspace=acme     # workspace acme's
```

The other commands (the migrations, Doctrine's, `cache:clear`) and the `workspace:*` commands work
for no workspace, as the system, across all of them, unless `--workspace` names one. An unknown or suspended workspace stops the command:
`There is no workspace "acme".` See [Architecture](architecture.md#workspaces).

## How the commands change the database

The `metadata:*` commands that write a definition run in **one PostgreSQL transaction**: they save
the definition in the `core` schema, then the Schema module applies the matching DDL to the record
table in the workspace's data schema (`data_<id>`). If the DDL fails, the definition is rolled back too (PostgreSQL DDL is
transactional), so metadata and tables never disagree. Every DDL statement applied is logged in
`core.schema_change_log`.

Names (objects, fields, inverse relations) become SQL identifiers, so they follow one rule:
2 to 50 characters, lowercase letters, digits and single underscores, starting with a letter
(`first_name`, `address2`; not `FirstName`, `_tmp`, `a__b`). They are quoted in SQL as well, so
reserved words such as `order` or `select` are fine. Names can be changed with
[`metadata:rename`](#metadatarename).

Errors are printed in red and the command exits with a non-zero code; nothing is saved.

---

## `metadata:object:create`

Create an object (a record type) and its table.

```
metadata:object:create [--icon=ICON] [--key=KEY] <name> <label-singular> <label-plural>
```

| Argument / option | Description |
|---|---|
| `name` | Machine name, e.g. `pet`. The table is `data_<id>.c_<name>`. |
| `label-singular` | Shown in the UI, e.g. `Pet` ("New pet", "Pet created.") |
| `label-plural` | Shown in the UI, e.g. `Pets` (grid title, home page) |
| `--icon` | Icon name, stored for the admin UI (not shown yet) |
| `--key` | The type of the records' id: `uuid` (the default, made by the application) or `integer` (numbered by the database: 1, 2, 3…). Fixed once the object exists |

```bash
symfony console metadata:object:create pet Pet Pets
symfony console metadata:object:create contact Contatto Contatti --icon=user
symfony console metadata:object:create ticket Ticket Tickets --key=integer
```

The table starts with the system columns: `id` (the primary key: a UUID, or with `--key=integer`
a `bigint` identity column the database numbers), `created_at`, `updated_at`,
`created_by`, `deleted_at` (records are soft deleted) and `sort` (an integer, positive or
negative, default `0`, for the manual order of the records; the application does not use it yet).
Tables created before `sort` existed get it from [`schema:sync`](#schemasync).

### System fields

Every object is also made with three **system fields**, Yes / No, true by default: `active`,
`listed` and `visible`. Unlike the system columns they're fields: forms, grids, conditions,
workflows and the API use them as any other, and the record form shows them after the object's
own fields. Every grid has them as hidden columns after its own, which the "Columns" menu turns
on; a grid view listing one shows it as it says. A form node or a junction row leaves them out
unless its `fields` list names them: the records get their defaults. Until relabeled, their labels come in the user's language (in
Italian, "Attivo", "Elencato", "Visibile"); a translation set for the workspace comes first.
Their label and settings can change; they can't be renamed,
archived nor restricted. Their columns are `BOOLEAN DEFAULT true`, so a table that gets them
already holding records has them true.

Creating a `boolean` field named `active`, `listed` or `visible` takes the system field over: it
gets the label and settings given (still true by default unless the settings say otherwise), and
its id is returned. That keeps packages and scripts written before the system fields working.
A field of another type can't take those names.

Fails when the name is invalid or already used.

## `metadata:field:create`

Add a field to an object, and the matching column to its table.

```
metadata:field:create [--required] [--unique] [--settings=JSON] <object> <name> <type> <label>
```

| Argument / option | Description |
|---|---|
| `object` | The object's machine name |
| `name` | The field's machine name; also the column name. `id`, `created_at`, `updated_at`, `created_by`, `deleted_at`, `sort` are reserved; `active`, `listed`, `visible` take the [system field](#system-fields) over (`boolean` only). |
| `type` | `text`, `number`, `boolean`, `date`, `email`, `tel`, `url`, `select`, `password`, `file`, `relation` or `many_to_many`: see [field types](field-types.md) |
| `label` | Shown in forms, grid headers and errors |
| `--required` | A value is mandatory. Checked by validation; the column stays nullable, so a required field can be added to a table that already has records. |
| `--unique` | Values must be unique: a unique index, plus a readable error on save. Values of deleted records stay reserved. |
| `--settings` | The type's settings as a JSON object (default `{}`); missing keys take their default |

```bash
# Text, at most 80 characters, mandatory
symfony console metadata:field:create pet name text Name --required --settings='{"maxLength":80}'

# Long text
symfony console metadata:field:create pet notes text Notes --settings='{"multiline":true}'

# Decimal number with 2 decimals
symfony console metadata:field:create pet weight number Weight --settings='{"decimals":2}'

# Date and time
symfony console metadata:field:create visit starts_at date "Starts at" --settings='{"includeTime":true}'

# Single choice
symfony console metadata:field:create pet species select Species \
  --settings='{"options":[{"value":"dog","label":"Dog"},{"value":"cat","label":"Cat"}]}'

# Choice shown as buttons side by side
symfony console metadata:field:create account gender select Gender \
  --settings='{"options":[{"value":"m","label":"Male"},{"value":"f","label":"Female"}],"display":"radio"}'

# On/off switch, on for new records
symfony console metadata:field:create account active boolean Active --settings='{"default":true,"display":"switch"}'

# Password: hashed, with strength rules, asked twice in the form, with a strength meter and a show/hide eye
symfony console metadata:field:create account password password Password --required \
  --settings='{"minLength":8,"requireMixedCase":true,"requireDigit":true,"requireSymbol":true,"confirm":true,"strengthMeter":true,"revealToggle":true}'

# Text with a pattern
symfony console metadata:field:create account zipcode text "Postal code" \
  --settings='{"maxLength":5,"pattern":"\\d{5}","patternMessage":"A postal code has five digits."}'

# Year between bounds, link, phone
symfony console metadata:field:create education year number Year --settings='{"min":1950,"max":2100}'
symfony console metadata:field:create certification url url "Verification link"
symfony console metadata:field:create phone number tel Number

# Unique code
symfony console metadata:field:create pet chip_code text "Microchip" --unique --settings='{"maxLength":15}'

# Relation (many-to-one) to another object
symfony console metadata:field:create pet owner relation Owner \
  --settings='{"target":"contact","onDelete":"set_null","inverseName":"pets","inverseLabel":"Pets"}'

# Many-to-many link to another object
symfony console metadata:field:create contact tags many_to_many Tags \
  --settings='{"target":"tag","inverseName":"contacts"}'

# Many-to-many link through a junction object (see field-types.md)
symfony console metadata:field:create person tags many_to_many Tags \
  --settings='{"target":"tag","through":"person_tag","throughSource":"person","throughTarget":"tag"}'
```

What it changes in the table:

- a column of the type's SQL type (`varchar(n)`, `text`, `integer`, `numeric(18,d)`, `boolean`,
  `date`, `timestamp`, `uuid`);
- `--unique`: a unique index `uniq_<table>_<column>`;
- `relation`: an index `idx_<table>_<column>` and a foreign key `fk_<table>_<column>` to the target table;
- `many_to_many`: no column, but a link table `data_<id>.l_<object>__<field>` (`record_id`, `target_id`,
  `created_at`, `created_by`), with foreign keys to both tables; none with `through`: the links
  are the records of the junction object;
- a text field searched by the object (see `metadata:object:search`): a trigram index
  `trgm_<table>_<column>`.

Fails when the object does not exist, the name is invalid, reserved or already used, the type is
unknown, or the settings are invalid; every settings error is listed. A relation or a `many_to_many`
field also fails when the target object does not exist, or when the inverse name is already a field
or an inverse relation of the target; a `many_to_many` field also fails with `--unique`.

## `metadata:field:settings`

Change some settings of an existing field; the settings not given keep their value. `null`
clears a setting (back to its default).

```
metadata:field:settings <object> <field> <settings>
```

```bash
symfony console metadata:field:settings account password '{"strengthMeter":true,"revealToggle":true}'
symfony console metadata:field:settings phone prefix '{"options":[{"value":"+39","label":"+39 IT"},{"value":"+33","label":"+33 FR"}]}'
symfony console metadata:field:settings profile zipcode '{"pattern":null}'
```

Fails when a setting is invalid (every error is listed), when it shapes the column (see
[Changing settings](field-types.md#changing-settings)), or when an option to remove is still held
by records or named by a condition. No DDL.

## `metadata:field:rules`

Make an existing field required or unique, or no longer. See [Changing the
rules](field-types.md#changing-the-rules).

```
metadata:field:rules [--required|--no-required] [--unique|--no-unique] <object> <field>
```

| Argument / option | Description |
|---|---|
| `object`, `field` | The field |
| `--required`, `--no-required` | A record must have a value in it, or no longer |
| `--unique`, `--no-unique` | No two records share a value of it, or no longer |

A rule not given stays as it is; at least one is needed.

```bash
symfony console metadata:field:rules product code --required --unique
symfony console metadata:field:rules product code --no-unique
```

Fails when the records don't follow the rule yet, when the field can't have it, when a form
listing its fields doesn't ask for a field to be required, and when a portal's sign-in or an
active workflow needs the field to stay unique. `--unique` builds the unique index, `--no-unique`
drops it; required has no DDL.

## `metadata:field:condition`

Make a field apply only while another field of the object holds one of some values; without
`--when`, the field always applies again. See [Conditions](field-types.md#conditions).

```
metadata:field:condition [--when=FIELD] [--in=VALUES] <object> <field>
```

| Argument / option | Description |
|---|---|
| `object`, `field` | The field that gets the condition |
| `--when` | The deciding field: a `select` or a `boolean` of the same object |
| `--in` | Comma separated values of the deciding field: option values, or `true` / `false` |

```bash
symfony console metadata:field:condition qualification hours --when=kind --in=course
symfony console metadata:field:condition qualification credential --when=kind --in=certification,course
symfony console metadata:field:condition account reason --when=active --in=false
```

Fails when the deciding field cannot decide, holds none of the values, is the field itself, or
when the condition would chain. No DDL: the column stays.

## `metadata:field:restrict`

Restrict a field beyond its object's rights, or lift its restriction. See [Restricting a
field](access.md#restricting-a-field).

```
metadata:field:restrict <object> <field> <restriction>
```

| Argument | Description |
|---|---|
| `object`, `field` | The field |
| `restriction` | `write` (read by all, written with `field.<object>.<field>.write`), `read` (read and written with `field.<object>.<field>.read` and `.write`), or `none` |

```bash
symfony console metadata:field:restrict employee salary read
symfony console metadata:field:restrict order discount write
symfony console metadata:field:restrict employee salary none
```

Makes or removes the field's permissions; give them with `rbac:child:add` or on the roles page.
Fails for a system field, a computed field for writing, a required field without a default, and,
for reading, a field a label field reads. No DDL.

## `metadata:object:label`

Choose the field that names the records of an object wherever they are referenced: relation
fields, the autocomplete, the grid cells of a relation, the "related records" lists.

```
metadata:object:label <object> [<field>]
```

| Argument | Description |
|---|---|
| `object` | The object's machine name |
| `field` | The field to use. Omit it to go back to the default: the first text (or email) field. |

```bash
symfony console metadata:object:label contact full_name
symfony console metadata:object:label contact            # back to the default
```

A record whose label field is empty, or an object with no text field, is shown as `#` plus the
first 8 characters of its id. A password or a `many_to_many` field is refused.

## `metadata:object:search`

Choose how the search box of an object's grid works.

```
metadata:object:search [--handler=HANDLER] [--fields=FIELDS] <object>
```

| Argument / option | Description |
|---|---|
| `object` | The object's machine name |
| `--handler` | `free_text_multi_field` (default) or `phrase` |
| `--fields` | Comma separated fields to search. Default: every text-like field (text, multiline text, email, phone, link) and every `tags` field, which matches when one of its labels does. A `relation` or `many_to_many` field is searched on the labels of the records it points at, and only when listed here: it is never a default. A password or a file field is refused. |

The handlers:

- **`free_text_multi_field`**: every word must occur in at least one of the fields, in any order,
  case-insensitively. `John London` finds first name John and city London, and so does `London John`.
  A word matches inside a value too (`john` finds `Johnson`). Quotes keep a phrase together:
  `"new york" john`. At most 8 words are used.
- **`phrase`**: the whole term, in the order typed, must occur in one field. For codes and
  identifiers.

```bash
symfony console metadata:object:search contact --fields=first_name,last_name,city
symfony console metadata:object:search pet --handler=phrase --fields=chip_code
symfony console metadata:object:search contact                 # back to the defaults
symfony console metadata:object:search course --fields=title,tags,owner  # "php" finds the courses tagged PHP
```

Running it also re-synchronizes the table's trigram indexes: one GIN index per searched text
column, so that the search uses an index instead of scanning the table. Number and date fields can
be searched but get no index (PostgreSQL refuses their text cast in an index). A `relation` or
`many_to_many` field gets none either: its search looks up the target's labels (an `EXISTS` on
the target's table), indexed only if the target searches its own label field.

Fails when a field does not exist or the handler is unknown.

## `metadata:object:unique`

Make a set of fields unique together: no two live records may hold the same values in all of
them (a person in a team, once). See [Unique together](field-types.md#rules-common-to-every-type).

```
metadata:object:unique [--remove] <object> <fields>
```

| Argument / option | Description |
|---|---|
| `object` | The object's machine name |
| `fields` | Comma separated fields, at least two, in the order of the index |
| `--remove` | Remove the set (its fields in any order) instead of adding it |

```bash
symfony console metadata:object:unique membership person,team
symfony console metadata:object:unique membership team,person --remove
```

Adding a set builds a partial unique index `uniqc_<table>__<column>__<column>` (`WHERE deleted_at
IS NULL`); removing it drops the index. The index holds no data: it follows the set both ways, and
is built again under its new name when a field of the set or the object is renamed.

Fails when a field does not exist, is a password, a file or a `many_to_many` field, when the set
has fewer than two different fields or exists already (in any order), and while live records
already share the values ("3 records share their values with another one; change or delete them
first"). `metadata:list <object>` lists the sets.

## `metadata:view:save`

Create a view, or replace an existing one. A form view is HTML with a `{field}` token where each
field goes; a grid view is a YAML list of columns (see [Views](views.md) and
[Grid views](views.md#grid-views) for how to write them and the rules checked).

```
metadata:view:save [--kind=KIND] [--default] <object> <name> <file>
```

| Argument / option | Description |
|---|---|
| `object` | The object's machine name |
| `name` | The view's machine name |
| `file` | The file holding the HTML (form) or the YAML (grid), `-` for the standard input |
| `--kind` | Where the view is used: `form` (default), the record form; `grid`, the record grid |
| `--default` | Make it the default view of its kind (the first view of a kind always is) |

```bash
symfony console metadata:view:save contact main layouts/contact.html
echo '<div class="row">{city}</div>' | symfony console metadata:view:save contact compact - --default
echo 'columns: [last_name, first_name, city]' | symfony console metadata:view:save contact list - --kind=grid
```

A form view fails when a token names no field, a field is placed twice, a token is inside a tag,
or the name is invalid. A grid view reports every error of its definition at once.

## `metadata:view:delete`

```
metadata:view:delete [--kind=KIND] <object> <name>
```

Deleting the default view leaves the object without one: its form goes back to the plain layout,
its grid to a column per field, until another view is marked as default.

## `metadata:form:save`

Create a form, or replace the definition of an existing one (see
[Forms](forms.md) for the definition).

```
metadata:form:save <name> <file>
```

| Argument | Description |
|---|---|
| `name` | The form's machine name; the form opens at `/f/<name>/new` |
| `file` | The file holding the YAML definition, `-` for the standard input |

Fails with the list of every error of the definition: an unknown object or field, a `via` that is
not a relation pointing at the parent's object (the candidates are suggested), an unknown key...

## `metadata:form:delete`

```
metadata:form:delete <name>
```

Deletes the definition and the translations of its texts: the records the form wrote stay.

## `metadata:translation:set`

Set the text of a key in a language; without a text, remove it (see [Languages](i18n.md) for
the keys and the rules).

```
metadata:translation:set <locale> <key> [<text>]
```

| Argument | Description |
|---|---|
| `locale` | One of the enabled languages (`en`, `it`, `fr`, `es`, `de`) |
| `key` | The key: `object.<object>.plural`, `field.<object>.<field>`, `option.<object>.<field>.<value>`, `form.<form>`, `text.<name>`... |
| `text` | The text; omitted or empty: remove it |

```bash
symfony console metadata:translation:set it field.pet.name Nome
symfony console metadata:translation:set en text.sign_in "Sign in"      # create a text, for {t:sign_in}
symfony console metadata:translation:set it text.sign_in Accesso
symfony console metadata:translation:set it field.pet.name              # back to the English label
```

Fails for a key the metadata does not have, a key of the metadata in the default language (its
label is the text: rename the label instead), a language not enabled, a text translated before
it is defined, or a text still placed by a `{t:name}` token when it is removed.

## `metadata:translation:list`

```
metadata:translation:list [--missing] [<locale>]
```

Every key of the metadata, then the texts, with the default-language text and, for another
language, its translation. `--missing` keeps the keys not translated yet. Without a language: the
default one.

## `metadata:rename`

Give an object, or one of its fields, a new machine name. Its table or column is renamed (the
records stay), and so is everything named after it: relations, conditions, cascades, views,
forms, translations, permissions. See [Renaming](lifecycle.md#renaming).

```
metadata:rename [--field=FIELD] <object> <new-name>
```

```bash
symfony console metadata:rename profile person
symfony console metadata:rename person town --field=city
```

The definitions written by hand that were rewritten are listed after the success message: a YAML
one (grid view, form) loses its comments.

## `metadata:archive`

Take an object, or a field with `--field`, out of the application; its table or column and its
data stay. Refused, with every use listed, while the metadata still uses it. `--restore` brings it
back. See [Archiving](lifecycle.md#archiving).

```
metadata:archive [--field=FIELD] [--restore] <object>
```

```bash
symfony console metadata:archive pet --field=chip_code
symfony console metadata:archive pet --field=chip_code --restore
```

## `metadata:purge`

Delete an archived object, or an archived field with `--field`, for good: its table or column and
every record or value, its translations (and, for an object, its permissions). It cannot be undone,
so the command asks to type the name back (`pet`, or `pet.chip_code`); without a terminal it needs
`--force`. See [Purging](lifecycle.md#purging).

```
metadata:purge [--field=FIELD] [--force] <object>
```

## `metadata:table:list`

List the tables of the workspace's data schema that no object owns: loaded into the database by
hand, a dump or a script (see [Tables loaded into the database](database-tables.md)). Read only.

```
metadata:table:list [--table=TABLE]
```

| Option | Description |
|---|---|
| `--table` | Show one table in detail: kind, estimated rows, primary key, the object name and key it would take, its columns, unique constraints and foreign keys, and why it cannot become an object |

```bash
symfony console metadata:table:list
symfony console metadata:table:list --table=project
```

```
 ------------------ --------- ----------------- ------------------ --------- ------------------------
  Table              Columns   Rows (estimate)   Object name        Key       Can become an object
 ------------------ --------- ----------------- ------------------ --------- ------------------------
  loose              1         ?                 loose              -         no (--table tells why)
  project            2         120               project            integer   yes
 ------------------ --------- ----------------- ------------------ --------- ------------------------
```

With `--table`, fails when the data schema has no such table, or an object owns it.

## `metadata:table:adopt`

Make a table of the data schema that no object owns an object: the metadata built from the table,
the table brought to an object's shape, its records and keys kept, in one transaction (see
[Adopting a table](database-tables.md#adopting-a-table)). Each column becomes the field proposed
for it: to choose them, adopt it from the admin.

```
metadata:table:adopt [--name=NAME] [--singular=SINGULAR] [--plural=PLURAL] [--dry-run] <tables>...
```

| Argument / option | Description |
|---|---|
| `tables` | The tables, in the data schema. Adopted together, in one transaction: a foreign key between two of them becomes a relation |
| `--name` | The object's machine name, for one table (default: the one proposed from the table's name) |
| `--singular`, `--plural` | Its labels, for one table (default: from its name) |
| `--dry-run` | Do it all, then undo it: show the SQL, change nothing |

```bash
symfony console metadata:table:adopt project --dry-run
symfony console metadata:table:adopt project --name=plan --singular=Plan --plural=Plans
symfony console metadata:table:adopt project project_task project_task_item
```

Shows the fields proposed and the SQL run. Fails, changing nothing, when the table cannot be
adopted, with the reasons (no primary key, a name taken, a value a field's column cannot hold...).

## `metadata:list`

List the objects, or the fields of one object, as the application sees them (from the metadata
cache), followed by what is archived.

```
metadata:list [<object>]
```

```bash
symfony console metadata:list
symfony console metadata:list pet
```

```
 ------ --------- ------- --------
  Name   Label     Table   Fields
 ------ --------- ------- --------
  pet    Animali   c_pet   3
 ------ --------- ------- --------
```

With an object, every field with its type, label, required and unique flags and resolved settings
(defaults included), then the sets of fields unique together.

## `metadata:package:export`

Write objects, with their fields and views, forms, workflows, roles, dashboards, blocks, sections of the
navigation and their translations as a package: a directory of YAML documents (see [Packages](packages.md)).

```
metadata:package:export <name> <release> <directory> [--object=OBJECT]... [--form=FORM]... [--label=LABEL] [--description=DESCRIPTION] [--license=LICENSE] [--seed=SEED]... [--sample=OBJECT]... [--workflow=WORKFLOW]... [--role=ROLE]... [--section=SECTION]... [--dashboard=DASHBOARD]... [--block=BLOCK]...
```

| Argument or option | Meaning |
|---|---|
| `name` | The package's name, `vendor/name` (`acme/shop`) |
| `release` | Its version, `major.minor.patch` (`1.0.0`) |
| `directory` | A new or empty directory to write it into |
| `--object` | An object to export, with its fields and views (repeatable) |
| `--form` | A form to export; its objects must be exported too, or belong to another installed package (repeatable) |
| `--label`, `--description` | The title (default: from the name) and a line about the package |
| `--license` | An SPDX identifier, such as `MIT` (default `proprietary`) |
| `--seed` | Export the records of an object as a seed: `object`, or `object:key` to name its key field (default: its first unique field). Repeatable |
| `--sample` | Export the records of an object as [sample records](packages.md#sample-records), loaded only if asked for; its files are left out. Repeatable |
| `--workflow` | A workflow to export, by name, as its draft reads (else its active version); installed as a draft (see [Packages](packages.md#workflows)). Repeatable |
| `--role` | A role to export, by name: every right it gives must be on an exported item or one of another installed package; installed assigned to no one (see [Packages](packages.md#roles)). Repeatable |
| `--section` | A section of the home page to export, by name: everything it lists must be exported or of another installed package; the hidden objects among those exported go along (see [Packages](packages.md#navigation)). Repeatable |
| `--dashboard` | A dashboard to export, by name: every object it shows and every role that sees it must be exported or of another installed package (see [Packages](packages.md#dashboards)). Repeatable |
| `--block` | A block of the workspace to export, by name: everything it opens and everyone who sees it must be exported or of another installed package (see [Packages](packages.md#blocks)). Repeatable |

```bash
symfony console metadata:package:export acme/shop 1.0.0 packages/shop --object=category --object=product --form=catalogue --license=MIT
```

Records in `core.package_item` the id each item received, so that the next export of the same
package gives it the same id, renamed or not. An item pointing at an object of another
installed package makes the export require it, noted after the listing (`It requires
fedale/geo-italy ^1.0.`; see [Packages](packages.md#exporting-a-package-that-requires-others)).
Fails when an exported item points at an object that is neither exported nor another installed
package's, or at a field added here to such an object; when a form writes such an object; when
an exported object belongs to another installed package; when a seed points at a record the
required package doesn't seed; or when the name or the version is invalid.

## `metadata:package:validate`

Check a package's structure without touching the data: the schemas, the settings of every
field type, ids, names and references, those to the packages it requires checked against them
as installed (see [Packages](packages.md#validating-a-package)).

```
metadata:package:validate <directory>
```

Lists every problem with its file and where in it, and fails when there is one. Changes nothing.

## `metadata:package:install`

Install a package, from a directory or downloaded from an index, in one transaction (see
[Packages](packages.md#installing-a-package)). Named from an index, it comes with the
packages it requires that are missing, installed first in the same transaction; from a
directory, they must be installed already (see
[Packages requiring packages](packages.md#packages-requiring-packages)).

```
metadata:package:install <package> [--dry-run] [--with-samples] [--repo=NAME]
```

| Argument or option | Meaning |
|---|---|
| `package` | The directory of the package, or its name in an index: `acme/shop` (its newest version) or `acme/shop@1.0.0` |
| `--dry-run` | Go through the whole install, then roll it back: nothing is changed |
| `--with-samples` | Load the package's [sample records](packages.md#sample-records) too: examples to try it with. Without it, the command says how many it has |
| `--repo` | The index to download it from, when several offer it |

```bash
symfony console metadata:package:install packages/shop --dry-run
symfony console metadata:package:install packages/shop
```

Prints what it created (objects, fields, views, forms, translations), and the languages it left
out. Writes the objects, fields, views, forms and translations through the metadata API (tables,
columns, indexes and permissions included), then `core.package_installation` and
`core.package_item`. Fails, changing nothing, when the package is invalid, already installed,
requires a package that is missing (from a directory) or installed in a version it doesn't
allow, or names an object or a form this instance already has; or when the app refuses one of
its items.

## `metadata:package:upgrade`

Upgrade an installed package to a new version, from a directory or downloaded from an index
(see [Packages](packages.md#upgrading-a-package)).

```
metadata:package:upgrade <package> [--strategy=keep|overwrite] [--dry-run] [--repo=NAME]
```

| Argument or option | Meaning |
|---|---|
| `package` | The directory of the new version, or its name: `acme/shop` (the newest version, looked for first in the index it was installed from) or `acme/shop@2.0.0` |
| `--repo` | The index to download it from, instead |
| `--strategy` | For an item both the new version and this instance changed: `keep` this instance's version, or `overwrite` it with the new one. Without it, such conflicts stop the upgrade |
| `--dry-run` | Go through the whole upgrade, then roll it back: nothing is changed |

Lists the changes applied (`objects/product.yaml: change field acme.product.sku`,
`seeds/product.yaml: update record OSL-01`, `package.yaml: migration 2.0.0: copy_values ...`),
then the conflicts kept. Renames objects and fields, creates the new ones, changes labels, settings,
conditions, search, record labels and unique sets, saves views and forms, sets translations,
runs the migration steps, writes the records of new and `managed` seeds and deletes the ones
removed, deletes the views and forms the new version removed and archives its removed fields and
objects; then records the new version in `core.package_installation`. Fails, changing nothing,
when the package is not installed, the version not newer or its number does not fit the
changes, on a conflict without `--strategy`, on a change the app cannot make to an existing item (a field's type, required or
unique, an object's icon), when a package it requires is missing or installed in a version the
new one doesn't allow, when the new version would break an installed package requiring it (a
version past its constraint, an item it references removed), or when the app refuses a step
(see [Packages requiring packages](packages.md#packages-requiring-packages)).

## `metadata:package:uninstall`

Uninstall a package from the workspace: everything it created and every record of its objects, for good
(see [Packages](packages.md#uninstalling-a-package)).

```
metadata:package:uninstall <package> [--dry-run] [--confirm=NAME]
```

| Argument or option | Meaning |
|---|---|
| `package` | The package's name: `acme/shop` |
| `--dry-run` | Show what would be deleted and what prevents it: nothing is changed |
| `--confirm` | The name again, to confirm without a terminal |

Shows each object with its records, those added or changed here among them, and the fields added here; the
forms, workflows, dashboards, blocks, sections and roles that go; the roles that stay; then asks to type the name.
Back the database up first. Fails, changing nothing, when the package is not installed, the name typed is
another, or something that stays needs what would go: every reason is listed.

## `metadata:package:samples:load`

Load the [sample records](packages.md#loading-them-later-and-removing-them) of a package installed without them.

```
metadata:package:samples:load <package>
```

`package` is its name, `acme/shop`. Writes all of them or none. Fails, changing nothing, when the
package is not installed or has none, when samples loaded before are still here, or when one does not fit: the reason is listed.

## `metadata:package:samples:remove`

Remove the [sample records](packages.md#loading-them-later-and-removing-them) of a package.

```
metadata:package:samples:remove <package> [--all] [--dry-run] [--confirm=NAME]
```

| Argument or option | Meaning |
|---|---|
| `package` | The package's name: `acme/shop` |
| `--all` | Those changed here too. The delete rules of the relations apply: records of yours may be deleted with them. Asks to type the name |
| `--dry-run` | Show what would go and what stays: nothing is changed |
| `--confirm` | The name again, to confirm `--all` without a terminal |

Shows, for each object, the samples that go, those that stay and why, the other records deleted and those losing a
reference. Without `--all` no other record is touched, and nothing is asked. Fails, changing nothing, when the package
is not installed, has no samples loaded, or a role's condition forbids a delete.

## `metadata:package:pack`

Check a package and pack it into a `.tar.gz` archive; with `--index`, list it in an index file
(see [Packages](packages.md#publishing-and-downloading)).

```
metadata:package:pack <directory> <archive> [--index=FILE] [--url=URL]
```

| Argument or option | Meaning |
|---|---|
| `directory` | The directory of the package |
| `archive` | The archive to write, e.g. `acme-shop-1.0.0.tar.gz` |
| `--index` | An `index.json` to add this version to (created if missing; the same version is replaced) |
| `--url` | Where the archive will be served; default: its file name, next to the index |
| `--sign` | A file holding the secret key (`metadata:package:keygen`) to sign the entry with; needs `--index` |

Prints the archive's sha256. Refuses an invalid package, with every problem.

## `metadata:package:keygen`

```
metadata:package:keygen <file>
```

Makes an Ed25519 key pair: writes the secret key to the file (readable by its owner only; an
existing file is never overwritten) and prints the public key, for `repo add --key`.

## `metadata:package:yank`

```
metadata:package:yank <index> <name> <version> [--sign=FILE] [--undo]
```

Marks a version of an index file yanked: new installs and upgrades skip it, naming it still
installs it. `--undo` lists it again. A signed entry needs the secret key (`--sign`): the
signature covers the flag.

## `metadata:package:publish`

```
metadata:package:publish <directory> [--catalog=../metadata-driven-packages] [--dry-run]
```

Checks a package directory against a checkout of the package catalog as the catalog's pull
request check would (the format, a registered vendor, a package not removed, a version higher
than the published ones whose number fits its changes, 20 MB at most, no links, the packages
it requires published there in a fitting version not yanked and no cycle of them), then copies it
to `packages/<vendor>/<name>/<version>/` there and prints the git commands to propose it.
`--dry-run` checks only. Pull the checkout first: it is compared as it is. See
[Packages](packages.md#publishing-to-the-catalog).

## `metadata:package:repo`

```
metadata:package:repo [list]
metadata:package:repo add <name> <url> --key=<public key>
metadata:package:repo add <name> <url> --unsigned
metadata:package:repo remove <name>
```

Lists the indexes packages are downloaded from, and whether they are signed (the package
catalog first, when `PACKAGE_CATALOG_URL` and `PACKAGE_CATALOG_KEY` are set); adds one; or
removes one. Adding reads its `index.json` first, which must be valid and served over https;
with `--key`, every entry must be signed with it. Without a key, `--unsigned` is required: the
index's checksums are then all that is checked. Stored in `core.package_source`.

## `metadata:package:search`

```
metadata:package:search [term]
```

Lists the newest version of every package whose name holds the term, in every index, with its
index and the version installed here ("upgrade available" when it is older). What a package is for
and holds is in the admin, in its **Details** ([Admin](admin.md#packages--adminpackages)).

## `metadata:package:list`

List the installed packages: name, version, the packages each requires (with their
constraints), date, and where each was installed from.

```
metadata:package:list
```

## `record:import`

Import the rows of a CSV file into an object, all or nothing: every row goes through the same
rules as the form (required, unique, types, patterns, conditions); when one row is refused,
nothing is written, and every refused row is listed with its line. The page of the records has a
wizard doing the same without the console, without file fields: up to 5,000 rows at once, up to
1,000,000 in the background, in batches (see [Importing records](import.md)). The command runs in
one transaction, whatever the size of the file.

```
record:import <object> <file> [--key=FIELD] [--match=FIELD:TARGET_FIELD]... [--dry-run]
```

| Argument or option | Meaning |
|---|---|
| `object` | The object the records belong to |
| `file` | The CSV file: a header of field names, then one record per line (comma-separated, quotes doubled inside quotes, UTF-8) |
| `--key` | A unique field: a row whose value a record already holds updates that record; the others create one. Without it, every row creates a record |
| `--match` | `field:targetField`: the cells of a relation or many-to-many field hold values of `targetField`, a unique field of the target, instead of record ids (repeatable) |
| `--dry-run` | Go through the whole import, then roll it back: nothing is changed |

```bash
symfony console record:import region regions.csv --key=code
symfony console record:import province provinces.csv --key=code --match=region:code
```

- An empty cell is no value: a new record takes the field's default, an existing one is
  cleared.
- Several values in one cell (a many-to-many field, a list of files) are separated by `|`.
- A file cell holds a path relative to the CSV file's directory; a path leaving it is refused.
  Files are checked and stored as uploads are; a dry run stores them before rolling back,
  leaving them to `metadata:files:gc`.
- Refused before anything is written: a column naming no field, a row without its key, two rows
  with the same key, a `--key` or `--match` naming no unique field.

## `record:history`

Print the [history](history.md) of a record, newest first: when, the action, who, through what,
and each field changed from what to what. No one is signed in on the console: every field is
shown, a password as "changed" only. A record deleted has its history too. For the command's
workspace.

```
record:history <object> <id> [--limit=LIMIT]
```

| Option | Meaning |
|---|---|
| `--limit` | How many lines, the newest (50 by default) |

```
$ php bin/console record:history employee 0193f1d6-...
 --------------------- -------- ------------------- ---------- -------------------------------
  When                  Action   Who                 Through    Changes
 --------------------- -------- ------------------- ---------- -------------------------------
  2026-12-05 10:12:03   update   ada@example.com     form       Name: Ada -> Ada Lovelace
  2026-12-05 09:58:41   create   no one              import     Name: Ada
```

## `api:key:create`, `api:key:list`, `api:key:revoke`

Make, list and revoke the [API keys](api.md) of the command's workspace.

```
api:key:create <name> <role> [--expires=DAYS]
api:key:list
api:key:revoke <id>
```

`api:key:create` prints the token once: copy it then. The key acts as the role you give, any role
of the workspace. No one made it, so it isn't checked against anyone's rights: it works as long
as the role exists and the key is neither expired nor revoked. Making and revoking a key are
recorded in the [system admins' log](#the-commands-that-change-the-system-are-logged).

| Option | Meaning |
|---|---|
| `--expires` | Days until the key expires, 1 to 3650; never without it |

```
$ php bin/console api:key:create "Nightly export" ROLE_EXPORT --expires=365 --workspace=acme
 [OK] The key "Nightly export" (0193f1d6-...) acts as ROLE_EXPORT, until 2027-12-05 10:12.
Its token, shown this once:
md_3f9a0c12b4e7_Vb2...
```

`api:key:list` shows each key's id, name, role, start of the key, maker, expiry, last use and
status; the members' personal tokens too, with their owner and access in place of a role (made on
the account page only). `api:key:revoke` takes the id it shows.

## `portal:object:enable`, `portal:object:disable`, `portal:identity:invite`, `portal:identity:list`, `portal:identity:deactivate`

The [portal](portal.md) of the command's workspace: its portal objects, and the identities their
records sign in with.

```
portal:object:enable <object> <email-field> [--login-field=FIELD ...]
portal:object:disable <object>
portal:identity:invite <object> <record> [--password]
portal:identity:list [--object=OBJECT]
portal:identity:deactivate <object> <email> [--activate]
```

- `portal:object:enable` makes the object a portal object, its identities taking their address from
  `<email-field>` (one of its fields of the `email` type), or changes that field and its
  [login fields](portal.md#login-fields). Its portal is then `/portal/<object>/login`.
  `portal:object:disable` is refused while any of its records has access.
- `portal:identity:invite` gives the record access and mails it an invitation; run again on an
  identity still invited, it sends the invitation again. With `--password`, it asks for a
  password instead (hidden, never an argument: it would stay in the shell's history), mails
  nothing, and the person changes it at their first sign-in.
- `portal:identity:list` shows the portal objects and their email fields, then each identity: its
  email, status, object, record, whether its address is verified, its last sign-in.
- `portal:identity:deactivate` stops the identity of `<object>` with that email signing in;
  `--activate` lets it again. An email is unique per portal object, not across them.

| Option | Meaning |
|---|---|
| `--login-field` | `portal:object:enable`: a field its people sign in with, repeatable; none: the email field |
| `--password` | `portal:identity:invite`: give a password instead of an invitation |
| `--object` | `portal:identity:list`: only the identities of this object |
| `--activate` | `portal:identity:deactivate`: activate it again instead |

```
$ php bin/console portal:object:enable customer email --workspace=acme
 [OK] The records of "customer" may sign in to their portal, /portal/customer/login, with their email.
$ php bin/console portal:identity:invite customer 0193f1d6-7c2a-7b8e-9f10-2a3b4c5d6e7f --workspace=acme
 [OK] An invitation to choose a password is on its way to mario.rossi@example.com.
```

## `metadata:files:gc`

Delete the stored files that nothing references any more, with their bytes and thumbnails. A
file is referenced while a [`file`](field-types.md#file) field of a record holds it, one file or
in a list: records in the bin and archived fields count, since both can come back. Replacing,
removing or unlinking a file, or purging a field or an object, leaves its file to this command;
so does an upload whose record could not be saved.

```
metadata:files:gc [--dry-run] [--older-than=DURATION]
```

| Option | Meaning |
|---|---|
| `--dry-run` | List what would be deleted, delete nothing |
| `--older-than` | Keep the files stored more recently than this, such as `30m`, `24h` (default) or `7d`. A file is stored before its record is saved: the grace period keeps the uploads in progress |

```bash
symfony console metadata:files:gc --dry-run
symfony console metadata:files:gc --older-than=7d
```

The deleted files are listed (id, name, size, date stored), then a summary: the files, the
stored contents freed with their size, and the thumbnails. The same bytes uploaded twice are
two files and one stored content: the bytes go with the last file using them. Bytes left
without a file (a write rolled back after its upload) are deleted as well; anything else in the
storage is left alone.

Run it on a schedule, for example every night from cron:

```
30 3 * * * cd /srv/app && php bin/console metadata:files:gc --no-interaction
```

## `workflow:secrets:key`

Print a new key for the workflows' [secrets](workflows.md#http-requests), 32 random bytes in
base64, kept nowhere: set it as `WORKFLOW_SECRETS_KEY`, in `.env.local` or in the vault
(`secrets:set WORKFLOW_SECRETS_KEY`). Without it, no secret is written nor read. Changing it leaves
the secrets written with the old one unreadable: write them again.

```
workflow:secrets:key
```

## `workflow:run`

Run a [manual workflow](workflows.md#manual-workflows) of the command's workspace, by its name or
its id, as **no one**: its permission (`workflow.<id>.run`) is not checked, and its steps that
write need an `act_as`, as for any event no one is behind. All or nothing, like a run from a
record's page; the run is stored with the others.

```
workflow:run [--record=ID]... [--input=NAME=VALUE]... <workflow>
```

| Option | Meaning |
|---|---|
| `--record` | The id of the record it runs on, of the trigger's object; without it, `$trigger.record` is null. Repeatable for a workflow with a `selection`: a run per record (`each`), one run on them all (`all`) |
| `--input` | An answer of its form, `name=value`, repeatable; checked as on the page (`--input due_on=2026-12-31`, `--input urgent=true`) |

It exits with 1 when the run fails or may not start (no such workflow, an answer that will not
do, a `--record` that is no id: each listed), 2 when an `--input` is not `name=value`. A run
stopped at a `wait` did not fail: the command says until when it waits, and the worker goes on
with it.

## `workflow:runs:gc`

Delete the runs of the [workflows](workflows.md) older than `app.workflow.runs_keep_days` (30 by
default), with their steps: they hold the data of the records they ran on. For the command's
workspace.

```
workflow:runs:gc [--days=DAYS]
```

| Option | Meaning |
|---|---|
| `--days` | Keep the runs of the last days instead, one at least |

Run it on a schedule, for every workspace:

```
45 3 * * * cd /srv/app && php bin/console workspace:run --all -- workflow:runs:gc --no-interaction
```


## `notifications:gc`

Delete the [notifications](notifications.md) older than `app.notification.keep_days` (90 by
default), read or not. For the command's workspace.

```
notifications:gc [--days=DAYS]
```

| Option | Meaning |
|---|---|
| `--days` | Keep the notifications of the last days instead, one at least |

Run it on a schedule, for every workspace:

```
50 3 * * * cd /srv/app && php bin/console workspace:run --all -- notifications:gc --no-interaction
```

## `oauth:gc`

Delete the expired authorization codes, access and refresh tokens of the
[applications](api.md#applications-oauth-2--adminapi-apps), and the applications that came by
themselves (registered themselves, or known by the address of their metadata) unused for
`app.oauth.unused_client_days` (30 by default) and holding no token. The applications an admin
registered stay until revoked, and the revoked ones stay for good (deleted, one known by its
metadata would be known again). For the command's workspace.

```
oauth:gc
```

Run it on a schedule, for every workspace:

```
55 3 * * * cd /srv/app && php bin/console workspace:run --all -- oauth:gc --no-interaction
```

## `oidc:key:generate`

Generate an RSA private key for signing the ID tokens of [OpenID Connect](api.md#openid-connect),
in PEM: written to the file named, readable by its owner only (an existing file is never
overwritten), or printed. `--bits` sets its size, 3072 by default, 2048 at least. Then set it in
`OIDC_SIGNING_KEY`, or publish it first when rotating (see
[Deploying](deployment.md#openid-connect)).

```
oidc:key:generate var/oidc/signing_key.pem
```

## `portal:gc`

Delete the [portal sign-ups](portal.md#signing-up--portalobjectregister) whose confirmation link
expired (a day after the sign-up), never confirmed: the form's data they held. Nothing else was made for them. For the command's workspace.

```
portal:gc
```

Run it on a schedule, for every workspace:

```
57 3 * * * cd /srv/app && php bin/console workspace:run --all -- portal:gc --no-interaction
```

## `record-activity:gc`

Delete the lines of the records' activity older than `app.record_activity.keep_days` (365 by
default): the [history](history.md) of the records. For the command's workspace.

```
record-activity:gc [--days=DAYS]
```

| Option | Meaning |
|---|---|
| `--days` | Keep the lines of the last days instead, one at least |

Run it on a schedule, for every workspace:

```
52 3 * * * cd /srv/app && php bin/console workspace:run --all -- record-activity:gc --no-interaction
```

## `system-log:gc`

Delete the lines of the [system admins' log](workspaces.md#the-system-console) older than
`app.system_log.keep_days` (365 by default) from the database. The rotated files of
`var/log/system_admin.log` keep their own count. The log is the system's: run it once, not per
workspace.

```
system-log:gc [--days=DAYS]
```

| Option | Meaning |
|---|---|
| `--days` | Keep the lines of the last days instead, one at least |

Run it on a schedule:

```
55 3 * * * cd /srv/app && php bin/console system-log:gc --no-interaction
```

## `user:deactivate`, `user:activate`

Deactivate an account everywhere, as the system console does from a workspace's members (see
[Deactivating an account](access.md#deactivating-an-account)): it signs in to no workspace and not
to the console, and its sessions end. Nothing of it is deleted; `user:activate` brings it back as it
was. Refused for the only system admin who can sign in.

```
user:deactivate <email>
user:activate <email>
```

## `user:delete`

Delete an account for good, as its owner can from the account page (see [Deleting your
account](access.md#deleting-your-account)), without its password. Refused for the only super admin of
a workspace and the only system admin. An email tells the address.

```
user:delete <email> [--force]
```

| Option | Meaning |
|---|---|
| `--force` | Delete it; without, the command only says what it would delete |

## `user:password`

Give an account a new password: for someone who forgot theirs and can't use
[Forgot your password?](access.md#a-forgotten-password--passwordforgot), such as the only
administrator of an installation that sends no email. Once you know it is its owner asking.

```
user:password <email> [--password=…] [--must-change]
```

| Option | Meaning |
|---|---|
| `--password` | The password, 12 characters at least. Without, it is asked, hidden: prefer it, an option ends up in the shell history |
| `--must-change` | It must be changed at the next sign-in: for someone else's account |

As after a reset by email, every session of the account ends, its [passkeys](access.md#passkeys) and
the access it gave to other applications go, and a link to choose a password still pending stops
working. Two-factor authentication stays on ([`user:2fa:disable`](#user2fadisable)), and a
deactivated account stays deactivated.

## `user:2fa:disable`

Turn an account's [two-factor authentication](access.md#two-factor-authentication) off without its
password: for an account that lost its phone and its backup codes, once you know it is its owner
asking. Its password alone then signs in (its [passkeys](access.md#passkeys) are left as they
are), and it can turn 2FA on again from its account page.

```
user:2fa:disable <email>
```

## `user:2fa:key`

Print a new key for `SECURITY_TOTP_KEY`, which encrypts the keys of
[two-factor authentication](access.md#two-factor-authentication) and signs its trusted devices'
cookies. Set it once, in `.env.local` or the vault, and keep it: another key makes every account's
2FA unreadable.

```
user:2fa:key
```

## `session:gc`

Delete the expired PHP sessions kept in the database, with `SESSION_DSN=postgres` (see
[Getting started](getting-started.md#sessions)). Kept in files or in Redis, they are not its: it
says so, and deletes nothing.

```
session:gc
```

Run it on a schedule, with the sessions in the database:

```
50 * * * * cd /srv/app && php bin/console session:gc --no-interaction
```

## `user:sessions:gc`

Delete the [sessions](access.md#sessions) revoked or past their lifetime more than
`app.session.keep_days` ago (30 by default), and the "keep me signed in" tokens whose cookies have
expired. For every workspace at once: the sessions are global, like the accounts. With the
sessions in Redis (`SECURITY_SESSION_REGISTRY`) they expire on their own too; the command still
deletes the tokens, and clears what Redis has not yet.

```
user:sessions:gc [--days=DAYS]
```

| Option | Meaning |
|---|---|
| `--days` | Keep the sessions ended in the last days instead, one at least |

Run it on a schedule:

```
55 3 * * * cd /srv/app && php bin/console user:sessions:gc --no-interaction
```

## `preferences:show`, `preferences:set`

```
preferences:show
preferences:set [--system] <preference> <value>
```

The theme (`theme`: `light`, `dark`), the language (`locale`: an enabled locale) and the formats
(`timezone`: an IANA zone; `date_format`, `time_format`, `number_format`, `week_start`: see
[the settings](settings.md#the-settings)) of the command's workspace (`--workspace`, else the default one), or with `--system` of the system: the
default of every workspace that chooses none, and of the console (see [Settings](settings.md)).
`auto` chooses the device's theme or the browser's language, even where the system chose one;
`inherit` clears the workspace's value (the system's then applies). At the system's level `auto`
and `inherit` both clear the value.

`preferences:show` lists, for each preference, the workspace's value, the system's, and what a
member who chooses nothing gets, with the level it comes from.

```bash
symfony console preferences:set theme dark --workspace=acme
symfony console preferences:set locale it --system
symfony console preferences:show --workspace=acme
```

Writes one row of `core.setting_scoped` (namespace `app.preferences`), or removes it.

## `branding:set`, `branding:clear`

```
branding:set <part> <value>
branding:clear <part>
```

The branding of the command's workspace (`--workspace`, else the default one; see
[Branding](settings.md#branding)). `part` is `style` (`standard`, `corporate`, `editorial`,
`soft`, `studio`, `ledger`), `color` (a colour, `#6644ff`), `note` (its Markdown),
or a file, `logo`, `foreground`, `background` or `favicon`, whose `value` is the path of the file:
checked and stored as from the settings page (an SVG sanitized, a picture resized to WebP). The
[layout](settings.md#layout) too: `layout_width` (`narrow`, `standard`, `wide`, `full`) and
`header_height` (`compact`, `standard`, `tall`), and `search_threshold` (a number, 0 to 1000: from
how many objects or forms the Records pages show a search box). A refused value or file stops the
command; nothing is saved then. `branding:clear` removes the part, and the file it held (for the
layout and the style, the standard value comes back; for `search_threshold`, 20).

```bash
symfony console branding:set style corporate --workspace=acme
symfony console branding:set color '#6644ff' --workspace=acme
symfony console branding:set favicon public/acme.ico --workspace=acme
symfony console branding:clear note --workspace=acme
symfony console branding:set layout_width full --workspace=acme
symfony console branding:set search_threshold 10 --workspace=acme
```

## `blocks:reset`

```
blocks:reset
```

Puts the [blocks](admin.md#blocks--adminblocks) of the command's workspace (`--workspace`, else the default
one) back where the application places them, on every page: the way out of a layout that left no link to
the admin. What the workspace chose is lost.

## `setting:list`, `setting:set`, `setting:delete`

```
setting:list [--scoped] [--tenant=<id>] [--namespace=<namespace>]
setting:set [--type=string|int|float|bool|json] [--tenant=<id>] [--inactive] <key> <value>
setting:delete [--tenant=<id>] <key>
setting:scoped:set [--scope=global|<level>:<id>] [--tenant=<id>] <namespace> <key> <value>
setting:scoped:delete [--scope=…] [--tenant=<id>] <namespace> <key>
```

Every setting `fedale/setting-bundle` stores (see [Every stored setting](settings.md#every-stored-setting)):
the free keys of `core.setting`, and with `--scoped` (or the `setting:scoped:*` commands) the
scoped ones of `core.setting_scoped`. A setting belongs to a tenant: `--tenant=0` is the system's,
a workspace's number its own; without `--tenant`, the command's workspace (`--workspace`, else the
default one). `setting:list` lists every tenant unless `--tenant` names one.

`setting:set` reads the value as its type (`25`, `true`, `{"users": 25}`); `--inactive` keeps it
unread. `setting:scoped:set` sets a declared setting, checked like any (its type, its choices, its
rules, its scopes). `setting:scoped:delete` removes one even when its setting is no longer
declared. The branding's (`app.branding`) are not changed here: see `branding:set`.

```bash
symfony console setting:set limits.users 25 --type=int --tenant=0
symfony console setting:scoped:set app.preferences theme dark --workspace=acme
symfony console setting:list --scoped --tenant=0
```

## `system:version`

Print the application's version and, in an image built by `make stack-up`, its commit
(see [Versions and releases](releasing.md)).

```
system:version [--short]
```

`--short` prints the number alone.

## `mail:test`

Send a test email, to check the email setup (`MAILER_DSN`, `MAILER_FROM`; see
[Getting started](getting-started.md#email)). It is queued like every email, so it leaves when
the worker takes it (`messenger:consume async`).

```
mail:test <to> [--locale=LOCALE]
```

| Argument, option | Meaning |
|---|---|
| `to` | The address to send it to |
| `--locale` | Its language, one of the enabled ones (`en`, `it`, `fr`, `es`, `de`); the application's by default |

It comes from the command's workspace, under its name. In development, Mailpit shows it on
`http://localhost:8025`.

## Workspaces

The `workspace:*` commands manage the installation's [workspaces](architecture.md#workspaces). They run as
the system: the workspace they work on is their first argument, not `--workspace`.

### `workspace:create`

```
workspace:create [--name=…] [--admin-email=…] [--admin-password=…] [--package=…] [--plan=…] <slug>
```

Creates a workspace ready to use, at `http://<slug>.<WORKSPACE_BASE_HOST>`:

1. its row of `core.workspace` and its schema, `data_<id>`, for its records and its roles, named
   after its id (the last 12 digits) rather than its slug;
2. its permissions and super admin role (`access:sync`);
3. with `--admin-email`, its first admin: an existing user becomes a member, a new one is created
   (the password is asked, hidden, without `--admin-password`), and gets the super admin role
   there;
4. with `--package`, a package installed (`metadata:package:install`).

With `--plan`, it is on that plan (see [Plans](workspaces.md#plans)), else on the default one; a
plan not configured is refused before anything is created.

```bash
symfony console workspace:create acme --name="Acme Corp" --admin-email=anna@example.com --package=fedale/registration
```

The slug is lower case letters, digits and dashes, 63 at most. Steps 2 to 4 are the commands
that do them for any workspace: when one fails, the workspace exists, and the command names the step
to run again with `--workspace=acme`.

### `workspace:list`

Every workspace: slug, name, status, plan (`(default)` for none of its own), members, objects,
schema.

### `workspace:plan`

```
workspace:plan <slug> [<plan>]
```

Puts the workspace on a plan of `config/packages/plans.yaml` (see [Plans](workspaces.md#plans)).
Without one, shows its plan and what it allows.

### `workspace:domain:set`, `verify`, `remove`, `check`

```
workspace:domain:set <slug> <domain>
workspace:domain:verify <slug>
workspace:domain:remove <slug>
workspace:domain:check
```

Gives a workspace a domain of its own (see [A domain of its own](workspaces.md#a-domain-of-its-own)).
`set` prints the TXT record that proves the domain, `_md-verify.<domain>`; setting another domain
starts over with a new record. `verify` looks the record up and exits with `1` while it isn't
found. `remove` takes the domain away, and the subdomain answers again. `check` looks every
workspace's record up again: schedule it daily. It exits with `1` when a domain has stopped
answering, its record missing for more than 7 days.

### `workspace:rename`

```
workspace:rename <slug> <name>
```

Changes the name the workspace shows on its pages and in its emails, 255 characters at most. Its
slug stays: it is the workspace's address, which its links, invitations and webhooks carry.

### `workspace:suspend`, `workspace:resume`

```
workspace:suspend <slug>
workspace:resume <slug>
```

A suspended workspace answers 404 to every request, and its commands refuse to run. Its data stays
as it is; `workspace:resume` brings it back.

### `workspace:reset`

```
workspace:reset [--confirm=<slug>] [--reprovision] <slug>
```

Empties a workspace and keeps it: its records, metadata (objects, object groups, forms, views,
navigation, translations), roles and permissions, packages, workflows, API keys, files and their
history go; its members, domain, settings, branding and package indexes stay. It shows what the
workspace holds, then asks for its slug again (or takes it from `--confirm`, without a terminal).
It can't be undone: back the database up first. Its permissions are made again (`access:sync`)
and its super admins get their role back; the other members stay, with no role; its pending
invitations stay for the super admins only. `--reprovision` runs the system admin's workflows on
`workspace_created` again once it is done. The default workspace may be reset. See
[Resetting a workspace](workspaces.md#resetting-a-workspace).

### `workspace:delete`

```
workspace:delete [--confirm=<slug>] <slug>
```

Deletes a workspace with its records, roles, definitions and members, once its slug is typed back
(or given to `--confirm`, without a terminal). It can't be undone: back the database up first.
The directories of its files and of its branding in the storages go with it, and its settings. The default workspace (`WORKSPACE_DEFAULT`)
can't be deleted.

### `workspace:files:move`

```
workspace:files:move [--dry-run]
```

Run it once, after upgrading to workspaces with a directory of their own in the file storage (see
[Architecture](architecture.md#schemas)). It copies the bytes of every file stored before, at the
root of the storage, into its workspace's directory and points its row there; two workspaces holding
the same bytes get a copy each. Then it deletes the root contents no row uses any more, and the
root thumbnails, which are made again under the workspaces on demand. A file whose bytes are
missing is left where it is, and listed. Running it again does nothing; `--dry-run` counts
without changing anything.

### `workspace:run`

```
workspace:run (--all | --only=<slug>...) -- <command> [arguments]
```

Runs a command for every active workspace, or for the ones you name, each in a process of its own:

```bash
symfony console workspace:run --all -- metadata:package:upgrade fedale/registration
symfony console workspace:run --only=acme --only=globex -- metadata:files:gc
```

It carries on past a failure, prints each workspace's output under its slug, and fails when one of
them did.

## `schema:sync`

Align the record tables with the metadata. The `metadata:*` commands already do it for the table
they change; run it by hand after restoring a database, to check for drift, or to repair a table.

```
schema:sync [--dry-run] [--allow-destructive] [<objects>...]
```

| Argument / option | Description |
|---|---|
| `objects` | The objects to synchronize; all of them when omitted |
| `--dry-run` | Print the SQL without executing it |
| `--allow-destructive` | Also drop or alter what differs from the metadata |

```bash
symfony console schema:sync --dry-run          # what would change, for every object
symfony console schema:sync pet                # apply, for one object
symfony console schema:sync pet --allow-destructive
```

```
pet (data_3e6f1b2c4d5e.c_pet)
----------------

 * ALTER TABLE data_3e6f1b2c4d5e.c_pet ADD owner UUID DEFAULT NULL
 * ALTER TABLE data_3e6f1b2c4d5e.c_pet ADD CONSTRAINT fk_c_pet_owner FOREIGN KEY (owner) REFERENCES data_3e6f1b2c4d5e.c_contact (id) ON DELETE SET NULL
 * CREATE INDEX idx_c_pet_owner ON data_3e6f1b2c4d5e.c_pet (owner)

 Executed.
```

**Destructive changes are never applied by default.** A column, an index or a foreign key the
metadata does not define is kept (a foreign key an [adopted table](database-tables.md) brought
along, pointing at a table no object owns, for one), a column whose definition differs is not altered, and each one is reported as a
warning:

```
 [WARNING] Column "legacy_code" is not defined in the metadata: not dropped. Use --allow-destructive to apply it.
```

With `--allow-destructive` they are applied: a dropped column loses its data. Trigram search
indexes and unique-together indexes hold no data and always follow the search configuration and
the sets unique together, both ways.

Every applied change is logged in `core.schema_change_log` (object, table, statements, skipped
changes, date).

---

## Make targets

| Target | What it does |
|---|---|
| `make up` / `make down` | Start / stop the PostgreSQL container |
| `make db` | Create the dev database and the `core` schema, then run the migrations |
| `make db-test` | The same for the test database, whose default workspace's schema is renamed `data`, so that the tests can name its tables |
| `make assets` | Compile the Sass stylesheets |
| `make cs` / `make cs-fix` | Check / fix the coding standard |
| `make phpstan` | Static analysis, level max |
| `make deptrac` | Check layer and module boundaries (two rulesets) |
| `make test` | The test suite (starts the services and builds the styles first; `TESTS=tests/Unit` for a part). Redis needs no published port: its container's address is found by `tests/services.sh`, from a git worktree too (the main checkout's) |
| `make test-parallel` | The same, several files at a time (`JOBS=8` by default, at most one per core; `TESTS=tests/Unit` for a part), each worker on a database of its own, created and dropped by the run; ends with the failures in short, their whole output in `var/test-parallel/` |
| `make qa` | The coding standard, PHPStan, Deptrac and `make test` |

The `core` schema (definitions, logs, settings) is managed by Doctrine migrations; the workspaces'
data schemas only by the commands above, but for the tables of the roles, created with the workspace
and changed by migrations. Doctrine's schema tools ignore them, so
`doctrine:migrations:diff` never proposes to drop a record table.
