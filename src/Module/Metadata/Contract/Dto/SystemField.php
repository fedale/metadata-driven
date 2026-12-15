<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract\Dto;

/**
 * The fields every object gets when it is made: Yes / No flags, true by default, the system's
 * (FieldDefinitionDto::$isSystem). Unlike the system columns (id, created_at...) they are fields:
 * forms, grids, conditions, workflows and the API use them as any other. They cannot be renamed,
 * archived nor restricted; their label and settings can change.
 *
 * Creating a Yes / No field of one of these names takes over the system field (its label and
 * settings) instead of refusing it: packages and scripts written before these fields existed
 * keep working.
 */
enum SystemField: string
{
    case Active = 'active';
    case Listed = 'listed';
    case Visible = 'visible';

    /** The field type of every system field. */
    public const string TYPE = 'boolean';

    /**
     * The label a system field starts with, before any translation.
     */
    public function label(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::Listed => 'Listed',
            self::Visible => 'Visible',
        };
    }

    /**
     * The settings a system field starts with: checked by default.
     *
     * @return array{default: true, display: string}
     */
    public static function settings(): array
    {
        return ['default' => true, 'display' => 'checkbox'];
    }

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_map(static fn (self $field): string => $field->value, self::cases());
    }
}
