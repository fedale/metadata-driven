<?php

declare(strict_types=1);

namespace App\Module\Block\Application;

use App\Module\Block\Contract\TargetKind;
use App\Module\Block\Domain\Exception\InvalidBlock;
use App\Module\Block\Domain\Model\BlockDefinition;
use App\Module\Block\Domain\Model\BlockItem;
use App\Module\Block\Domain\Model\BlockType;
use App\Shared\Message\Message;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads a block's YAML (docs/admin.md, "Blocks") into its definition, or tells everything wrong with
 * its shape at once. Whether what it names exists is BlockCheck's to tell.
 *
 * A problem names its place by keys and positions, from 1: "items.2.label".
 */
final class BlockYaml
{
    public const int MAX_ITEMS = 50;
    public const int MAX_LABEL_LENGTH = 100;
    public const int MAX_TEXT_LENGTH = 5000;
    public const int MAX_ADDRESS_LENGTH = 2000;
    private const int MAX_VISIBLE_TO = 20;

    /** @var list<Message> */
    private array $problems = [];

    private function __construct()
    {
    }

    /**
     * @throws InvalidBlock
     */
    public static function definition(string $source): BlockDefinition
    {
        try {
            $data = self::parse($source);
        } catch (ParseException $e) {
            throw new InvalidBlock([new Message('block.not_yaml', 'The YAML can\'t be read: %error%', ['error' => $e->getMessage()])]);
        }
        $reader = new self();
        $definition = $reader->read($data);
        if ([] !== $reader->problems) {
            throw new InvalidBlock($reader->problems);
        }

        return $definition;
    }

    /**
     * @throws ParseException
     */
    public static function parse(string $source): mixed
    {
        return Yaml::parse($source);
    }

    /**
     * @param array<mixed> $data
     */
    public static function dump(array $data): string
    {
        return Yaml::dump($data, 2, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
    }

    private function read(mixed $data): BlockDefinition
    {
        $data = \is_array($data) ? $data : [];
        $type = \is_string($data['type'] ?? null) ? BlockType::tryFrom($data['type']) : null;
        if (null === $type) {
            $this->problems[] = new Message('block.type', 'A block is written as keys and values, and its "type" is one of: %types%.', ['types' => implode(', ', array_column(BlockType::cases(), 'value'))]);

            return new BlockDefinition(BlockType::Menu, '');
        }
        $this->checkKeys($data, ['type', 'label', 'visible_to', ...match ($type) {
            BlockType::Menu => ['folds', 'items'],
            BlockType::Text => ['text'],
            BlockType::Tile => ['dashboard', 'tile'],
        }], '');
        $label = $this->text($data, 'label', '', self::MAX_LABEL_LENGTH);
        $visibleTo = $this->visibleTo($data, '');
        if (BlockType::Text === $type) {
            return new BlockDefinition($type, $label, $visibleTo, text: $this->text($data, 'text', '', self::MAX_TEXT_LENGTH));
        }
        if (BlockType::Tile === $type) {
            return new BlockDefinition($type, $label, $visibleTo, dashboard: $this->text($data, 'dashboard', '', 255), tile: $this->text($data, 'tile', '', 255));
        }

        $folds = $data['folds'] ?? false;
        if (!\is_bool($folds)) {
            $this->problems[] = new Message('block.yes_or_no', '%at% must be true or false.', ['at' => 'folds']);
            $folds = false;
        }

        return new BlockDefinition($type, $label, $visibleTo, $folds, $this->items($data['items'] ?? null));
    }

    /**
     * @return list<BlockItem>
     */
    private function items(mixed $data): array
    {
        if (!\is_array($data) || !array_is_list($data) || [] === $data || \count($data) > self::MAX_ITEMS) {
            $this->problems[] = new Message('block.items', '"items" must be a list of 1 to %max% items.', ['max' => self::MAX_ITEMS]);

            return [];
        }
        $items = [];
        $kinds = array_column(TargetKind::cases(), 'value');
        foreach ($data as $i => $item) {
            $at = 'items.'.($i + 1);
            $opens = \is_array($item) ? array_values(array_intersect($kinds, array_keys($item))) : [];
            if (!\is_array($item) || 1 !== \count($opens)) {
                $this->problems[] = new Message('block.item', '%at% must open one thing, under one of the keys: %kinds%.', ['at' => $at, 'kinds' => implode(', ', $kinds)]);
                continue;
            }
            $kind = TargetKind::from($opens[0]);
            $this->checkKeys($item, [$kind->value, 'label', 'visible_to'], $at);
            $target = $this->text($item, $kind->value, $at, TargetKind::Url === $kind ? self::MAX_ADDRESS_LENGTH : 255);
            if (TargetKind::Url === $kind && '' !== $target && !self::isWebAddress($target)) {
                $this->problems[] = new Message('block.address', '%at% must be a whole address that starts with https://.', ['at' => $at.'.url']);
            }
            if (isset($items[$kind->value.' '.$target])) {
                $this->problems[] = new Message('block.item_twice', '%at% opens the same as another item.', ['at' => $at]);
            }
            // An address has no label to take.
            $label = isset($item['label']) || TargetKind::Url === $kind ? $this->text($item, 'label', $at, self::MAX_LABEL_LENGTH) : null;
            $items[$kind->value.' '.$target] = new BlockItem($kind, $target, $label, $this->visibleTo($item, $at));
        }

        return array_values($items);
    }

    private static function isWebAddress(string $address): bool
    {
        return str_starts_with($address, 'https://') && false !== filter_var($address, \FILTER_VALIDATE_URL);
    }

    /**
     * An empty list would read as "no one" to some and "everyone" to others: refused.
     *
     * @param array<mixed> $data
     *
     * @return list<string>
     */
    private function visibleTo(array $data, string $at): array
    {
        if (!\array_key_exists('visible_to', $data)) {
            return [];
        }
        $list = \is_array($data['visible_to']) && array_is_list($data['visible_to']) ? $data['visible_to'] : [];
        $names = array_values(array_unique(array_filter($list, static fn (mixed $name): bool => \is_string($name) && '' !== $name)));
        if ([] === $names || \count($names) !== \count($list) || \count($names) > self::MAX_VISIBLE_TO) {
            $this->problems[] = new Message('block.visible_to', '%at% must be a list of 1 to %max% different roles or permissions; leave it out for everyone.', ['at' => self::place($at, 'visible_to'), 'max' => self::MAX_VISIBLE_TO]);
        }

        return $names;
    }

    /**
     * @param array<mixed> $data
     * @param list<string> $known
     */
    private function checkKeys(array $data, array $known, string $at): void
    {
        foreach (array_keys($data) as $key) {
            if (!\in_array($key, $known, true)) {
                $this->problems[] = new Message('block.unknown_key', '%at%: there is no such key here; the keys are %keys%.', ['at' => self::place($at, (string) $key), 'keys' => implode(', ', $known)]);
            }
        }
    }

    /**
     * @param array<mixed> $data
     */
    private function text(array $data, string $key, string $at, int $max): string
    {
        $value = $data[$key] ?? null;
        $text = \is_string($value) || \is_int($value) || \is_float($value) ? trim((string) $value) : '';
        if ('' === $text || mb_strlen($text) > $max) {
            $this->problems[] = new Message('block.text', '%at% must be a text of 1 to %max% characters.', ['at' => self::place($at, $key), 'max' => $max]);
        }

        return $text;
    }

    private static function place(string $at, string $key): string
    {
        return '' === $at ? $key : $at.'.'.$key;
    }
}
