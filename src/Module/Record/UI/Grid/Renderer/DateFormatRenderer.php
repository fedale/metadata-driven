<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Grid\Renderer;

use App\Module\Metadata\Contract\Dto\GridRendererOption;
use App\Module\Preference\Contract\FormatsInterface;
use App\Shared\Message\Message;

/**
 * Formats a date or a date and time with a PHP date "format" ("d/m/Y" by default): the view's
 * choice, over the user's date format. A date and time is moved to the user's time zone first; a
 * day (a value without a time) is written as it is.
 */
final class DateFormatRenderer implements CellRendererInterface
{
    private const string DEFAULT_FORMAT = 'd/m/Y';

    public function __construct(private readonly FormatsInterface $formats)
    {
    }

    public function name(): string
    {
        return 'date';
    }

    public function options(): array
    {
        return [new GridRendererOption('format', 'text', self::DEFAULT_FORMAT)];
    }

    public function optionErrors(array $options): array
    {
        $errors = array_map(static fn (string $key): Message => new Message('metadata.grid_view.renderer_option_unknown', 'unknown option "%option%" of renderer %renderer% (allowed: %allowed%).', ['option' => $key, 'renderer' => 'date', 'allowed' => 'format']), array_values(array_diff(array_keys($options), ['format'])));
        $format = $options['format'] ?? self::DEFAULT_FORMAT;
        if (!\is_string($format) || '' === trim($format) || \strlen($format) > 50) {
            $errors[] = new Message('metadata.grid_view.date_format_invalid', '"format" must be a PHP date format, e.g. "d/m/Y H:i".');
        }

        return $errors;
    }

    public function render(mixed $value, string $text, array $options): string
    {
        if (\is_string($value) && '' !== $value) {
            try {
                // "2024-03-12" is a day; "2024-03-12 14:30:00+00" a moment.
                $value = \strlen($value) > 10 ? $this->formats->current()->inZone(new \DateTimeImmutable($value)) : new \DateTimeImmutable($value);
            } catch (\Exception) {
                return htmlspecialchars($text, \ENT_QUOTES);
            }
        }
        if (!$value instanceof \DateTimeInterface) {
            return htmlspecialchars($text, \ENT_QUOTES);
        }

        return htmlspecialchars($value->format(\is_string($options['format'] ?? null) ? $options['format'] : self::DEFAULT_FORMAT), \ENT_QUOTES);
    }
}
