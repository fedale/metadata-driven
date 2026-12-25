<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Domain\Model;

/**
 * A filter common to the tiles of a page, chosen by its reader and kept in the address. It says for
 * each object which field it is on; the tiles on the other objects are not filtered by it.
 */
final readonly class PageFilter
{
    /** The choice of a period given by its first and last day, in parameters of their own. */
    public const string CUSTOM = 'custom';

    /**
     * What a filter can't be called: it is a parameter of the page's address, next to those of the
     * route and of the records behind a value.
     */
    public const array RESERVED_NAMES = ['name', 'number', 'group'];

    /**
     * @param array<string, string> $fields  object => field, or a field through a relation (FieldPath)
     * @param string|null           $object  record: whose records are chosen
     * @param string|null           $default the value until the reader chooses another
     */
    public function __construct(
        public string $name,
        public FilterType $type,
        public string $label,
        public array $fields,
        public ?string $object = null,
        public ?string $default = null,
    ) {
    }

    public function labelled(string $label): self
    {
        return new self($this->name, $this->type, $label, $this->fields, $this->object, $this->default);
    }

    public function pathOn(string $object): ?FieldPath
    {
        return isset($this->fields[$object]) ? FieldPath::parse($this->fields[$object]) : null;
    }

    /** The address's parameter with a custom period's first day. */
    public function from(): string
    {
        return $this->name.'_from';
    }

    /** The address's parameter with a custom period's last day. */
    public function to(): string
    {
        return $this->name.'_to';
    }
}
