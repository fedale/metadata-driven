<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract;

use App\Shared\Message\Message;

/**
 * Port implemented by a module that finds one record by the value of a unique field (a portal's
 * sign-in, a workflow matching a record): the field stays unique while it does.
 *
 * Implementations are tagged "app.unique_field_dependent" automatically (config/services.yaml).
 */
interface UniqueFieldDependentInterface
{
    /**
     * @return list<string|Message> one line per use, naming the place for the admin to fix
     */
    public function usesOfUniqueField(string $objectName, string $fieldName): array;
}
