<?php

declare(strict_types=1);

namespace App\Module\Preference\UI\Console;

use App\Module\Preference\Application\Branding\InvalidBranding;
use App\Module\Preference\Application\Branding\WorkspaceBranding;
use App\Module\Preference\Contract\BrandingFile;
use App\Shared\SystemLog\SystemCommand;
use Fedale\SettingBundle\Exception\SettingValidationException;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Sets a part of the branding of the workspace (--workspace, else the default one): its colour, its
 * note, or one of its files from a path. The counterpart of /admin/settings, "Branding".
 */
#[AsCommand(name: 'branding:set', description: 'Set the colour, the note or a file (logo, foreground, background, favicon) of the workspace\'s branding')]
#[SystemCommand]
final class SetBrandingConsoleCommand
{
    public function __construct(private readonly WorkspaceBranding $branding)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('What to set: color, note, logo, foreground, background or favicon')] string $part,
        #[Argument('A colour (#6644ff), the note\'s Markdown, or the path of the file')] string $value,
    ): int {
        try {
            $file = BrandingFile::tryFrom($part);
            match (true) {
                'color' === $part => $this->branding->changeColor($value),
                'note' === $part => $this->branding->changeNote($value),
                null !== $file => is_file($value) ? $this->branding->changeFile($file, $value) : throw new \InvalidArgumentException(\sprintf('No file "%s".', $value)),
                default => throw new \InvalidArgumentException(\sprintf('Unknown part "%s": color, note, logo, foreground, background or favicon.', $part)),
            };
        } catch (InvalidBranding|\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        } catch (SettingValidationException $e) {
            $io->error(\sprintf('"%s" is not a valid %s: %s', $value, $part, implode(' ', $e->getViolationMessages())));

            return Command::INVALID;
        }
        $io->success(\sprintf('The %s of the branding is set.', $part));

        return Command::SUCCESS;
    }
}
