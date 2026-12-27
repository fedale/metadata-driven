<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract;

use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\Dto\FormDefinitionDto;
use App\Module\Metadata\Contract\Dto\GridViewDto;
use App\Module\Metadata\Contract\Dto\KeyType;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\Exception\InvalidFieldSettings;
use App\Module\Metadata\Contract\Exception\MetadataException;
use App\Module\Metadata\Contract\Exception\MetadataInputInvalid;
use App\Shared\Message\Message;

/**
 * Changes to the definitions, for the modules that edit them (the admin UI). Every change
 * runs in one transaction with the DDL it triggers.
 *
 * @throws MetadataInputInvalid an input breaks a rule (length, format...), keyed by input name
 * @throws InvalidFieldSettings the settings of a field type are invalid
 * @throws MetadataException    any other refusal (duplicate name, unknown object...)
 */
interface MetadataManagerInterface
{
    /**
     * @return string the id of the new object
     */
    public function createObject(string $name, string $labelSingular, string $labelPlural, ?string $icon = null, KeyType $keyType = KeyType::Uuid): string;

    /**
     * @param array<string, mixed> $settings
     *
     * @return string the id of the new field
     */
    public function createField(string $objectName, string $name, string $type, string $label, bool $required = false, bool $unique = false, array $settings = []): string;

    public function relabelObject(string $objectName, string $labelSingular, string $labelPlural): void;

    public function relabelField(string $objectName, string $fieldName, string $label): void;

    /**
     * Gives an object a new machine name: its table, the relations pointing at it, the
     * forms naming it, its translations and its permissions follow.
     *
     * @return list<string|Message> the definitions written by hand that were rewritten (forms)
     */
    public function renameObject(string $objectName, string $newName): array;

    /**
     * Gives a field a new machine name: its column, what names it in the metadata (label and
     * searched fields, conditions, cascades), the views of its object, the forms and
     * its translations follow.
     *
     * @return list<string|Message> the definitions written by hand that were rewritten (views, forms)
     */
    public function renameField(string $objectName, string $fieldName, string $newName): array;

    /**
     * Takes an object out of the application; its table and records stay. Refused while the
     * metadata uses it (a relation, a form): the message lists every use.
     */
    public function archiveObject(string $objectName): void;

    public function restoreObject(string $objectName): void;

    /**
     * Takes a field out of the application; its column and values stay. Refused while the
     * metadata uses it (a view, a form, a condition, a cascade).
     */
    public function archiveField(string $objectName, string $fieldName): void;

    public function restoreField(string $objectName, string $fieldName): void;

    /**
     * Forgets an archived object for good: its table and records, its translations, its
     * permissions. Cannot be undone.
     */
    public function purgeObject(string $objectName): void;

    /**
     * What uses each of the objects, the uses they make of one another left out: what
     * purgeObjects() refuses for, and what to remove first.
     *
     * @param list<string> $objectNames active or archived
     *
     * @return array<string, list<string|Message>> by object, those nothing uses left out
     */
    public function usesOfObjects(array $objectNames): array;

    /**
     * Forgets several objects at once, for good, active or archived: they may point at one
     * another. Refused while anything else uses one of them. Cannot be undone.
     *
     * @param list<string> $objectNames
     */
    public function purgeObjects(array $objectNames): void;

    /**
     * Forgets an archived field for good: its column and values, its translations. Cannot be
     * undone.
     */
    public function purgeField(string $objectName, string $fieldName): void;

    /**
     * Changes some settings of a field; the others keep their value. The settings that shape the
     * column are fixed, and an option still held by records cannot be removed.
     *
     * @param array<string, mixed> $settings
     */
    public function configureFieldSettings(string $objectName, string $fieldName, array $settings): void;

    /**
     * Makes a field apply only while another field of the object (a choice or a yes/no) holds
     * one of the values; $when null removes the condition.
     *
     * @param list<string> $values
     */
    public function configureFieldCondition(string $objectName, string $fieldName, ?string $when, array $values = []): void;

    /**
     * @param string|null $field null for the default (the first text-like field)
     */
    public function configureLabel(string $objectName, ?string $field): void;

    /**
     * Restricts a field for reading or writing beyond its object's rights, or lifts its
     * restriction (null). See docs/access.md, "Restricting a field".
     */
    public function restrictField(string $objectName, string $fieldName, ?FieldRestriction $restriction): void;

    /**
     * Makes an existing field required or unique, or no longer; null leaves a rule as it is.
     * A rule is added only when the records already follow it, and "unique" stays while one
     * record is found by the field (a portal's sign-in, an active workflow). See
     * docs/field-types.md, "Changing the rules".
     */
    public function changeFieldRules(string $objectName, string $fieldName, ?bool $required = null, ?bool $unique = null): void;

    /**
     * @param string|null       $handler null for the default handler
     * @param list<string>|null $fields  null for the default fields
     */
    public function configureSearch(string $objectName, ?string $handler, ?array $fields): void;

    /**
     * Makes a set of fields unique together: no two live records may hold the same values in
     * all of them. Refused while records already do.
     *
     * @param list<string> $fields at least two, in the order of the unique index
     */
    public function addUniqueTogether(string $objectName, array $fields): void;

    /**
     * @param list<string> $fields the fields of a set unique together, in any order
     */
    public function removeUniqueTogether(string $objectName, array $fields): void;

    /**
     * Creates the view, or replaces the source of the existing one with that kind and name.
     *
     * @param string $source    HTML with {field} tokens; sanitized before it is stored
     * @param bool   $isDefault make it the default of its kind (the first view of a kind always is)
     *
     * @return string the id of the view
     */
    public function saveView(string $objectName, ViewKind $kind, string $name, string $source, bool $isDefault = false): string;

    /**
     * The grid view a YAML definition describes, checked as saveView() does and not saved: what an
     * editor previews.
     *
     * @throws MetadataInputInvalid every error of the definition
     */
    public function readGridView(string $objectName, string $source): GridViewDto;

    public function deleteView(string $objectName, ViewKind $kind, string $name): void;

    /**
     * Creates a form, or replaces the definition of an existing one. Every error of
     * the definition is reported at once, under the "definition" input.
     *
     * @param string $definition YAML: label, object, fields, service_fields, sections
     *
     * @return string the id of the form
     */
    public function saveForm(string $name, string $definition): string;

    /**
     * Deletes the form only: the records it wrote stay.
     */
    /**
     * The form a YAML definition describes, checked as saveForm() does and not saved: what an
     * editor previews. It has no name nor id.
     *
     * @throws MetadataInputInvalid every error of the definition
     */
    public function readForm(string $definition): FormDefinitionDto;

    public function deleteForm(string $name): void;

    /**
     * Sets the text of a key in a language, or removes it when $text is null or blank. A key
     * of the metadata (TranslationKey) takes a text in the other languages only; a text key
     * ("text.<name>", placed by {t:name} tokens) is defined by its text in the default language.
     */
    public function translate(string $locale, string $key, ?string $text): void;
}
