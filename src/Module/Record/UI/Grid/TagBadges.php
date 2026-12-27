<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Grid;

use Twig\Markup;

/**
 * The labels of a tags field as badges. Between them a text separator, hidden on screen: a
 * screen reader and the export read "Urgent, client x".
 */
final class TagBadges
{
    public static function render(mixed $value): Markup
    {
        $badges = array_map(
            static fn (string $label): string => '<span class="gv-badge">'.htmlspecialchars($label, \ENT_QUOTES).'</span>',
            \is_array($value) ? array_values(array_filter($value, \is_string(...))) : [],
        );

        return new Markup([] === $badges ? '' : '<span class="md-tags-cell">'.implode('<span class="md-tags-cell__separator">, </span>', $badges).'</span>', 'UTF-8');
    }
}
