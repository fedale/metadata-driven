<?php

declare(strict_types=1);

namespace App\Module\Metadata\UI\Console;

use App\Module\Metadata\Application\Command\RestrictFieldCommand;
use App\Module\Metadata\Application\Handler\RestrictFieldHandler;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\Exception\MetadataException;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Restricts a field for writing, or for reading and writing, beyond its object's rights, or
 * lifts its restriction (docs/access.md, "Restricting a field").
 */
#[AsCommand(name: 'metadata:field:restrict', description: 'Restrict a field for writing or reading beyond its object\'s rights, or lift its restriction')]
final class RestrictFieldConsoleCommand
{
    use ReportsViolations;

    public function __construct(
        private readonly RestrictFieldHandler $handler,
        private readonly ValidatorInterface $validator,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Object machine name')] string $object,
        #[Argument('Field machine name')] string $field,
        #[Argument('"write" (read by all, written with its permission), "read" (read and written with its permissions) or "none"')] string $restriction,
    ): int {
        if ('none' !== $restriction && null === FieldRestriction::tryFrom($restriction)) {
            $io->error(\sprintf('The restriction is "write", "read" or "none", not "%s".', $restriction));

            return Command::INVALID;
        }
        $command = new RestrictFieldCommand($object, $field, FieldRestriction::tryFrom($restriction));
        if (!$this->isValid($this->validator, $command, $io)) {
            return Command::INVALID;
        }

        try {
            ($this->handler)($command);
        } catch (MetadataException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->success(match ($command->restriction) {
            null => \sprintf('Field "%s.%s" follows its object again.', $object, $field),
            FieldRestriction::Write => \sprintf('Field "%s.%s" is restricted for writing: field.%s.%s.write.', $object, $field, $object, $field),
            FieldRestriction::Read => \sprintf('Field "%s.%s" is restricted for reading and writing: field.%s.%s.read and .write.', $object, $field, $object, $field),
        });

        return Command::SUCCESS;
    }
}
