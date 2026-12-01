<?php

declare(strict_types=1);

namespace App\Module\Preference\Application\Definition;

use App\Module\Preference\Application\PreferenceValues;
use App\Module\Preference\Contract\Preference;
use App\Module\Preference\Contract\PreferencesInterface;
use Fedale\SettingBundle\Scoped\AbstractSettingDefinition;
use Fedale\SettingBundle\Scoped\Scope;
use Fedale\SettingBundle\Scoped\SettingType;

/**
 * A format of a workspace (its tenant) or of the system (tenant 0): one of the values the
 * preference offers (PreferenceValues), or auto. A value no longer offered (a time
 * zone renamed) is skipped by the resolver: the level inherits again.
 */
abstract class FormatSetting extends AbstractSettingDefinition
{
    public function __construct(private readonly PreferenceValues $values)
    {
    }

    abstract protected function preference(): Preference;

    public function namespace(): string
    {
        return PreferencesInterface::NAMESPACE;
    }

    public function key(): string
    {
        return $this->preference()->value;
    }

    public function type(): SettingType
    {
        return SettingType::Enum;
    }

    public function label(): string
    {
        return 'preference.'.$this->preference()->value;
    }

    public function supportsScope(Scope $scope): bool
    {
        return $scope->isGlobal();
    }

    public function choices(?Scope $scope): array
    {
        $values = [...$this->values->of($this->preference()), PreferencesInterface::AUTO];

        return array_combine($values, $values);
    }
}
