<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract\Exception;

use App\Shared\Message\Message;

/**
 * A change of the navigation breaks one of its rules.
 */
final class NavigationRefused extends MetadataException
{
    public static function noSection(string $id): self
    {
        return new self(new Message('metadata.navigation.no_section', 'The navigation has no section "%id%".', ['id' => $id]));
    }

    public static function noItem(string $id): self
    {
        return new self(new Message('metadata.navigation.no_item', 'The navigation has no item "%id%".', ['id' => $id]));
    }

    public static function noTarget(string $kind, string $id): self
    {
        return new self(new Message('metadata.navigation.no_target', 'There is no %kind% "%id%".', ['kind' => $kind, 'id' => $id]));
    }

    public static function formView(string $view): self
    {
        return new self(new Message('metadata.navigation.form_view', '"%view%" is a form view: a section lists records, through a grid view.', ['view' => $view]));
    }

    public static function alreadyThere(string $what, string $section): self
    {
        return new self(new Message('metadata.navigation.already_there', '"%what%" is in section "%section%" already.', ['what' => $what, 'section' => $section]));
    }

    public static function hidden(string $object): self
    {
        return new self(new Message('metadata.navigation.hidden', 'Object "%object%" is hidden from the navigation: show it first.', ['object' => $object]));
    }

    public static function inASection(string $object, string $section): self
    {
        return new self(new Message('metadata.navigation.in_a_section', 'Object "%object%" is in section "%section%": take it out first.', ['object' => $object, 'section' => $section]));
    }
}
