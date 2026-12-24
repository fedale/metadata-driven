<?php

declare(strict_types=1);

namespace App\Module\Metadata\UI\Console;

use App\Module\Metadata\Application\Command\ChangeFieldRulesCommand;
use App\Module\Metadata\Application\Handler\ChangeFieldRulesHandler;
use App\Module\Metadata\Contract\Exception\MetadataException;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Makes an existing field required or unique, or no longer (docs/field-types.md, "Changing the
 * rules").
 */
#[AsCommand(name: 'metadata:field:rules', description: 'Make an existing field required or unique, or no longer')]
final class ChangeFieldRulesConsoleCommand
{
    use ReportsViolations;

    public function __construct(
        private readonly ChangeFieldRulesHandler $handler,
        private readonly ValidatorInterface $validator,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Object machine name')] string $object,
        #[Argument('Field machine name')] string $field,
        #[Option('Must be filled in, or no longer; left as it is when not given')] ?bool $required = null,
        #[Option('No two records share a value, or no longer; left as it is when not given')] ?bool $unique = null,
    ): int {
        if (null === $required && null === $unique) {
            $io->error('Say what to change: --required or --no-required, --unique or --no-unique.');

            return Command::INVALID;
        }
        $command = new ChangeFieldRulesCommand($object, $field, $required, $unique);
        if (!$this->isValid($this->validator, $command, $io)) {
            return Command::INVALID;
        }

        try {
            ($this->handler)($command);
        } catch (MetadataException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->success(\sprintf('Field "%s.%s" is %s.', $object, $field, implode(' and ', array_filter([
            null === $required ? null : ($required ? 'required' : 'not required'),
            null === $unique ? null : ($unique ? 'unique' : 'not unique'),
        ]))));

        return Command::SUCCESS;
    }
}
