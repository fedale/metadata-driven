<?php

declare(strict_types=1);

namespace App\Module\FieldType\Application\Formula;

use App\Module\FieldType\Contract\Dto\WidgetKind;
use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\FieldType\Contract\FormulaSqlInterface;
use App\Module\FieldType\Domain\Formula\FormulaColumn;
use App\Module\FieldType\Domain\Formula\FormulaError;
use App\Module\FieldType\Domain\Formula\FormulaType;
use App\Module\FieldType\Domain\Formula\Node\Binary;
use App\Module\FieldType\Domain\Formula\Node\Call;
use App\Module\FieldType\Domain\Formula\Node\FieldRef;
use App\Module\FieldType\Domain\Formula\Node\Node;
use App\Module\FieldType\Domain\Formula\Node\Unary;
use App\Module\FieldType\Domain\Formula\Parser;
use App\Module\FieldType\Domain\Formula\SqlCompiler;
use App\Module\FieldType\Domain\Formula\TypeChecker;
use App\Module\FieldType\Domain\Type\FormulaFieldType;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Dto\RollupSettings;
use App\Shared\Message\Message;

/**
 * The formulas against the fields of their object (docs/internal/computed-fields-plan.md):
 *
 * - the fields a formula may read, by the kind of their values: a number, a text (a text, an
 *   email, a select's value, a code…), true or false, a date (a date with a time read as its date
 *   in UTC), another formula's result; not a password, a file, a relation, a set (tags,
 *   many-to-many), a time of day;
 * - the check of a formula when its field is created or changed: its fields, its types, the type
 *   it gives against the field's "returns", no formula reading itself through others;
 * - its generated column, a formula it reads written in it;
 * - the fields it reads, and its text when one of them is renamed.
 *
 * The fields are given as a map name => {type, settings}: the Metadata module has its own model.
 */
final class FormulaFields implements FormulaSqlInterface
{
    /** A formula's result, by its "returns" setting. */
    private const array RETURNS = [
        'number' => FormulaType::Number,
        'text' => FormulaType::Text,
        'boolean' => FormulaType::Boolean,
        'date' => FormulaType::Date,
    ];

    /**
     * The largest a formula may be once the formulas it reads are written in it (a generated
     * column cannot read another): formulas reading each other in a diamond would double it at
     * each level.
     */
    public const int MAX_EXPANDED_LENGTH = 20000;

    public function __construct(private readonly FieldTypeRegistryInterface $types)
    {
    }

    /**
     * What is wrong with a formula among the fields of its object; nothing: it may be saved.
     *
     * @param array<string, mixed>                                               $settings the formula field's, resolved
     * @param array<string, array{type: string, settings: array<string, mixed>}> $fields   the object's other active fields
     *
     * @return list<Message>
     */
    public function errors(string $name, array $settings, array $fields): array
    {
        $expression = self::expression($settings);
        try {
            $node = (new Parser())->parse($expression);
            $type = (new TypeChecker($this->readable($fields), $expression))->type($node);
        } catch (FormulaError $e) {
            return [$e->text];
        }
        $returns = \is_string($settings['returns'] ?? null) ? (self::RETURNS[$settings['returns']] ?? FormulaType::Number) : FormulaType::Number;
        if (!$type->fits($returns)) {
            return [new Message('field_type.formula.returns_mismatch', 'The formula gives %actual%, not %expected%: change its result.', ['actual' => TypeChecker::typeName($type), 'expected' => TypeChecker::typeName($returns)])];
        }
        $visited = [];
        $cycle = $this->cycle($name, TypeChecker::fieldsOf($node), $fields, [$name], $visited);

        if (null !== $cycle) {
            return [new Message('field_type.formula.cycle', 'The formula reads itself: %path%.', ['path' => implode(' → ', $cycle)])];
        }
        $lengths = [];
        if ($this->expandedLength($expression, $fields, $lengths) > self::MAX_EXPANDED_LENGTH) {
            return [new Message('field_type.formula.too_large', 'With the formulas it reads, this formula grows beyond %max% characters.', ['max' => self::MAX_EXPANDED_LENGTH])];
        }

        return [];
    }

    /**
     * A formula's length once the formulas it reads are written in it, each one's worked out once.
     * Called after the cycles are refused.
     *
     * @param array<string, array{type: string, settings: array<string, mixed>}> $fields
     * @param array<string, int>                                                 $lengths the formulas' already worked out
     */
    private function expandedLength(string $expression, array $fields, array &$lengths): int
    {
        $length = \strlen($expression);
        try {
            $node = (new Parser())->parse($expression);
        } catch (FormulaError) {
            return $length;
        }
        // Each {field} is written in the SQL where it stands: a formula read twice, twice.
        foreach (self::occurrences($node) as $read => $times) {
            $field = $fields[$read] ?? null;
            if (null === $field || FormulaFieldType::NAME !== $field['type']) {
                continue;
            }
            $lengths[$read] ??= $this->expandedLength(self::expression($field['settings']), $fields, $lengths);
            $length += $times * $lengths[$read];
            if ($length > self::MAX_EXPANDED_LENGTH) {
                return $length;
            }
        }

        return $length;
    }

    /**
     * The fields a formula reads; none when it cannot be read.
     *
     * @param array<string, mixed> $settings
     *
     * @return list<string>
     */
    public function references(array $settings): array
    {
        try {
            return TypeChecker::fieldsOf((new Parser())->parse(self::expression($settings)));
        } catch (FormulaError) {
            return [];
        }
    }

    /**
     * The settings with every {old} of the formula written {new}; the texts of the formula ("…")
     * left as they are.
     *
     * @param array<string, mixed> $settings
     *
     * @return array<string, mixed>
     */
    public function rename(array $settings, string $old, string $new): array
    {
        $settings['expression'] = preg_replace_callback(
            '/"(?:[^"]|"")*"|\{\s*([a-z][a-z0-9_]*)\s*\}/',
            static fn (array $match): string => ($match[1] ?? null) === $old ? '{'.$new.'}' : $match[0],
            self::expression($settings),
        );

        return $settings;
    }

    public function generatedColumn(ObjectDefinitionDto $object, FieldDefinitionDto $field): array
    {
        $decimals = \is_int($field->settings['decimals'] ?? null) ? $field->settings['decimals'] : 2;
        $type = match ($field->settings['returns'] ?? 'number') {
            'text' => 'text',
            'boolean' => 'boolean',
            'date' => 'date',
            default => \sprintf('numeric(18,%d)', $decimals),
        };

        return [
            'type' => $type,
            'expression' => \sprintf('CAST(%s AS %s)', $this->compiled($object, $field, [$field->name], false), $type),
            // The same, every field written as its id: a renamed field (or column) leaves it as it is.
            'signature' => hash('sha256', $type."\0".$this->compiled($object, $field, [$field->name], true)),
        ];
    }

    /**
     * A formula's SQL, a formula it reads written in it as its own SQL.
     *
     * @param list<string> $within the formulas being compiled, against a cycle
     * @param bool         $byId   each field written as its id rather than its column: the signature
     */
    private function compiled(ObjectDefinitionDto $object, FieldDefinitionDto $field, array $within, bool $byId): string
    {
        $columns = [];
        foreach ($object->fields as $name => $other) {
            if ($name === $field->name || !$other->storesColumn()) {
                continue;
            }
            [$type, $moment] = $this->kindOf($other->type, $other->settings) ?? [null, false];
            if (null === $type) {
                continue;
            }
            if ($other->isFormula()) {
                if (!\in_array($name, $this->references($field->settings), true)) {
                    continue;
                }
                if (\in_array($name, $within, true)) {
                    throw new \DomainException(\sprintf('Formula "%s" of "%s" reads itself through "%s".', $field->name, $object->name, $name));
                }
                $columns[$name] = new FormulaColumn('('.$this->compiled($object, $other, [...$within, $name], $byId).')', $type);
                continue;
            }
            $columns[$name] = new FormulaColumn($byId ? '"'.$other->id.'"' : '"'.$other->columnName.'"', $type, $moment);
        }
        $expression = self::expression($field->settings);
        try {
            return (new SqlCompiler($columns, $expression))->compile((new Parser())->parse($expression));
        } catch (FormulaError $e) {
            throw new \DomainException(\sprintf('Formula "%s" of "%s": %s', $field->name, $object->name, $e->getMessage()), 0, $e);
        }
    }

    /**
     * @param array<string, array{type: string, settings: array<string, mixed>}> $fields
     *
     * @return array<string, FormulaType>
     */
    private function readable(array $fields): array
    {
        $types = [];
        foreach ($fields as $name => $field) {
            // A rollup has no column: computed when read, a formula cannot read it.
            if (RollupSettings::FIELD_TYPE === $field['type']) {
                continue;
            }
            $kind = $this->kindOf($field['type'], $field['settings']);
            if (null !== $kind) {
                $types[$name] = $kind[0];
            }
        }

        return $types;
    }

    /**
     * The kind of a field's values for a formula, and whether it is a moment; null: not readable.
     *
     * @param array<string, mixed> $settings
     *
     * @return array{FormulaType, bool}|null
     */
    private function kindOf(string $type, array $settings): ?array
    {
        if (!$this->types->has($type)) {
            return null;
        }
        $fieldType = $this->types->get($type);
        if ($fieldType->isWriteOnly()) {
            return null;
        }
        $widget = $fieldType->widget($settings + $fieldType->defaultSettings());
        if ($widget->isMultiple()) {
            return null;
        }

        return match ($widget->kind) {
            WidgetKind::Integer, WidgetKind::Number => [FormulaType::Number, false],
            WidgetKind::Text, WidgetKind::Textarea, WidgetKind::Email, WidgetKind::Url, WidgetKind::Tel, WidgetKind::Choice,
            WidgetKind::Color, WidgetKind::Country, WidgetKind::Language, WidgetKind::Currency => [FormulaType::Text, false],
            WidgetKind::Boolean => [FormulaType::Boolean, false],
            WidgetKind::Date => [FormulaType::Date, false],
            WidgetKind::DateTime => [FormulaType::Date, true],
            default => null,
        };
    }

    /**
     * The path by which a formula reads itself through the formulas it reads; null: it does not.
     *
     * @param list<string>                                                       $reads
     * @param array<string, array{type: string, settings: array<string, mixed>}> $fields
     * @param list<string>                                                       $path
     * @param array<string, true>                                                $visited the formulas looked into already: each
     *                                                                                    once, so the search stays linear
     *
     * @return list<string>|null
     */
    private function cycle(string $name, array $reads, array $fields, array $path, array &$visited): ?array
    {
        foreach ($reads as $read) {
            if ($read === $name) {
                return [...$path, $read];
            }
            $field = $fields[$read] ?? null;
            if (null === $field || FormulaFieldType::NAME !== $field['type'] || isset($visited[$read])) {
                continue;
            }
            $visited[$read] = true;
            $cycle = $this->cycle($name, $this->references($field['settings']), $fields, [...$path, $read], $visited);
            if (null !== $cycle) {
                return $cycle;
            }
        }

        return null;
    }

    /**
     * How many times each field stands in a formula.
     *
     * @return array<string, int>
     */
    private static function occurrences(Node $node): array
    {
        $counts = [];
        $walk = static function (Node $node) use (&$walk, &$counts): void {
            if ($node instanceof FieldRef) {
                $counts[$node->name] = ($counts[$node->name] ?? 0) + 1;
            } elseif ($node instanceof Unary) {
                $walk($node->operand);
            } elseif ($node instanceof Binary) {
                $walk($node->left);
                $walk($node->right);
            } elseif ($node instanceof Call) {
                foreach ($node->arguments as $argument) {
                    $walk($argument);
                }
            }
        };
        $walk($node);

        return $counts;
    }

    /**
     * @param array<string, mixed> $settings
     */
    private static function expression(array $settings): string
    {
        return \is_string($settings['expression'] ?? null) ? $settings['expression'] : '';
    }
}
