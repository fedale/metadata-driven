<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Grid\Setting;

use Fedale\GridviewBundle\UiSettings\AbstractUiSetting;
use Fedale\GridviewBundle\UiSettings\GridDescriptor;
use Fedale\GridviewBundle\UiSettings\UiSettingApplierInterface;
use Fedale\SettingBundle\Scoped\SettingType;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The renderers a user may switch a record grid to, "table,card". Kept as a text: the bundle's
 * settings are single values.
 */
final class RenderersUiSetting extends AbstractUiSetting implements UiSettingApplierInterface
{
    public const string KEY = 'renderers';

    /** Every one there is; the board only where a view has one. */
    public const array ALL = ['table', 'card', 'list', 'board'];

    /** Those offered when no level says. */
    public const array STANDARD = ['table', 'board'];

    public function key(): string
    {
        return self::KEY;
    }

    public function type(): SettingType
    {
        return SettingType::String;
    }

    public function optionPath(): string
    {
        return 'display.renderer.map';
    }

    public function label(): string
    {
        return 'ui_settings.renderers.label';
    }

    public function help(): string
    {
        return 'ui_settings.renderers.help';
    }

    public function choicesFor(?GridDescriptor $grid): array
    {
        // Not a choice among them but several: the form of the application draws it (GridSettingsForm).
        return [];
    }

    public function constraints(): array
    {
        return [new Callback(static function (mixed $value, ExecutionContextInterface $context): void {
            if ([] === self::parse($value)) {
                $context->buildViolation('Choose among: {{ choices }}.')->setParameter('{{ choices }}', implode(', ', self::ALL))->addViolation();
            }
        })];
    }

    public function isApplicable(mixed $value, mixed $context): bool
    {
        return [] !== self::parse($value);
    }

    /**
     * Nothing here: which ones to map depends on the one the grid opens with, another setting.
     * RecordGridRenderers has both.
     */
    public function apply(array $options, mixed $value): array
    {
        return $options;
    }

    /**
     * @return list<string> the names, in the order of the switcher; none when one is unknown
     */
    public static function parse(mixed $value): array
    {
        $names = \is_string($value) ? array_filter(array_map(trim(...), explode(',', $value)), static fn (string $name): bool => '' !== $name) : [];

        return [] === array_diff($names, self::ALL) ? array_values(array_intersect(self::ALL, $names)) : [];
    }
}
