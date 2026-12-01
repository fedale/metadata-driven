<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract\Dto;

/**
 * The settings of a "rollup" field, read the same way by every module (docs/field-types.md,
 * "rollup"): a value computed, when a record is read, from its related records.
 *
 * - source: where the related records are: "<object>.<field>", a relation field of another
 *   object pointing at this one (the tickets of a customer: "ticket.customer"), or "<field>", a
 *   many-to-many field of this object (the tags of a contact: "tags");
 * - function: count, sum, avg, min or max;
 * - field: the related records' field it reads (none for count);
 * - where: conditions on the related records, one a line, "<field> <operator> <value>": the
 *   operators =, <>, <, <=, >, >=, contains, "is empty", "is not empty";
 * - returns: number or date (min and max of a date field);
 * - decimals: the decimals of a number.
 */
final readonly class RollupSettings
{
    public const string FIELD_TYPE = 'rollup';

    public const array FUNCTIONS = ['count', 'sum', 'avg', 'min', 'max'];

    public const array RETURNS = ['number', 'date'];

    /** The operators of a condition, as written; "is empty" and "is not empty" take no value. */
    public const array OPERATORS = ['=', '<>', '<', '<=', '>', '>=', 'contains', 'is empty', 'is not empty'];

    private const string CONDITION = '/^\s*([a-z][a-z0-9_]*)\s+(is not empty|is empty|contains|<>|<=|>=|=|<|>)(?:\s+(.*?))?\s*$/i';

    /**
     * @param list<string> $where the conditions as written, one each
     */
    public function __construct(
        public string $source,
        public string $function = 'count',
        public ?string $field = null,
        public array $where = [],
        public string $returns = 'number',
        public int $decimals = 2,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return ['source' => '', 'function' => 'count', 'field' => null, 'where' => [], 'returns' => 'number', 'decimals' => 2];
    }

    /**
     * @param array<string, mixed> $settings resolved
     */
    public static function fromSettings(array $settings): self
    {
        $where = \is_array($settings['where'] ?? null) ? array_values(array_filter($settings['where'], \is_string(...))) : [];

        return new self(
            \is_string($settings['source'] ?? null) ? $settings['source'] : '',
            \is_string($settings['function'] ?? null) ? $settings['function'] : 'count',
            \is_string($settings['field'] ?? null) && '' !== $settings['field'] ? $settings['field'] : null,
            $where,
            \is_string($settings['returns'] ?? null) ? $settings['returns'] : 'number',
            \is_int($settings['decimals'] ?? null) ? $settings['decimals'] : 2,
        );
    }

    /** Whether the related records are another object's, pointing here by a relation. */
    public function throughRelation(): bool
    {
        return str_contains($this->source, '.');
    }

    /** The object whose relation points here; null for a many-to-many source. */
    public function sourceObject(): ?string
    {
        return $this->throughRelation() ? explode('.', $this->source, 2)[0] : null;
    }

    /** The relation field (of the source object), or the many-to-many field (of this object). */
    public function sourceField(): string
    {
        return $this->throughRelation() ? explode('.', $this->source, 2)[1] : $this->source;
    }

    /**
     * The conditions read: the field, the operator (in lower case), the value (null for the
     * empty ones; quotes around it taken away). A line that is no condition is null.
     *
     * @return list<array{field: string, op: string, value: ?string}|null>
     */
    public function conditions(): array
    {
        return array_map(static function (string $line): ?array {
            if (1 !== preg_match(self::CONDITION, $line, $match)) {
                return null;
            }
            $op = strtolower($match[2]);
            $value = $match[3] ?? '';
            if (\in_array($op, ['is empty', 'is not empty'], true)) {
                return '' === $value ? ['field' => $match[1], 'op' => $op, 'value' => null] : null;
            }
            if (1 === preg_match('/^"(.*)"$/s', $value, $quoted)) {
                $value = $quoted[1];
            }

            return '' === $value ? null : ['field' => $match[1], 'op' => $op, 'value' => $value];
        }, $this->where);
    }

    /**
     * The fields it reads, each "<object>.<field>" (of the source object, or of the many-to-many
     * field's target) but the many-to-many field itself, of this object: plain.
     *
     * @return list<string>
     */
    public function references(string $relatedObject): array
    {
        $references = [$this->source];
        foreach ([$this->field, ...array_map(static fn (?array $condition): ?string => $condition['field'] ?? null, $this->conditions())] as $field) {
            if (null !== $field) {
                $references[] = $relatedObject.'.'.$field;
            }
        }

        return array_values(array_unique($references));
    }
}
