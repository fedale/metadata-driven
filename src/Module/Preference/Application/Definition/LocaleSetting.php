<?php

declare(strict_types=1);

namespace App\Module\Preference\Application\Definition;

use App\Module\Preference\Contract\Preference;
use App\Module\Preference\Contract\PreferencesInterface;
use Fedale\SettingBundle\Scoped\AbstractSettingDefinition;
use Fedale\SettingBundle\Scoped\Scope;
use Fedale\SettingBundle\Scoped\SettingType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The language of a workspace (its tenant) or of the system (tenant 0): one of the enabled locales.
 * A locale no longer enabled is skipped by the resolver: the level inherits again.
 */
final class LocaleSetting extends AbstractSettingDefinition
{
    /**
     * @param list<string> $enabledLocales
     */
    public function __construct(
        #[Autowire('%kernel.enabled_locales%')]
        private readonly array $enabledLocales,
    ) {
    }

    public function namespace(): string
    {
        return PreferencesInterface::NAMESPACE;
    }

    public function key(): string
    {
        return Preference::Locale->value;
    }

    public function type(): SettingType
    {
        return SettingType::Enum;
    }

    public function label(): string
    {
        return 'preference.locale';
    }

    public function supportsScope(Scope $scope): bool
    {
        return $scope->isGlobal();
    }

    public function choices(?Scope $scope): array
    {
        $choices = [];
        foreach ($this->enabledLocales as $locale) {
            $choices[$locale] = $locale;
        }

        return $choices + ['preference.auto' => PreferencesInterface::AUTO];
    }
}
