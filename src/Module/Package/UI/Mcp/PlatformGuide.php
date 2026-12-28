<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Mcp;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Block\Contract\Dto\BlockSource;
use App\Module\Block\Contract\PackagedBlocksInterface;
use App\Module\Dashboard\Contract\Dto\DashboardSource;
use App\Module\Dashboard\Contract\WorkspaceDashboardsInterface;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Package\Domain\Model\PackageInstallation;
use App\Module\Package\Domain\Repository\PackageInstallationRepository;
use Fedale\PackageFormat\FieldTypes\FieldTypeCatalog;

/**
 * What an assistant needs to know to build an application on the platform (describe_platform,
 * the resource metadata-driven://platform): how a model is written, as a package of the format;
 * how views, forms, dashboards, blocks and workflows are written, which their schemas leave open;
 * the field types and their settings and the JSON Schema of each kind, read from the format
 * library itself so that they never drift; an example package, which McpModelTest installs;
 * and, for whoever administers the model, what the workspace already holds, which a package may
 * not take again (the names of objects and forms a caller may not read are not theirs to know).
 */
final readonly class PlatformGuide
{
    /** What each field type holds: its settings are in the catalog. */
    public const array FIELD_TYPES = [
        'text' => 'A string; multiline for a long text.',
        'number' => 'An integer, or with decimals (settings.decimals).',
        'boolean' => 'Yes or no.',
        'date' => 'A date, or with settings.includeTime a date and time.',
        'time' => 'A time of day.',
        'formula' => 'Computed by the database from other fields of the record (settings.expression), never typed.',
        'rollup' => 'Computed from related records, never typed: settings.source ("deal.company", the relation of another object pointing here, or "tags", a many-to-many field of this object), function (count, sum, avg, min, max), field (the related records\' field it reads, none for count), where (a list of conditions: ["stage = won", "amount > 100", "closed_on is empty"]). These name objects and fields by name, not by id.',
        'email' => 'An email address.',
        'tel' => 'A phone number.',
        'url' => 'A web address.',
        'color' => 'A colour, #rrggbb.',
        'country' => 'A country, its ISO code.',
        'language' => 'A language, its ISO code.',
        'currency' => 'A currency, its ISO code.',
        'select' => 'One of a list of options (settings.options: [{value, label}]).',
        'tags' => 'Several free labels, or among settings.options.',
        'status' => 'Where a record is in a process: settings.states [{value, label}], settings.transitions [{name, label, from: [states], to: state, roles: []}] taken as buttons on the record\'s page.',
        'password' => 'A secret, kept hashed, never shown.',
        'file' => 'A file uploaded, or several (settings.multiple).',
        'relation' => 'Points at one record of another object (settings.target, its object\'s id; settings.onDelete: set_null, restrict or cascade; settings.inverseName and inverseLabel name the list on the other side).',
        'many_to_many' => 'Points at several records of another object (settings.target).',
    ];

    public const string FORMAT = <<<'TEXT'
        A model is written as a package: YAML documents, each with four keys, format: metadata-driven/v2, kind, id and spec. Draft them with write_draft, check them with validate_draft, try them with preview_draft, install them with install_draft once the person agrees.

        - package.yaml, kind Package, id the package's name (vendor/name, as acme/crm): spec.version (1.0.0), label, description, license (proprietary, or an SPDX id), requires ({format: metadata-driven/v2}) and resources, the directories read ("objects/*.yaml", "seeds/*.yaml", "roles/*.yaml", "navigation/*.yaml", "forms/*.yaml", "views/*.yaml", "dashboards/*.yaml", "blocks/*.yaml", "workflows/*.yaml", "translations/*.yaml").
        - objects/<name>.yaml, kind Object, id <vendor>.<object> (acme.deal): spec.name, label, plural, label_field (the id of the field naming a record), fields. Each field: id <vendor>.<object>.<field>, name (lowercase, underscores), type, label, required and unique when true, settings that differ from their default. Items point at each other by id, not by name: a relation's settings.target is the object's id, a form's object and via are ids. Five places name fields by name: a formula's expression, a rollup's source, field and where, a view's source, a form's lists of fields and layout, a dashboard's definition.
        - Every object gets its table, its form and its list (grid) at once: views are optional, write them only to lay a form out (views/<object>.form.<name>.yaml, spec.source an HTML layout with {field} tokens) or to choose a list's columns (see views).
        - seeds/<object>.yaml, kind Seed: records written at install, spec.object (its id), spec.key (a unique field naming each record), spec.records, a list of maps of field name to value. A relation holds the key of a record of the target's seed. Examples to try the model with go in a seed of their own, spec.mode: sample, one per object (seeds/<object>_sample.yaml): written only if the person asks for them. Its records have no spec.key but a _key each, which names the record for the relations of other samples and is no field; a date may be told from the day they are loaded (today, +12 days, -3 weeks, with a time: +2 days 14:30); no files. Only samples point at samples.
        - roles/<name>.yaml, kind Role: spec.name (ROLE_SALES), label, description, records [{object: id, actions: [read, create, update, delete]}]. Installed assigned to no one: an admin gives it to members. Never an admin.* permission.
        - navigation/<vendor>.yaml, kind Navigation: spec.sections [{id, name, label, items: [{object: id}, {view: id}, {form: id}, {dashboard: id}]}] on the home page, and hidden, the objects opened only through others.
        - forms/<name>.yaml, kind Form: a page writing a record and those related to it together (see forms).
        - dashboards/<name>.yaml, kind Dashboard: a page of numbers, charts and lists on the records (see dashboards).
        - blocks/<name>.yaml, kind Block: a menu, a text or a tile of a dashboard, around the pages or inside a form (see blocks). An install places none in the layout of the workspace: an admin does, on /admin/blocks/layout; say so to the person.
        - workflows/<name>.yaml, kind Workflow: automations, installed as drafts an admin activates (see workflows).
        - An install is all or nothing, refused when the workspace already has an object, a form, a role, a dashboard, a block or a section of the same name, or the package already installed: choose new names (see workspace).
        - The next version of a package installed from a draft: export_draft writes it back as a draft, as the workspace holds it now; change it, raise spec.version (a patch for labels, layouts, dashboards and blocks changed, a minor for additions and settings, a major for a removal or a rename), see what it would change with preview_upgrade, and apply it with upgrade_draft once the person agrees, with their choice for each conflict. Keep the ids: a new name under the same id is a rename, the data kept; a new id is another item.
        TEXT;

    /** How a view's source is written: docs/views.md in short. */
    public const string VIEWS = <<<'TEXT'
        A view is a document of kind View: spec.object (the object's id), spec.kind (form or grid), spec.name (snake_case), spec.default, spec.source, a text written as a literal block (source: |). Inside the source, fields are named by name, not by id. save_view takes the same source.

        - kind form, the layout of a record's form: HTML with a {field} token where each field goes, its label, input and errors included. Each field once at most; those not placed follow the layout. A token goes in the text, never inside a tag or an attribute. <fieldset> with a <legend> frames a group, <div class="md-columns"> puts its children side by side. The HTML is sanitized: no script, style, form, input or button, no style attribute. {t:name} is a text in the user's language, which must be defined first (kind Translations): write plain text unless the application has several languages. At most 20,000 characters.
        - kind grid, the list of records, in YAML: columns (the whole list: a field left out is not shown), sort ({close_date: desc}, a field that sorts, or created_at, updated_at) and page_size (1 to 500, 25 by default). A column is a field's name, or a map: field, label, hidden (true: off until the user turns it on), sortable, filter (false: none), priority (0 to 100: on a narrow screen the highest folds first, 0 never; its position by default), renderer and options. A virtual column has a name of its own (no field's) and a template joining fields: {name: person, label: Person, template: '{first_name} {last_name}'}, none of them a relation, many_to_many, file or tags field.
        - renderers: truncate (options.length), badge (options.tones: a stored value to neutral, info, success, warning or danger), date (options.format, a PHP date format).
        - board, optional, shows the records in lanes too, a switch away from the table: group_by (a select or status field, 20 values at most: a lane each, in their order, toned as its badge column), title (the column heading a card; the first by default), total ({field: amount, by: currency}: a number added up in each lane, once per value of a currency or select field; give by whenever amounts may be in several currencies, or they are added together), default (true: opens as a board; false: as a table; left out, the settings of the object's grids decide). Moving a card to another lane updates its record: a select takes the value, a status the transition that leads there; required fields with a condition on that value are asked first.
        - options, optional, settings of the grid for this view alone, over those of its object: pagination_mode (numeric or infinite), page_sizes ([25, 50, 100]), renderer (how it opens: table, card, list, or board with a board that has no default), renderers (those to switch between: [table, card]), responsive (true: the columns fold on a narrow screen), show_export, show_search, show_columns_menu, show_summary and the like (true or false), empty_text and caption (a text, or one per language: {en: Nothing}). page_size is not one of them. Leave it out unless asked: the workspace decides.
        - many_to_many, file and tags columns never sort; a password cannot be listed.
        - The first view of a kind is its object's default; default: true makes another one the default.
        TEXT;

    /** How a form's definition is written: docs/forms.md in short. */
    public const string FORMS = <<<'TEXT'
        Every object has its own form already. A document of kind Form is for writing a record and the records related to it on one page, all or nothing (a company and its contacts): spec.name (snake_case) and spec.definition. It opens at /f/<name>/new; put it in the navigation ({form: <its id>}) for people to find it.

        - The definition: label, object (the root record's), description, fields (names, in order; all by default), required (fields this form asks for though the object does not), service_fields, columns (1 to 4) or layout (HTML with {field} tokens, as a form view's), sections.
        - A section is the records of another object that point at its parent's record: name, label, object, via (the relation field of that object pointing at the parent's object), mode (one, by default, or many: rows added and removed), min and max (many only), inline: true (the fields on one line, for a few short ones, without columns or layout), fields, required, service_fields, columns, layout, and sections of its own, up to 4 levels. via is set by the form: never list it in fields.
        - In a package, object and via are ids (acme.contact, acme.contact.company); fields, required and the tokens are names. With save_form, object and via are names too (contact, company).
        - fields may not leave out a field its object requires. via is a relation, never a many_to_many, which is a field as any other.
        - A layout may place its node's fields, service fields and, in a section, its sub-sections; the root's sections are cards of their own.
        - service_fields are asked and not kept (I accept the terms): name, type (any but relation, many_to_many and file), label, required, ask (always or create), settings.
        - Saving an existing record through a form deletes the rows removed, with their relations' onDelete rules: whoever saves needs create, update and delete on every object of the form.
        TEXT;

    /** How a dashboard's definition is written: docs/dashboards.md in short; PlatformGuideTest holds it to the module's own lists. */
    public const string DASHBOARDS = <<<'TEXT'
        A dashboard is a page of tiles on the records of one or more objects, opened at /d/<name>. A document of kind Dashboard has spec.name (snake_case) and spec.definition; save_dashboard takes the same definition as YAML. Each reader sees the numbers of the records they may read.

        In a package the objects (a tile's object, a record filter's object, the keys of a filter's fields) and the roles are ids (acme.deal, acme.role.sales); with preview_dashboard and save_dashboard they are names (deal, ROLE_SALES). Fields are always names.

        The definition: label, description?, roles? (those who see it; every member without it, never an empty list), refresh? (every how many minutes an open page reads its tiles again: 1, 5, 10, 15, 30 or 60; never without it), filters? (up to 8, common to the tiles), tiles (1 to 24, in order).

        Every tile has type, label, object, and filters? ([{field, operator, value}], all must hold) and width? (of 12 columns: 3 by default for a number, 6 for the others). By type:
        - number: value (count by default, or sum, avg, min or max of a field: sum.amount).
        - bar, line, pie: group_by, period?, value (one; for a pie count or a sum), limit?; bar also sort?. A line groups by a date only. bar and line also take split_by?, a second field that is not a date, whose values are a series each: amount by month split by stage.
        - table: group_by, period?, values ([count, sum.amount]), sort? (group, count or one of the values, - in front for descending), limit?.
        - records: fields (the columns, 10 at most), sort? (a field, - in front for descending; the newest first without it), limit?.

        group_by is a field with one value (a select, a status, a boolean, a relation, a date...), never many_to_many, tags, a rollup or a file. period, for a date: day, week, month (by default), quarter, year. In group_by, split_by and in the field of a filter, relation.field reads the related record (company.industry), one step at most. sum and avg take a number; min and max a date too.

        A tile's filters: operator eq (by default), neq, lt, lte, gt, gte, contains, not_contains, starts_with, ends_with, in (a list), between (two values), empty, not_empty (no value for these two), or period on a date, for days that move with today (its value one of the periods below: {field: close_date, operator: period, value: next_30_days}). A value is as stored: an option's value, a date as '2026-12-31', or a variable: $TODAY, $NOW, $CURRENT_USER, $CURRENT_USER.email.

        The filters of the page are chosen by the reader: name (snake_case), type, label, fields (for each object the field it is on: {deal: close_date}), default?. type: period (on dates; a default is today, this_week, last_week, this_month, last_month, this_quarter, last_quarter, this_year, last_year, last_7_days, last_30_days, last_12_months, next_7_days or next_30_days), choice (on a select, a status or a boolean), record (on relations with object, required for it; no default). A tile on an object the filter does not name is not filtered.

        Start with what the person decides on: two to four numbers in a row, one line along time, one or two breakdowns, a short list. get_dashboard proposes a first one for an object or a form.
        TEXT;

    /** How a block's definition is written: docs/admin.md, "Your own blocks", in short; PlatformGuideTest holds it to the module's own lists. */
    public const string BLOCKS = <<<'TEXT'
        A block is a piece shown around the pages (the header, the sidebar, above and below the content, the footer) or inside a form or a text. A document of kind Block has spec.name (snake_case, set once) and spec.definition; save_block takes the same definition as YAML. It belongs to no place: an admin puts it in the regions, on /admin/blocks/layout, and a {block:name} token places it in the layout of a form or of a form view, or in a text block, on a line of its own with an empty line before and after.

        The definition: type, label (100 characters at most) and visible_to? (a list of roles and permissions, one of which is enough; everyone without it, never an empty list). By type:
        - menu: items (1 to 50), folds? (true: folded under its label). An item opens one thing, once, under one of the keys object (its records), view (a grid view, deal.won), form, dashboard, page (a page of the application: records, forms, views, dashboards, manage, translations, packages, members, roles, workflows, history, api, settings) or url (https only); label? (what it opens has one, but for a url, which needs it), visible_to?.
        - text: text, in Markdown, 5000 characters at most; HTML in it is shown as text. Its label is not shown.
        - tile: dashboard, tile (the title of the tile, as the dashboard has it). In every region but the header.

        An item shows only to whoever may open it, and a tile to whoever may open its dashboard and read its records: never repeat that in visible_to, which only hides and protects nothing. A menu with nothing left for a reader isn't there for them.

        In save_block and preview_block everything is by name (deal, deal.won, ROLE_SALES, admin.members). In a package, object, view, form, dashboard and the roles are ids (acme.deal, acme.deal.grid.won, acme.role.sales); page, url and the name in a token stay as they are, and a permission of visible_to is a map: {permission: admin.members}, {object: acme.deal, action: read} or {field: acme.deal.amount, action: read}.
        TEXT;

    /** How a workflow's definition is written: docs/workflows.md in short; PlatformGuideTest holds it to the engine's own lists. */
    public const string WORKFLOWS = <<<'TEXT'
        A workflow is a document of kind Workflow: spec.name (as people read it, unique), description, and definition: a trigger and its steps. No tool writes one in place: it comes with a package, or an admin writes it on /admin/workflows. It is installed as a draft, and runs nothing until an admin activates it there: say so to the person. preview_draft checks its structure and the ids it names; its fields, paths and roles are checked on activation only, so check their names yourself.

        Names: trigger.object, a step's object, the object of a notify's or a send_message's link and a run_workflow's workflow are ids (acme.deal, acme.workflow.follow_up). Everything else is by name: fields, transitions, roles (ROLE_SALES).

        trigger, by its on:
        - created, updated, created_or_updated, deleted: object, when, and for the two with an update, fields (run only when one of them changes).
        - transitioned: object, field (its status field), transition (one, or none for any), when.
        - when: before runs inside the write, to change it (set_values) or refuse it (refuse): no http_request, no wait. after runs in the background once it is written, and never undoes it.
        - manual: object, label (its button, required), form (inputs asked first: [{name, label, type: text|number|date|boolean|select, required, options}]), selection (each or all: on the rows selected in the list). Run by the roles that name it in their spec.workflows (by id).
        - schedule: cron, five fields in UTC ('0 8 * * 1', Mondays at 8). webhook: nothing else, its address is made by an admin. No one is behind these two: every step reading or writing records needs act_as.
        - called: input ([{name, type, required}]), run by another workflow's run_workflow step, ended by a return.

        steps, each with a key (unique in the workflow, naming its output), a type, and its options (? when optional):
        - if: branches [{when, steps}], the last may go without when (the else). filter: when, goes on only if it holds.
        - create_record: object, values. update_record: object, id, values. delete_record: object, id. upsert_record: object, match (a unique field), values. transition: object, id, field, name, the only way to change a status field. These five also take act_as? (a role to act as, instead of whoever triggered it) and emit_events? (true: what they write starts workflows too).
        - set_values: values, on the record being written, before only. refuse: message, shown to the user.
        - search_records: object, where? ([{field, op, value}], all must hold), sort?, direction? (asc, desc), limit?, act_as?. Outputs records, first, count, total.
        - iterator: items (one path to a list, '{{ found.records }}'), steps, which read <key>.item and <key>.index.
        - wait: for ('2 days'; minutes, hours, days or weeks) or until (a date), a first-level step only, not in a called workflow.
        - http_request: url, method?, headers?, body?, timeout?, retries?, fail_on_error?. Outputs status, headers, body. Its url, headers and body may read {{ $secrets.name }}, which an admin sets: never write a secret in a package.
        - run_workflow: workflow, input?. return: values?, in a called workflow only.
        - send_email: to, subject, body (text). notify: to, title, text?, link? ({object: acme.deal, id: '{{ ... }}'}). send_message: to?, group?, text (Markdown), link? (as notify's: the record it names). It writes to each member in the name of the admin who activates it. Always give it to: group, the id of a conversation, is of one workspace, never of a package. to is a list of {role: ROLE_SALES}, {member: '{{ $user.email }}'} and, for an email only, {field: '{{ $trigger.record.email }}'}, an email field: no address as written.

        Paths, read as '{{ path }}' (quoted) in the options, and bare in a condition's field: $trigger.record.<field> and .id, $trigger.before.<field> (an update's), $trigger.changed, $trigger.transition.name, .from and .to, $trigger.input.<name>, $trigger.records (selection: all), $trigger.body and $trigger.query (webhook), $user.email, $user.roles, $workspace.slug, $workspace.name, $now, $today, <key>.<output> of a step run before, $last. Only a path goes between the braces: no expression, no function, no filter.

        Conditions: {field: $trigger.record.amount, op: gt, value: 1000}, or {all: [...]}, or {any: [...]}. op: eq, neq, lt, lte, gt, gte, contains, not_contains, starts_with, ends_with, in (a list), between (two values), empty, not_empty (no value for these two). In a search's where, field is a field's name, not a path.

        At most 50 steps, branches included. Files are not written by a workflow. A formula or a rollup is better than a workflow to compute a value; required, unique and a relation's onDelete better than one to check it.
        TEXT;

    /**
     * A package a CRM could start from: valid, and installable on an empty workspace.
     *
     * @var array<string, string>
     */
    public const array EXAMPLE = [
        'package.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Package
            id: acme/crm
            spec:
              version: 1.0.0
              label: CRM
              description: Companies, their contacts, and the deals of a sales pipeline.
              license: proprietary
              requires: { format: metadata-driven/v2 }
              resources: ['objects/*.yaml', 'seeds/*.yaml', 'roles/*.yaml', 'navigation/*.yaml', 'views/*.yaml', 'forms/*.yaml', 'dashboards/*.yaml', 'workflows/*.yaml']
            YAML,
        'objects/company.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Object
            id: acme.company
            spec:
              name: company
              label: Company
              plural: Companies
              label_field: acme.company.name
              fields:
                - { id: acme.company.name, name: name, type: text, label: Name, required: true, unique: true }
                - { id: acme.company.website, name: website, type: url, label: Website }
                - id: acme.company.industry
                  name: industry
                  type: select
                  label: Industry
                  settings:
                    options: [{ value: software, label: Software }, { value: retail, label: Retail }, { value: other, label: Other }]
            YAML,
        'objects/contact.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Object
            id: acme.contact
            spec:
              name: contact
              label: Contact
              plural: Contacts
              label_field: acme.contact.full_name
              fields:
                - { id: acme.contact.full_name, name: full_name, type: text, label: Full name, required: true }
                - { id: acme.contact.email, name: email, type: email, label: Email, unique: true }
                - id: acme.contact.company
                  name: company
                  type: relation
                  label: Company
                  settings: { target: acme.company, inverseName: contacts, inverseLabel: Contacts }
            YAML,
        'objects/deal.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Object
            id: acme.deal
            spec:
              name: deal
              label: Deal
              plural: Deals
              label_field: acme.deal.title
              fields:
                - { id: acme.deal.title, name: title, type: text, label: Title, required: true }
                - id: acme.deal.company
                  name: company
                  type: relation
                  label: Company
                  required: true
                  settings: { target: acme.company, onDelete: cascade, inverseName: deals, inverseLabel: Deals }
                - { id: acme.deal.amount, name: amount, type: number, label: Amount, settings: { decimals: 2 } }
                - { id: acme.deal.close_date, name: close_date, type: date, label: Expected close }
                - id: acme.deal.stage
                  name: stage
                  type: status
                  label: Stage
                  settings:
                    states: [{ value: lead, label: Lead }, { value: qualified, label: Qualified }, { value: won, label: Won }, { value: lost, label: Lost }]
                    transitions:
                      - { name: qualify, label: Qualify, from: [lead], to: qualified, roles: [] }
                      - { name: win, label: Mark won, from: [qualified], to: won, roles: [] }
                      - { name: lose, label: Mark lost, from: [lead, qualified], to: lost, roles: [] }
                - { id: acme.deal.contacts, name: contacts, type: many_to_many, label: Contacts, settings: { target: acme.contact } }
            YAML,
        'seeds/company.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Seed
            id: acme.seed.company
            spec:
              object: acme.company
              key: name
              records:
                - { name: Example Ltd, industry: software, website: 'https://example.com' }
            YAML,
        'roles/sales.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Role
            id: acme.role.sales
            spec:
              name: ROLE_SALES
              label: Sales
              description: Keeps the companies, contacts and deals.
              records:
                - { object: acme.company, actions: [read, create, update] }
                - { object: acme.contact, actions: [read, create, update, delete] }
                - { object: acme.deal, actions: [read, create, update, delete] }
            YAML,
        'navigation/acme.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Navigation
            id: acme.navigation
            spec:
              sections:
                - id: acme.navigation.sales
                  name: sales
                  label: Sales
                  items: [{ object: acme.deal }, { object: acme.company }, { object: acme.contact }, { form: acme.company_card }, { dashboard: acme.dashboard.pipeline }]
            YAML,
        'views/deal.form.main.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: View
            id: acme.deal.form.main
            spec:
              object: acme.deal
              kind: form
              name: main
              default: true
              source: |
                <div class="md-columns">
                  <fieldset><legend>Deal</legend>{title} {company} {contacts}</fieldset>
                  <fieldset><legend>Forecast</legend>{amount} {close_date} {stage}</fieldset>
                </div>
            YAML,
        'views/deal.grid.main.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: View
            id: acme.deal.grid.main
            spec:
              object: acme.deal
              kind: grid
              name: main
              default: true
              source: |
                columns:
                  - title
                  - company
                  - { field: stage, renderer: badge, options: { tones: { won: success, lost: danger } } }
                  - amount
                  - close_date
                sort: { close_date: asc }
            YAML,
        'forms/company_card.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Form
            id: acme.company_card
            spec:
              name: company_card
              definition:
                label: Company and contacts
                object: acme.company
                fields: [name, website, industry]
                sections:
                  - { name: contacts, label: Contacts, object: acme.contact, via: acme.contact.company, mode: many, inline: true, fields: [full_name, email] }
            YAML,
        'dashboards/pipeline.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Dashboard
            id: acme.dashboard.pipeline
            spec:
              name: pipeline
              definition:
                label: Sales pipeline
                roles: [acme.role.sales]
                filters:
                  - { name: close, type: period, label: Expected close, fields: { acme.deal: close_date } }
                  - { name: company, type: record, label: Company, object: acme.company, fields: { acme.deal: company } }
                tiles:
                  - { type: number, label: Open deals, object: acme.deal, filters: [{ field: stage, operator: in, value: [lead, qualified] }] }
                  - { type: number, label: Won, object: acme.deal, value: sum.amount, filters: [{ field: stage, value: won }] }
                  - { type: pie, label: Deals by stage, object: acme.deal, group_by: stage }
                  - { type: line, label: Amount by month, object: acme.deal, group_by: close_date, period: month, value: sum.amount }
                  - { type: bar, label: Amount by industry, object: acme.deal, group_by: company.industry, value: sum.amount }
                  - { type: records, label: Largest deals, object: acme.deal, fields: [title, company, amount, stage], sort: -amount, limit: 5, width: 12 }
            YAML,
        'workflows/check_won_deal.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Workflow
            id: acme.workflow.check_won_deal
            spec:
              name: Check a won deal
              description: A deal is not won without its amount.
              definition:
                trigger: { on: transitioned, object: acme.deal, field: stage, transition: win, when: before }
                steps:
                  - key: priced
                    type: if
                    branches:
                      - when: { field: $trigger.record.amount, op: empty }
                        steps: [{ key: no_amount, type: refuse, message: Give the deal its amount before marking it won. }]
            YAML,
        'workflows/announce_won_deal.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Workflow
            id: acme.workflow.announce_won_deal
            spec:
              name: Announce a won deal
              description: Tells the sales team.
              definition:
                trigger: { on: transitioned, object: acme.deal, field: stage, transition: win, when: after }
                steps:
                  - key: tell
                    type: notify
                    to: [{ role: ROLE_SALES }]
                    title: 'Won: {{ $trigger.record.title }}'
                    link: { object: acme.deal, id: '{{ $trigger.record.id }}' }
            YAML,
    ];

    public function __construct(
        private FieldTypeCatalog $fieldTypes,
        private MetadataRegistryInterface $metadata,
        private PackageInstallationRepository $installations,
        private AccessCheckerInterface $access,
        private WorkspaceDashboardsInterface $dashboards,
        private PackagedBlocksInterface $blocks,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        $types = [];
        foreach ($this->fieldTypes->names() as $type) {
            $types[$type] = ['holds' => self::FIELD_TYPES[$type] ?? null, 'settings' => $this->fieldTypes->settings($type)];
        }

        $guide = [
            'format' => self::FORMAT,
            'fieldTypes' => $types,
            'views' => self::VIEWS,
            'forms' => self::FORMS,
            'dashboards' => self::DASHBOARDS,
            'blocks' => self::BLOCKS,
            'workflows' => self::WORKFLOWS,
            'schemas' => self::schemas(),
            'example' => self::EXAMPLE,
        ];
        if (!$this->access->canAdminister()) {
            return $guide;
        }

        return $guide + [
            'workspace' => [
                'objects' => array_values(array_map(static fn (ObjectDefinitionDto $object): string => $object->name, $this->metadata->allObjects())),
                'forms' => array_values(array_map(static fn ($form): string => $form->name, $this->metadata->allForms())),
                'dashboards' => array_values(array_map(static fn (DashboardSource $dashboard): string => $dashboard->name, $this->dashboards->all())),
                'blocks' => array_values(array_map(static fn (BlockSource $block): string => $block->name, $this->blocks->all())),
                'packages' => array_map(static fn (PackageInstallation $installed): string => $installed->getName().' '.$installed->getVersion(), $this->installations->all()),
            ],
        ];
    }

    /**
     * The JSON Schema of each kind's spec, as the format library holds them.
     *
     * @return array<string, mixed>
     */
    private static function schemas(): array
    {
        $directory = \dirname((string) (new \ReflectionClass(FieldTypeCatalog::class))->getFileName(), 2).'/Resources/schema/v2';
        $schemas = [];
        foreach (glob($directory.'/*.json') ?: [] as $file) {
            $schemas[ucfirst(basename($file, '.json'))] = json_decode((string) file_get_contents($file), true, 512, \JSON_THROW_ON_ERROR);
        }
        ksort($schemas);

        return $schemas;
    }
}
