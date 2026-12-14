<?php

declare(strict_types=1);

namespace App\Module\Preference\Application\Branding;

use App\Module\Preference\Contract\BrandingFile;
use App\Module\Preference\Contract\BrandingInterface;
use App\Module\Preference\Contract\Dto\Branding;
use App\Module\Preference\Contract\HeaderHeight;
use App\Module\Preference\Contract\LayoutWidth;
use App\Module\Preference\Contract\PageStyle;
use App\Shared\Workspace\CurrentWorkspace;
use Fedale\SettingBundle\Contract\TenantProviderInterface;
use Fedale\SettingBundle\Manager\SettingsManager;
use Fedale\SettingBundle\Scoped\Scope;
use Fedale\SettingBundle\Scoped\ScopedSettingsResolver;
use Fedale\SettingBundle\Scoped\ScopedSettingsWriter;

/**
 * The branding of the current workspace: fedale/setting-bundle's scoped settings at the global
 * scope of its tenant, read without the bundle's fallback to tenant 0 (the system has no branding),
 * and its files in BrandingFiles.
 */
final class WorkspaceBranding implements BrandingInterface
{
    public function __construct(
        private readonly ScopedSettingsResolver $resolver,
        private readonly ScopedSettingsWriter $writer,
        private readonly TenantProviderInterface $tenants,
        private readonly CurrentWorkspace $workspace,
        private readonly BrandingFiles $files,
    ) {
    }

    public function current(): Branding
    {
        $tenant = $this->tenants->getCurrentTenantId();
        if (SettingsManager::GLOBAL_TENANT === $tenant) {
            return new Branding();
        }
        $values = $this->resolver->values(self::NAMESPACE, Scope::global(), $tenant);
        $files = [];
        foreach (BrandingFile::cases() as $kind) {
            if (\is_string($values[$kind->value] ?? null)) {
                $files[$kind->value] = $values[$kind->value];
            }
        }

        return new Branding(
            \is_string($values['color'] ?? null) ? $values['color'] : null,
            $files,
            \is_string($values['note'] ?? null) && '' !== trim($values['note']) ? $values['note'] : null,
            \is_string($values['layout_width'] ?? null) ? LayoutWidth::tryFrom($values['layout_width']) : null,
            \is_string($values['header_height'] ?? null) ? HeaderHeight::tryFrom($values['header_height']) : null,
            \is_int($values['search_threshold'] ?? null) ? $values['search_threshold'] : null,
            \is_string($values['style'] ?? null) ? PageStyle::tryFrom($values['style']) : null,
        );
    }

    /**
     * The pages' width and the header's height; the standard ones, or null, are kept as none, so
     * the workspace follows the application's defaults.
     */
    public function changeLayout(?LayoutWidth $width, ?HeaderHeight $height): void
    {
        $this->save([
            'layout_width' => LayoutWidth::Standard === $width ? null : $width?->value,
            'header_height' => HeaderHeight::Standard === $height ? null : $height?->value,
        ]);
    }

    /**
     * From how many objects (or forms) the Records pages show a search box; the default, or null,
     * is kept as none.
     */
    public function changeSearchThreshold(?int $threshold): void
    {
        $this->save(['search_threshold' => Branding::DEFAULT_SEARCH_THRESHOLD === $threshold ? null : $threshold]);
    }

    /**
     * The style of the pages (palette and typeface); the standard one, or null, is kept as none.
     */
    public function changeStyle(?PageStyle $style): void
    {
        $this->save(['style' => PageStyle::Standard === $style ? null : $style?->value]);
    }

    /**
     * @param string|null $color #rrggbb; null: none, the application's
     */
    public function changeColor(?string $color): void
    {
        $this->save(['color' => null === $color ? null : strtolower($color)]);
    }

    public function changeNote(?string $note): void
    {
        $note = null === $note ? null : trim($note);
        $this->save(['note' => '' === $note ? null : $note]);
    }

    /**
     * Stores an uploaded file as the workspace's, in place of the one it had.
     *
     * @throws InvalidBranding
     */
    public function changeFile(BrandingFile $kind, string $path): void
    {
        $before = $this->current()->file($kind);
        $name = $this->files->store($this->workspaceId(), $kind, $path);
        $this->save([$kind->value => $name]);
        if (null !== $before && $before !== $name) {
            $this->files->delete($this->workspaceId(), $kind, $before);
        }
    }

    public function removeFile(BrandingFile $kind): void
    {
        $before = $this->current()->file($kind);
        if (null === $before) {
            return;
        }
        $this->save([$kind->value => null]);
        $this->files->delete($this->workspaceId(), $kind, $before);
    }

    /**
     * The bytes of the workspace's file of this kind, if it is the one named: the old ones are
     * not served.
     */
    public function read(BrandingFile $kind, string $name): ?string
    {
        if ($this->current()->file($kind) !== $name) {
            return null;
        }

        return $this->files->read($this->workspaceId(), $kind, $name);
    }

    /**
     * @param array<string, string|int|null> $values
     */
    private function save(array $values): void
    {
        $tenant = $this->tenants->getCurrentTenantId();
        if (SettingsManager::GLOBAL_TENANT === $tenant) {
            throw InvalidBranding::noWorkspace();
        }
        $this->writer->save(self::NAMESPACE, Scope::global(), $values, $tenant);
    }

    private function workspaceId(): string
    {
        return $this->workspace->isSelected() ? strtolower($this->workspace->id()) : throw InvalidBranding::noWorkspace();
    }
}
