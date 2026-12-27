<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract\Dto;

/**
 * A node of a form: the fields of one object, plus the sections nested in it.
 *
 * The root holds the record the form is about. A section holds the records of another
 * object pointing at the record of its parent node through the relation field "via".
 */
final readonly class FormNodeDto
{
    public const int MAX_LABEL_LENGTH = 100;
    public const int MAX_DESCRIPTION_LENGTH = 300;
    public const int MAX_COLUMNS = 4;
    /** Sections inside sections, the root's own being the first level. */
    public const int MAX_SECTION_LEVELS = 4;

    /**
     * @param string|null           $via           relation field of $object pointing at the parent node's object; null for the root
     * @param list<string>|null     $fields        the fields shown, in order; null for every field (but "via")
     * @param list<ServiceFieldDto> $serviceFields
     * @param list<FormNodeDto>     $sections
     * @param bool                  $inline        the fields side by side, on one line (a phone: prefix, number, type)
     * @param list<string>          $required      fields required by the form although their object does not require them
     * @param string|null           $layout        sanitized HTML placing the fields, service fields and sections with {name} tokens; null: one after another
     * @param string|null           $description   a line under the title, telling what the node is for
     * @param int                   $columns       without a layout, the fields on this many columns (1 to 4)
     */
    public function __construct(
        public string $name,
        public string $label,
        public string $object,
        public ?string $via,
        public FormNodeMode $mode,
        public int $min,
        public ?int $max,
        public ?array $fields,
        public array $serviceFields,
        public array $sections,
        public bool $inline = false,
        public array $required = [],
        public ?string $layout = null,
        public ?string $description = null,
        public int $columns = 1,
    ) {
    }

    /**
     * @param array<mixed> $node as compiled by FormDefinitionCompiler
     */
    public static function fromCompiled(array $node): self
    {
        $service = [];
        foreach (\is_array($node['service'] ?? null) ? $node['service'] : [] as $field) {
            if (\is_array($field)) {
                /** @var array<string, mixed> $settings compiled: a map */
                $settings = \is_array($field['settings'] ?? null) ? $field['settings'] : [];
                $service[] = new ServiceFieldDto(self::string($field, 'name'), self::string($field, 'type'), self::string($field, 'label'), true === ($field['required'] ?? false), $settings, ServiceFieldAsk::tryFrom(self::string($field, 'ask')) ?? ServiceFieldAsk::Always);
            }
        }

        return new self(
            self::string($node, 'name'),
            self::string($node, 'label'),
            self::string($node, 'object'),
            \is_string($node['via'] ?? null) ? $node['via'] : null,
            FormNodeMode::tryFrom(self::string($node, 'mode')) ?? FormNodeMode::One,
            \is_int($node['min'] ?? null) ? $node['min'] : 0,
            \is_int($node['max'] ?? null) ? $node['max'] : null,
            \is_array($node['fields'] ?? null) ? array_values(array_filter($node['fields'], is_string(...))) : null,
            $service,
            array_map(static fn (mixed $section): self => self::fromCompiled(\is_array($section) ? $section : []), \is_array($node['sections'] ?? null) ? array_values($node['sections']) : []),
            true === ($node['inline'] ?? false),
            \is_array($node['required'] ?? null) ? array_values(array_filter($node['required'], is_string(...))) : [],
            \is_string($node['layout'] ?? null) ? $node['layout'] : null,
            \is_string($node['description'] ?? null) ? $node['description'] : null,
            \is_int($node['columns'] ?? null) ? $node['columns'] : 1,
        );
    }

    /**
     * The names the layout places: the rest is shown after it.
     *
     * @return list<string>
     */
    public function placed(): array
    {
        return null === $this->layout ? [] : ViewDefinitionDto::tokens($this->layout);
    }

    /**
     * The fields shown: the configured ones, or every field of the object but "via" (set by
     * the form itself) and the system fields (they take their defaults unless named).
     *
     * @return list<string>
     */
    public function fieldNames(ObjectDefinitionDto $object): array
    {
        return $this->fields ?? array_values(array_filter(
            array_keys($object->ownFields()),
            fn (string $name): bool => $name !== $this->via,
        ));
    }

    /**
     * Every object the node and its sections write to.
     *
     * @return list<string>
     */
    public function objects(): array
    {
        $objects = [$this->object];
        foreach ($this->sections as $section) {
            $objects = [...$objects, ...$section->objects()];
        }

        return array_values(array_unique($objects));
    }

    /**
     * @param array<mixed> $map
     */
    private static function string(array $map, string $key): string
    {
        return \is_string($map[$key] ?? null) ? $map[$key] : '';
    }
}
