<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Uninstall;

use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;

/**
 * What the instance has of what an installed package created, under the names it has now.
 *
 * @internal used by PackageUninstaller
 */
final readonly class OwnedItems
{
    /**
     * @param array<string, ObjectDefinitionDto> $objects    by name, archived ones included
     * @param array<string, string>              $objectIds  id here => id in the package
     * @param array<string, string>              $fieldIds   id here => id in the package
     * @param list<string>                       $forms      by name
     * @param array<string, string>              $workflows  id here => name
     * @param array<string, string>              $dashboards id here => name
     * @param array<string, string>              $blocks     id here => name
     * @param array<string, string>              $sections   id here => name
     * @param array<string, string>              $roles      name => id in the package
     */
    public function __construct(
        public array $objects,
        public array $objectIds,
        public array $fieldIds,
        public array $forms,
        public array $workflows,
        public array $dashboards,
        public array $blocks,
        public array $sections,
        public array $roles,
    ) {
    }
}
