<?php

declare(strict_types=1);

namespace App\Module\Preference\UI\Console;

use App\Module\Preference\Application\Branding\InvalidBranding;
use App\Module\Preference\Application\Branding\WorkspaceBranding;
use App\Module\Preference\Contract\BrandingFile;
use App\Shared\SystemLog\SystemCommand;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Removes a part of the branding of the workspace (--workspace, else the default one): the
 * application's own look comes back for it (for the style, the layout_width and the header_height,
 * the standard ones; for the search_threshold, the default).
 */
#[AsCommand(name: 'branding:clear', description: 'Remove the style, the colour, the note, a file or a layout setting of the workspace\'s branding')]
#[SystemCommand]
final class ClearBrandingConsoleCommand
{
    public function __construct(private readonly WorkspaceBranding $branding)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('What to remove: style, color, note, logo, foreground, background, favicon, layout_width, header_height or search_threshold')] string $part,
    ): int {
        try {
            $file = BrandingFile::tryFrom($part);
            match (true) {
                'style' === $part => $this->branding->changeStyle(null),
                'color' === $part => $this->branding->changeColor(null),
                'note' === $part => $this->branding->changeNote(null),
                null !== $file => $this->branding->removeFile($file),
                'layout_width' === $part => $this->branding->changeLayout(null, $this->branding->current()->headerHeight),
                'header_height' === $part => $this->branding->changeLayout($this->branding->current()->layoutWidth, null),
                'search_threshold' === $part => $this->branding->changeSearchThreshold(null),
                default => throw new \InvalidArgumentException(\sprintf('Unknown part "%s": style, color, note, logo, foreground, background, favicon, layout_width, header_height or search_threshold.', $part)),
            };
        } catch (InvalidBranding|\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }
        $io->success(\sprintf('The %s of the branding is removed.', $part));

        return Command::SUCCESS;
    }
}
