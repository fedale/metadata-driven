<?php

declare(strict_types=1);

namespace App\Module\Preference\UI\Twig;

use App\Module\Preference\Application\Branding\PublicNote;
use App\Module\Preference\Contract\BrandingFile;
use App\Module\Preference\Contract\BrandingInterface;
use App\Shared\Workspace\CurrentWorkspace;
use App\Shared\Workspace\Workspaces;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Attribute\AsTwigFunction;

/**
 * The workspace's branding as the layout and the sign-in page draw it (docs/settings.md): its
 * style (null: the standard one), its colour and the text on it, the addresses of its files, its
 * note as HTML, its name, the values of its layout tokens (--md-layout-max-width,
 * --md-header-height). Everything null on the console, or for a workspace with no branding.
 */
final class BrandingView
{
    public function __construct(
        private readonly BrandingInterface $branding,
        private readonly UrlGeneratorInterface $urls,
        private readonly PublicNote $note,
        private readonly CurrentWorkspace $workspace,
        private readonly Workspaces $workspaces,
    ) {
    }

    /**
     * @return array{style: ?string, color: ?string, text_color: ?string, logo: ?string, foreground: ?string, background: ?string, favicon: ?string, note: ?string, name: ?string, layout_width: ?string, header_height: ?string}
     */
    #[AsTwigFunction('md_branding')]
    public function view(): array
    {
        $branding = $this->branding->current();
        $url = fn (BrandingFile $kind): ?string => null === ($name = $branding->file($kind)) ? null : $this->urls->generate('app_branding_file', ['kind' => $kind->value, 'name' => $name]);

        return [
            'style' => $branding->style?->value,
            'color' => $branding->color,
            'text_color' => $branding->textColor(),
            'logo' => $url(BrandingFile::Logo),
            'foreground' => $url(BrandingFile::Foreground),
            'background' => $url(BrandingFile::Background),
            'favicon' => $url(BrandingFile::Favicon),
            'note' => null === $branding->note ? null : $this->note->toHtml($branding->note),
            'name' => $this->workspace->isSelected() ? $this->workspaces->byId($this->workspace->id())?->name : null,
            'layout_width' => $branding->layoutWidth?->css(),
            'header_height' => $branding->headerHeight?->css(),
        ];
    }
}
