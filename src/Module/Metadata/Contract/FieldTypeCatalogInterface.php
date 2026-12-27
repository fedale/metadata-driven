<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract;

use App\Module\Metadata\Contract\Exception\InvalidFieldSettings;
use App\Shared\Message\Message;

/**
 * Port implemented by the FieldType module, so that Metadata can validate field
 * definitions without depending on it.
 */
interface FieldTypeCatalogInterface
{
    public function supports(string $type): bool;

    /**
     * @return list<string>
     */
    public function names(): array;

    /**
     * The default settings of a type; empty for an unknown type.
     *
     * @return array<string, mixed>
     */
    public function defaultSettings(string $type): array;

    /**
     * The value a new record takes when the field is not given; null when none.
     *
     * @param array<string, mixed> $settings
     */
    public function defaultValue(string $type, array $settings): mixed;

    /**
     * The settings that shape the column (or the foreign key) of a field of this type: they
     * cannot change once the field exists.
     *
     * @return list<string>
     */
    public function fixedSettings(string $type): array;

    /**
     * The values a field of this type can hold when it decides whether other fields apply (a
     * condition): the option values of a choice, "true" and "false" for a yes/no; null when the
     * type cannot decide.
     *
     * @param array<string, mixed> $settings resolved settings of the field
     *
     * @return list<string>|null
     */
    public function conditionValues(string $type, array $settings): ?array;

    /**
     * A write-only type (a password) is never read back: it cannot be unique, searched,
     * or name the records.
     */
    public function isWriteOnly(string $type): bool;

    /**
     * Whether a field of this type may be unique: not a write-only one, nor one whose value
     * is a reference that is new on every write (a file).
     */
    public function supportsUnique(string $type): bool;

    /**
     * Whether a grid can sort on a field of this type, search it and join it in a virtual
     * column: not a file (an id), nor a many-to-many field (a set of records).
     */
    public function isSortable(string $type): bool;

    /**
     * Whether a search term can match a field of this type: one with a text of its own (see
     * isSortable()), or a set of texts (the labels of a tags field).
     */
    public function isSearchable(string $type): bool;

    /**
     * Whether a field of this type, with these settings, holds a number, which a total can add up:
     * a formula or a rollup may, or not.
     *
     * @param array<string, mixed> $settings resolved settings of the field
     */
    public function isNumeric(string $type, array $settings): bool;

    /**
     * Validates the given settings and merges them with the type defaults.
     *
     * @param array<string, mixed> $settings
     *
     * @return array<string, mixed>
     *
     * @throws InvalidFieldSettings
     */
    public function resolveSettings(string $type, array $settings): array;

    /**
     * Whether a field of this type is computed (a formula): never written, its column generated.
     */
    public function isComputed(string $type): bool;

    /**
     * What is wrong with a computed field among the other fields of its object (a formula's
     * fields, types, cycles; a rollup's source, field and conditions); nothing for any other type.
     *
     * @param array<string, mixed>                                               $settings resolved
     * @param array<string, array{type: string, settings: array<string, mixed>}> $fields   the object's other active fields, by name
     *
     * @return list<Message>
     */
    public function computedErrors(string $objectName, string $name, string $type, array $settings, array $fields): array;

    /**
     * The fields a computed field of $objectName reads: those of its own object plain, those of
     * another one "<object>.<field>" (a rollup's); none for any other type.
     *
     * @param array<string, mixed> $settings
     *
     * @return list<string>
     */
    public function computedReferences(string $objectName, string $type, array $settings): array;

    /**
     * A computed field's settings with a field it reads renamed ($old and $new plain for a field of
     * its own object, "<object>.<field>" for another one's); any other type's as they are.
     *
     * @param array<string, mixed> $settings
     *
     * @return array<string, mixed>
     */
    public function renameComputedReference(string $objectName, string $type, array $settings, string $old, string $new): array;

    /**
     * A computed field's settings with an object it reads renamed; any other type's as they are.
     *
     * @param array<string, mixed> $settings
     *
     * @return array<string, mixed>
     */
    public function renameComputedObject(string $type, array $settings, string $old, string $new): array;
}
