<?php

declare(strict_types=1);

namespace App\Module\Preference\UI\Console;

use App\Module\Preference\Application\Branding\InvalidBranding;
use App\Module\Preference\Application\Branding\WorkspaceBranding;
use App\Module\Preference\Contract\BrandingFile;
use App\Module\Preference\Contract\HeaderHeight;
use App\Module\Preference\Contract\LayoutWidth;
use App\Module\Preference\Contract\PageStyle;
use App\Shared\SystemLog\SystemCommand;
use Fedale\SettingBundle\Exception\SettingValidationException;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Sets a part of the branding of the workspace (--workspace, else the default one): its style, its
 * colour, its note, one of its files from a path, or its layout (the pages' width, the header's
 * height). The counterpart of /admin/settings/branding and /admin/settings/layout.
 */
#[AsCommand(name: 'branding:set', description: 'Set the style, the colour, the note, a file (logo, foreground, background, favicon) or the layout (layout_width, header_height, search_threshold) of the workspace\'s branding')]
#[SystemCommand]
final class SetBrandingConsoleCommand
{
    public function __construct(private readonly WorkspaceBranding $branding)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('What to set: style, color, note, logo, foreground, background, favicon, layout_width, header_height or search_threshold')] string $part,
        #[Argument('A style (standard, corporate, editorial, soft, studio, ledger), a colour (#6644ff), the note\'s Markdown, the path of the file, a width (narrow, standard, wide, full), a height (compact, standard, tall) or a number (search_threshold, 0 to 1000)')] string $value,
    ): int {
        try {
            $file = BrandingFile::tryFrom($part);
            match (true) {
                'style' === $part => $this->branding->changeStyle(
                    PageStyle::tryFrom($value) ?? throw new \InvalidArgumentException(\sprintf('Unknown style "%s": standard, corporate, editorial, soft, studio or ledger.', $value)),
                ),
                'color' === $part => $this->branding->changeColor($value),
                'note' === $part => $this->branding->changeNote($value),
                null !== $file => is_file($value) ? $this->branding->changeFile($file, $value) : throw new \InvalidArgumentException(\sprintf('No file "%s".', $value)),
                'layout_width' === $part => $this->branding->changeLayout(
                    LayoutWidth::tryFrom($value) ?? throw new \InvalidArgumentException(\sprintf('Unknown width "%s": narrow, standard, wide or full.', $value)),
                    $this->branding->current()->headerHeight,
                ),
                'header_height' === $part => $this->branding->changeLayout(
                    $this->branding->current()->layoutWidth,
                    HeaderHeight::tryFrom($value) ?? throw new \InvalidArgumentException(\sprintf('Unknown height "%s": compact, standard or tall.', $value)),
                ),
                'search_threshold' === $part => $this->branding->changeSearchThreshold(
                    ctype_digit($value) ? (int) $value : throw new \InvalidArgumentException(\sprintf('"%s" is not a number of 0 or more.', $value)),
                ),
                default => throw new \InvalidArgumentException(\sprintf('Unknown part "%s": style, color, note, logo, foreground, background, favicon, layout_width, header_height or search_threshold.', $part)),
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
