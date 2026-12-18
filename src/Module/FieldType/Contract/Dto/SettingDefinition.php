<?php

declare(strict_types=1);

namespace App\Module\FieldType\Contract\Dto;

/**
 * Framework-free description of one setting of a field type, for editors such as the
 * admin UI. The rules themselves stay in FieldTypeInterface::validateSettings().
 */
final readonly class SettingDefinition
{
    /**
     * @param array<string, mixed> $options    "choices" (array<string, string>, value => label) for SettingKind::Choice;
     *                                         "min" / "max" (int) for SettingKind::Integer;
     *                                         "example" (list<string>) for SettingKind::StringList, the
     *                                         placeholder of its editor: a few values of the right shape
     * @param bool                 $fixed      the setting shapes the column (or the foreign key): it cannot
     *                                         change once the field exists
     * @param bool                 $validation the setting decides which values are accepted (a length, a
     *                                         pattern, bounds): the admin shows it under Validation
     */
    public function __construct(
        public string $key,
        public SettingKind $kind,
        public string $label,
        public ?string $help = null,
        public bool $required = false,
        public array $options = [],
        public bool $fixed = false,
        public bool $validation = false,
    ) {
    }
}
