<?php

declare(strict_types=1);

namespace App\Module\Metadata\Application\Command;

use App\Module\Metadata\Contract\Dto\FieldRestriction;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class RestrictFieldCommand
{
    /**
     * @param FieldRestriction|null $restriction null lifts it: the field follows its object's rights
     */
    public function __construct(
        #[Assert\NotBlank]
        public string $objectName,
        #[Assert\NotBlank]
        public string $fieldName,
        public ?FieldRestriction $restriction,
    ) {
    }
}
