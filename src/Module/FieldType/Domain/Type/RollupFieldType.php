<?php

declare(strict_types=1);

namespace App\Module\FieldType\Domain\Type;

use App\Module\FieldType\Contract\Dto\ColumnSpec;
use App\Module\FieldType\Contract\Dto\ColumnType;
use App\Module\FieldType\Contract\Dto\SettingDefinition;
use App\Module\FieldType\Contract\Dto\SettingKind;
use App\Module\FieldType\Contract\Dto\Widget;
use App\Module\FieldType\Contract\Dto\WidgetKind;
use App\Module\FieldType\Contract\Exception\InvalidFieldValue;
use App\Module\Metadata\Contract\Dto\RollupSettings;
use App\Shared\Message\Message;

/**
 * A value computed from the related records when a record is read (docs/field-types.md,
 * "rollup"; docs/internal/computed-fields-plan.md, phase 2): the number of a customer's tickets,
 * the sum of an invoice's lines. No column: a subquery of the Record module's reads, of the grid's
 * filters and sorts.
 *
 * Its settings are checked here on their own (their shape); against the metadata (the source
 * points here, the field and the conditions' fields exist and fit) by RollupFields, when the field
 * is created or changed. The column spec is the type of its value, for the reads: there is no
 * column.
 */
final class RollupFieldType extends AbstractFieldType
{
    private const int MAX_DECIMALS = 10;

    private const int PRECISION = 18;

    private const string NAME_PATTERN = '[a-z][a-z0-9_]*';

    public function name(): string
    {
        return RollupSettings::FIELD_TYPE;
    }

    public function label(): string
    {
        return 'Rollup';
    }

    public function description(): string
    {
        return 'A value computed from the related records: their count, the sum, average, least or greatest of one of their fields.';
    }

    public function settingDefinitions(): array
    {
        return [
            new SettingDefinition('source', SettingKind::String, 'Related records', 'A relation of another object pointing here, "ticket.customer"; or a many-to-many field of this object, "tags".', true),
            new SettingDefinition('function', SettingKind::Choice, 'Function', 'What it computes from them.', true, ['choices' => ['count' => 'How many', 'sum' => 'Sum', 'avg' => 'Average', 'min' => 'Least', 'max' => 'Greatest']]),
            new SettingDefinition('field', SettingKind::String, 'Field', 'The related records\' field it reads: a number; for the least or greatest, a number or a date. None to count.'),
            new SettingDefinition('where', SettingKind::StringList, 'Only those where', 'Conditions on the related records, one a line: status = open, amount > 100, closed_on is empty. Operators: = <> < <= > >= contains, is empty, is not empty.', false, ['example' => ['status = open', 'amount > 100']]),
            new SettingDefinition('returns', SettingKind::Choice, 'Result', 'A number; a date for the least or greatest of a date field.', true, ['choices' => ['number' => 'A number', 'date' => 'A date']]),
            new SettingDefinition('decimals', SettingKind::Integer, 'Decimals', 'For a number: the decimals it keeps, rounded.', false, ['min' => 0, 'max' => self::MAX_DECIMALS]),
        ];
    }

    public function defaultSettings(): array
    {
        return RollupSettings::defaults();
    }

    protected function validateKnownSettings(array $settings): array
    {
        $errors = [];
        $source = $settings['source'];
        if (!\is_string($source) || 1 !== preg_match('/^'.self::NAME_PATTERN.'(\.'.self::NAME_PATTERN.')?$/', $source)) {
            $errors[] = new Message('field_type.rollup.source_invalid', 'Setting "source" must be "<object>.<relation field>" or "<many-to-many field>".');
        }
        $function = $settings['function'];
        if (!\in_array($function, RollupSettings::FUNCTIONS, true)) {
            $errors[] = new Message('field_type.rollup.function_invalid', 'Setting "function" must be one of: %values%.', ['values' => implode(', ', RollupSettings::FUNCTIONS)]);
        }
        $field = $settings['field'];
        if (null !== $field && (!\is_string($field) || 1 !== preg_match('/^'.self::NAME_PATTERN.'$/', $field))) {
            $errors[] = new Message('field_type.rollup.field_invalid', 'Setting "field" must be the machine name of a field.');
        } elseif ('count' === $function && null !== $field) {
            $errors[] = new Message('field_type.rollup.count_with_field', 'A count reads no field: leave "field" empty.');
        } elseif ('count' !== $function && null === $field) {
            $errors[] = new Message('field_type.rollup.field_missing', 'A sum, an average, a least or a greatest reads a field: name it in "field".');
        }
        $where = $settings['where'];
        if (!\is_array($where) || !array_is_list($where) || [] !== array_filter($where, static fn (mixed $line): bool => !\is_string($line))) {
            $errors[] = new Message('field_type.rollup.where_invalid', 'Setting "where" must be a list of conditions.');
        } else {
            $lines = array_values(array_filter($where, \is_string(...)));
            foreach ((new RollupSettings('x', where: $lines))->conditions() as $i => $condition) {
                if (null === $condition) {
                    $errors[] = new Message('field_type.rollup.condition_invalid', 'Condition #%position% is not "<field> <operator> <value>": operators = <> < <= > >= contains, "is empty", "is not empty".', ['position' => $i + 1]);
                }
            }
        }
        if (!\in_array($settings['returns'], RollupSettings::RETURNS, true)) {
            $errors[] = new Message('field_type.rollup.returns_invalid', 'Setting "returns" must be one of: %values%.', ['values' => implode(', ', RollupSettings::RETURNS)]);
        } elseif ('date' === $settings['returns'] && !\in_array($function, ['min', 'max'], true)) {
            $errors[] = new Message('field_type.rollup.date_needs_min_max', 'Only the least or the greatest of the related records can be a date.');
        }
        if (!self::isIntBetween($settings['decimals'], 0, self::MAX_DECIMALS)) {
            $errors[] = new Message('field_type.setting_not_integer_between', 'Setting "%setting%" must be an integer between %min% and %max%.', ['setting' => 'decimals', 'min' => 0, 'max' => self::MAX_DECIMALS]);
        }

        return $errors;
    }

    public function columnSpec(array $settings): ColumnSpec
    {
        $rollup = RollupSettings::fromSettings($settings);

        return match (true) {
            'count' === $rollup->function => new ColumnSpec(ColumnType::Integer),
            'date' === $rollup->returns => new ColumnSpec(ColumnType::Date),
            default => new ColumnSpec(ColumnType::Decimal, precision: self::PRECISION, scale: $rollup->decimals),
        };
    }

    /**
     * A rollup's value is never given: the record refuses it before (RecordInputDenormalizer).
     */
    public function denormalize(mixed $value, array $settings): never
    {
        throw new InvalidFieldValue(new Message('field_type.value.computed', 'This value is computed: it cannot be written.'));
    }

    public function widget(array $settings): Widget
    {
        $rollup = RollupSettings::fromSettings($settings);

        return match (true) {
            'count' === $rollup->function => new Widget(WidgetKind::Integer, ['computed' => true]),
            'date' === $rollup->returns => new Widget(WidgetKind::Date, ['computed' => true]),
            default => new Widget(WidgetKind::Number, ['scale' => $rollup->decimals, 'computed' => true]),
        };
    }

    public function isComputed(): bool
    {
        return true;
    }

    public function supportsUnique(): bool
    {
        return false;
    }

    /** Sorted and filtered on its subquery; not searched. */
    public function isSearchable(): bool
    {
        return false;
    }
}
