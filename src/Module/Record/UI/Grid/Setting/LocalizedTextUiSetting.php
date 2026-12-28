<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Grid\Setting;

use Fedale\GridviewBundle\UiSettings\AbstractUiSetting;
use Fedale\GridviewBundle\UiSettings\GridDescriptor;
use Fedale\GridviewBundle\UiSettings\UiSettingApplierInterface;
use Fedale\SettingBundle\Scoped\SettingType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A text of the record grids, one per language, kept as JSON: {"en":"Nothing here","it":"..."}.
 * All of a level's languages are one value, so a level never mixes its texts with those of another.
 */
abstract class LocalizedTextUiSetting extends AbstractUiSetting implements UiSettingApplierInterface
{
    public const int MAX_LENGTH = 200;

    /**
     * @param list<string> $locales
     */
    public function __construct(
        private readonly TranslatorInterface $translator,
        #[Autowire('%kernel.enabled_locales%')]
        private readonly array $locales,
        #[Autowire('%kernel.default_locale%')]
        private readonly string $defaultLocale,
    ) {
    }

    /** The name of the option under "display". */
    abstract protected function option(): string;

    public function type(): SettingType
    {
        return SettingType::String;
    }

    public function optionPath(): string
    {
        return 'display.'.$this->option();
    }

    public function label(): string
    {
        return \sprintf('ui_settings.%s.label', $this->key());
    }

    public function help(): string
    {
        return \sprintf('ui_settings.%s.help', $this->key());
    }

    public function choicesFor(?GridDescriptor $grid): array
    {
        return [];
    }

    public function constraints(): array
    {
        return [new Callback(function (mixed $value, ExecutionContextInterface $context): void {
            $texts = \is_string($value) ? json_decode($value, true) : null;
            if (!\is_array($texts) || [] === $texts || [] !== array_diff(array_keys($texts), $this->locales) || $texts !== array_filter($texts, static fn (mixed $text): bool => \is_string($text) && '' !== trim($text) && mb_strlen($text) <= self::MAX_LENGTH)) {
                $context->buildViolation('Write a text of up to {{ max }} characters per language ({{ locales }}).')
                    ->setParameter('{{ max }}', (string) self::MAX_LENGTH)
                    ->setParameter('{{ locales }}', implode(', ', $this->locales))
                    ->addViolation();
            }
        })];
    }

    public function isApplicable(mixed $value, mixed $context): bool
    {
        return null !== $this->text($value, $this->translator->getLocale());
    }

    public function apply(array $options, mixed $value): array
    {
        $display = \is_array($options['display'] ?? null) ? $options['display'] : [];
        $display[$this->option()] = $this->text($value, $this->translator->getLocale());
        $options['display'] = $display;

        return $options;
    }

    /** In a language, else in the default one, else in any. */
    public function text(mixed $value, string $locale): ?string
    {
        $texts = self::parse($value);

        return $texts[$locale] ?? $texts[$this->defaultLocale] ?? (array_values($texts)[0] ?? null);
    }

    /**
     * @return array<string, string> locale => text
     */
    public static function parse(mixed $value): array
    {
        $texts = \is_string($value) ? json_decode($value, true) : null;
        $kept = [];
        foreach (\is_array($texts) ? $texts : [] as $locale => $text) {
            if (\is_string($text) && '' !== trim($text)) {
                $kept[(string) $locale] = $text;
            }
        }

        return $kept;
    }
}
