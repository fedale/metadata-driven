<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Dashboard\Domain\Exception\InvalidDashboard;
use App\Module\Dashboard\Domain\Model\DashboardDefinition;
use App\Module\Dashboard\Domain\Model\TileDefinition;
use App\Module\Dashboard\Domain\Model\TileFilter;
use App\Module\Dashboard\Domain\Model\TileType;
use App\Module\Dashboard\Domain\Model\TileValue;
use App\Module\Record\Contract\Dto\RecordFilter;
use App\Module\Record\Contract\Dto\RecordGrouping;
use App\Shared\Message\Message;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads a dashboard's YAML (docs/dashboards.md) into its definition, or tells everything wrong
 * with its shape at once. Whether its objects, fields and roles exist is DashboardChecker's.
 *
 * A problem names its place by keys and positions, from 1: "tiles.2.width".
 */
final class DashboardYaml
{
    public const int MAX_TILES = 24;
    public const int MAX_ROWS = 100;
    private const int MAX_LABEL_LENGTH = 100;
    private const int MAX_DESCRIPTION_LENGTH = 500;
    private const int MAX_COLUMNS = 10;
    private const int DEFAULT_ROWS = 10;
    private const int GRID_COLUMNS = 12;

    private const array KEYS = ['label', 'description', 'roles', 'tiles'];
    private const array TILE_KEYS = ['type', 'label', 'object', 'filters', 'width'];

    /** @var list<Message> */
    private array $problems = [];

    private function __construct()
    {
    }

    /**
     * @throws InvalidDashboard
     */
    public static function definition(string $source): DashboardDefinition
    {
        $reader = new self();
        try {
            $data = self::parse($source);
        } catch (ParseException $e) {
            throw new InvalidDashboard([new Message('dashboard.not_yaml', 'The YAML can\'t be read: %error%', ['error' => $e->getMessage()])]);
        }
        $definition = $reader->read($data);
        if ([] !== $reader->problems || null === $definition) {
            throw new InvalidDashboard([] === $reader->problems ? [self::notAMap()] : $reader->problems);
        }

        return $definition;
    }

    /**
     * The YAML's data; a date written without quotes stays a text, as the search takes it.
     *
     * @throws ParseException
     */
    public static function parse(string $source): mixed
    {
        return self::dates(Yaml::parse($source, Yaml::PARSE_DATETIME));
    }

    /**
     * @param array<mixed> $data
     */
    public static function dump(array $data): string
    {
        return Yaml::dump($data, 12, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
    }

    private static function dates(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('00:00:00' === $value->format('H:i:s') && 0 === $value->getOffset() ? 'Y-m-d' : \DateTimeInterface::ATOM);
        }

        return \is_array($value) ? array_map(self::dates(...), $value) : $value;
    }

    private function read(mixed $data): ?DashboardDefinition
    {
        if (!\is_array($data) || array_is_list($data)) {
            $this->problems[] = self::notAMap();

            return null;
        }
        $this->checkKeys($data, self::KEYS, '');
        $label = $this->text($data, 'label', '', self::MAX_LABEL_LENGTH);
        $description = isset($data['description']) ? $this->text($data, 'description', '', self::MAX_DESCRIPTION_LENGTH) : null;
        // An empty list would read as "no one" to some and "everyone" to others: refused.
        $roles = \array_key_exists('roles', $data) ? $this->texts($data['roles'], 'roles') : null;

        $tiles = [];
        $list = $data['tiles'] ?? null;
        if (!\is_array($list) || !array_is_list($list) || [] === $list || \count($list) > self::MAX_TILES) {
            $this->problems[] = new Message('dashboard.tiles', '"tiles" must be a list of 1 to %max% tiles.', ['max' => self::MAX_TILES]);
        } else {
            foreach ($list as $i => $tile) {
                $tiles[] = $this->tile($tile, 'tiles.'.($i + 1));
            }
        }

        return new DashboardDefinition($label, $description, $roles, array_values(array_filter($tiles)));
    }

    private function tile(mixed $data, string $at): ?TileDefinition
    {
        $type = \is_array($data) && \is_string($data['type'] ?? null) ? TileType::tryFrom($data['type']) : null;
        if (!\is_array($data) || null === $type) {
            $this->problems[] = new Message('dashboard.one_of', '%at% must be one of: %choices%.', ['at' => $at.'.type', 'choices' => implode(', ', array_column(TileType::cases(), 'value'))]);

            return null;
        }
        $this->checkKeys($data, [...self::TILE_KEYS, ...$type->keys()], $at);
        $label = $this->text($data, 'label', $at, self::MAX_LABEL_LENGTH);
        $object = $this->text($data, 'object', $at);
        $filters = $this->filters($data['filters'] ?? [], $at.'.filters');
        $width = $this->number($data, 'width', $at, self::GRID_COLUMNS, $type->defaultWidth());
        if (TileType::Number === $type) {
            return new TileDefinition($type, $label, $object, $filters, $width, $this->values([$data['value'] ?? TileValue::COUNT], $at.'.value'));
        }

        $limit = $this->number($data, 'limit', $at, self::MAX_ROWS, self::DEFAULT_ROWS);
        $sort = isset($data['sort']) ? $this->text($data, 'sort', $at) : null;
        $descending = null !== $sort && str_starts_with($sort, '-');
        $sort = $descending ? substr($sort, 1) : $sort;
        if (TileType::Records === $type) {
            return new TileDefinition($type, $label, $object, $filters, $width, fields: $this->texts($data['fields'] ?? null, $at.'.fields'), sort: $sort, descending: $descending, limit: $limit);
        }

        $groupBy = $this->text($data, 'group_by', $at);
        $period = isset($data['period']) ? $this->text($data, 'period', $at) : null;
        if (null !== $period && !isset(RecordGrouping::PERIODS[$period])) {
            $this->oneOf($at.'.period', array_keys(RecordGrouping::PERIODS));
        }
        $values = $this->values($data['values'] ?? [TileValue::COUNT], $at.'.values');
        $sorts = [RecordGrouping::BY_GROUP, RecordGrouping::BY_COUNT, ...array_diff(array_map(static fn (TileValue $value): string => $value->key(), $values), [TileValue::COUNT])];
        if (null !== $sort && !\in_array($sort, $sorts, true)) {
            $this->oneOf($at.'.sort', $sorts);
        }

        return new TileDefinition($type, $label, $object, $filters, $width, $values, $groupBy, $period, sort: $sort, descending: $descending, limit: $limit);
    }

    /**
     * @return list<TileFilter>
     */
    private function filters(mixed $data, string $at): array
    {
        if (!\is_array($data) || !array_is_list($data)) {
            $this->problems[] = new Message('dashboard.filters', '%at% must be a list of filters, each with a field, an operator and a value.', ['at' => $at]);

            return [];
        }
        $filters = [];
        foreach ($data as $i => $filter) {
            $place = $at.'.'.($i + 1);
            if (!\is_array($filter)) {
                $this->problems[] = new Message('dashboard.filters', '%at% must be a list of filters, each with a field, an operator and a value.', ['at' => $at]);

                return [];
            }
            $this->checkKeys($filter, ['field', 'operator', 'value'], $place);
            $field = $this->text($filter, 'field', $place);
            $operator = isset($filter['operator']) ? $this->text($filter, 'operator', $place) : 'eq';
            if (!\in_array($operator, RecordFilter::OPERATORS, true)) {
                $this->oneOf($place.'.operator', RecordFilter::OPERATORS);
                continue;
            }
            $filters[] = new TileFilter($field, $operator, $this->filterValue($filter['value'] ?? null, $operator, $place.'.value'));
        }

        return $filters;
    }

    /**
     * @return string|int|float|bool|list<string|int|float|bool>|null
     */
    private function filterValue(mixed $value, string $operator, string $at): string|int|float|bool|array|null
    {
        if (\in_array($operator, ['empty', 'not_empty'], true)) {
            if (null !== $value) {
                $this->problems[] = new Message('dashboard.no_value', '%at%: the operator "%operator%" takes no value.', ['at' => $at, 'operator' => $operator]);
            }

            return null;
        }
        if (\is_scalar($value)) {
            return $value;
        }
        $list = \is_array($value) && array_is_list($value) ? $value : [];
        $items = array_values(array_filter($list, \is_scalar(...)));
        if (\in_array($operator, ['in', 'between'], true) && [] !== $items && \count($items) === \count($list)) {
            return $items;
        }
        $this->problems[] = new Message('dashboard.filter_value', '%at%: the operator "%operator%" needs a value (a list for "in", two values for "between").', ['at' => $at, 'operator' => $operator]);

        return null;
    }

    /**
     * @return list<TileValue>
     */
    private function values(mixed $data, string $at): array
    {
        $values = [];
        foreach ($this->texts($data, $at) as $text) {
            $value = TileValue::parse($text);
            if (null === $value) {
                $this->problems[] = new Message('dashboard.value', '%at%: "%value%" is no value to show: write count, or sum, avg, min or max of a field, as in sum.amount.', ['at' => $at, 'value' => $text]);
                continue;
            }
            $values[] = $value;
        }

        return $values;
    }

    /**
     * @param array<mixed> $data
     * @param list<string> $known
     */
    private function checkKeys(array $data, array $known, string $at): void
    {
        foreach (array_keys($data) as $key) {
            if (!\in_array($key, $known, true)) {
                $this->problems[] = new Message('dashboard.unknown_key', '%at%: there is no such key here; the keys are %keys%.', ['at' => ltrim($at.'.'.$key, '.'), 'keys' => implode(', ', $known)]);
            }
        }
    }

    /**
     * @param array<mixed> $data
     */
    private function text(array $data, string $key, string $at, int $max = 255): string
    {
        $value = $data[$key] ?? null;
        if (!\is_scalar($value) || \is_bool($value) || '' === trim((string) $value) || mb_strlen((string) $value) > $max) {
            $this->problems[] = new Message('dashboard.text', '%at% must be a text of 1 to %max% characters.', ['at' => ltrim($at.'.'.$key, '.'), 'max' => $max]);

            return '';
        }

        return trim((string) $value);
    }

    /**
     * @return list<string>
     */
    private function texts(mixed $data, string $at): array
    {
        $list = \is_array($data) && array_is_list($data) ? $data : [];
        $texts = array_values(array_filter($list, static fn (mixed $text): bool => \is_string($text) && '' !== trim($text)));
        if ([] === $texts || \count($texts) !== \count($list) || \count($texts) > self::MAX_COLUMNS || \count($texts) !== \count(array_unique($texts))) {
            $this->problems[] = new Message('dashboard.texts', '%at% must be a list of 1 to %max% different names.', ['at' => $at, 'max' => self::MAX_COLUMNS]);

            return [];
        }

        return $texts;
    }

    /**
     * @param array<mixed> $data
     */
    private function number(array $data, string $key, string $at, int $max, int $default): int
    {
        $value = $data[$key] ?? $default;
        if (!\is_int($value) || $value < 1 || $value > $max) {
            $this->problems[] = new Message('dashboard.number', '%at% must be a whole number from 1 to %max%.', ['at' => $at.'.'.$key, 'max' => $max]);

            return $default;
        }

        return $value;
    }

    /**
     * @param list<string> $choices
     */
    private function oneOf(string $at, array $choices): void
    {
        $this->problems[] = new Message('dashboard.one_of', '%at% must be one of: %choices%.', ['at' => $at, 'choices' => implode(', ', $choices)]);
    }

    private static function notAMap(): Message
    {
        return new Message('dashboard.not_a_map', 'A dashboard is written as keys and values: label, tiles…');
    }
}
