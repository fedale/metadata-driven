<?php

declare(strict_types=1);

namespace App\Module\Metadata\Application\Command;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ChangeFieldRulesCommand
{
    /**
     * @param bool|null $required whether the field must be filled in; null leaves it as it is
     * @param bool|null $unique   whether two records may not share a value of it; null leaves it as it is
     */
    public function __construct(
        #[Assert\NotBlank]
        public string $objectName,
        #[Assert\NotBlank]
        public string $fieldName,
        public ?bool $required = null,
        public ?bool $unique = null,
    ) {
    }
}
