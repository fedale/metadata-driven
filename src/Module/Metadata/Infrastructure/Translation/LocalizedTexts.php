<?php

declare(strict_types=1);

namespace App\Module\Metadata\Infrastructure\Translation;

use App\Module\Metadata\Contract\LocalizedTextsInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\LocaleAwareInterface;

/**
 * The language follows the request (LocaleAwareInterface), as LocalizedMetadataRegistry's.
 */
#[AsAlias(LocalizedTextsInterface::class)]
final class LocalizedTexts implements LocalizedTextsInterface, LocaleAwareInterface
{
    private string $locale;

    public function __construct(
        private readonly TranslationCatalog $catalog,
        #[Autowire('%kernel.default_locale%')]
        string $defaultLocale,
    ) {
        $this->locale = $defaultLocale;
    }

    public function text(string $key, string $default): string
    {
        return $this->catalog->textsOf($this->locale)[$key] ?? $default;
    }

    public function setLocale(string $locale): void
    {
        $this->locale = $locale;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }
}
