<?php

declare(strict_types=1);

namespace App\Module\Preference\Application\Branding;

use App\Module\Preference\Contract\BrandingInterface;
use Fedale\SettingBundle\Scoped\AbstractSettingDefinition;
use Fedale\SettingBundle\Scoped\Scope;
use Fedale\SettingBundle\Scoped\SettingType;

/**
 * A setting of a workspace's branding: a string at the global scope of the workspace's tenant
 * (WorkspaceBranding never writes the system's, tenant 0, nor reads it).
 */
abstract class BrandingSetting extends AbstractSettingDefinition
{
    public function namespace(): string
    {
        return BrandingInterface::NAMESPACE;
    }

    public function type(): SettingType
    {
        return SettingType::String;
    }

    public function label(): string
    {
        return 'branding.'.$this->key();
    }

    public function supportsScope(Scope $scope): bool
    {
        return $scope->isGlobal();
    }
}
