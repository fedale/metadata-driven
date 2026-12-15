<?php

declare(strict_types=1);

namespace App\Module\Access\Contract\Policy;

use App\Module\Access\Contract\RecordAction;

/**
 * The parts of a record policy, and those each action has (the plan's decision 4): the rows for
 * every action but create, which has no row yet; the fields for those reading or writing values;
 * validation and presets for writes.
 */
enum PolicyPart: string
{
    case ItemRule = 'item_rule';
    case Fields = 'fields';
    case Validation = 'validation';
    case Presets = 'presets';

    /**
     * @return list<self>
     */
    public static function of(RecordAction $action): array
    {
        return match ($action) {
            RecordAction::Read => [self::ItemRule, self::Fields],
            RecordAction::Create => [self::Fields, self::Validation, self::Presets],
            RecordAction::Update => [self::ItemRule, self::Fields, self::Validation, self::Presets],
            RecordAction::Delete, RecordAction::Share => [self::ItemRule],
        };
    }
}
