<?php

declare(strict_types=1);

namespace App\Module\FieldType\Contract;

use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Shared\Message\Message;

/**
 * A formula tried before it is saved, for the admin's "Check": what is wrong with it, or the
 * values it gives for the first records of its object.
 */
interface FormulaPreviewInterface
{
    public const int RECORDS = 3;

    /**
     * @param string               $fieldName the formula's field, new or existing (its own value is not read)
     * @param array<string, mixed> $settings  its settings as typed
     *
     * @return array{errors: list<Message>, values: list<string|null>}
     */
    public function preview(ObjectDefinitionDto $object, string $fieldName, array $settings): array;
}
