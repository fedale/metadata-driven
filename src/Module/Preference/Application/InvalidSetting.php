<?php

declare(strict_types=1);

namespace App\Module\Preference\Application;

use App\Shared\Message\Message;

/**
 * A setting refused on the console's page of every stored setting. Its message is the English
 * text; $text is the same as a Message, shown in the user's language (keys under "setting." in
 * translations/errors.<locale>.yaml).
 */
final class InvalidSetting extends \DomainException
{
    public function __construct(public readonly Message $text, ?\Throwable $previous = null)
    {
        parent::__construct((string) $text, 0, $previous);
    }
}
