<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Mcp;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Package\Domain\Model\PackageInstallation;
use App\Module\Package\Domain\Repository\PackageInstallationRepository;
use Fedale\PackageFormat\FieldTypes\FieldTypeCatalog;

/**
 * What an assistant needs to know to build an application on the platform (describe_platform,
 * the resource metadata-driven://platform): how a model is written, as a package of the format;
 * the field types and their settings and the JSON Schema of each kind, read from the format
 * library itself so that they never drift; an example package, which PlatformGuideTest installs;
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

        - package.yaml, kind Package, id the package's name (vendor/name, as acme/crm): spec.version (1.0.0), label, description, license (proprietary, or an SPDX id), requires ({format: metadata-driven/v2}) and resources, the directories read ("objects/*.yaml", "seeds/*.yaml", "roles/*.yaml", "navigation/*.yaml", "forms/*.yaml", "views/*.yaml", "workflows/*.yaml", "translations/*.yaml").
        - objects/<name>.yaml, kind Object, id <vendor>.<object> (acme.deal): spec.name, label, plural, label_field (the id of the field naming a record), fields. Each field: id <vendor>.<object>.<field>, name (lowercase, underscores), type, label, required and unique when true, settings that differ from their default. Items point at each other by id, not by name: a relation's settings.target is the object's id, a form's object and via are ids. Four places name fields by name: a formula's expression, a rollup's source, field and where, a view's source, a form's lists of fields and layout.
        - Every object gets its table, its form and its list (grid) at once: views are optional, write them only to lay a form out (views/<object>.form.<name>.yaml, spec.source an HTML layout with {field} tokens) or to choose a list's columns.
        - seeds/<object>.yaml, kind Seed: records written at install, spec.object (its id), spec.key (a unique field naming each record), spec.records, a list of maps of field name to value. A relation holds the key of a record of the target's seed.
        - roles/<name>.yaml, kind Role: spec.name (ROLE_SALES), label, description, records [{object: id, actions: [read, create, update, delete]}]. Installed assigned to no one: an admin gives it to members. Never an admin.* permission.
        - navigation/<vendor>.yaml, kind Navigation: spec.sections [{id, name, label, items: [{object: id}, {form: id}]}] on the home page, and hidden, the objects opened only through others.
        - workflows/<name>.yaml, kind Workflow: automations, installed as drafts an admin activates.
        - An install is all or nothing, refused when the workspace already has an object, a form, a role or a section of the same name, or the package already installed: choose new names (see workspace).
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
              resources: ['objects/*.yaml', 'seeds/*.yaml', 'roles/*.yaml', 'navigation/*.yaml']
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
                  items: [{ object: acme.deal }, { object: acme.company }, { object: acme.contact }]
            YAML,
    ];

    public function __construct(
        private FieldTypeCatalog $fieldTypes,
        private MetadataRegistryInterface $metadata,
        private PackageInstallationRepository $installations,
        private AccessCheckerInterface $access,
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
