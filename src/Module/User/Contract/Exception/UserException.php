<?php

declare(strict_types=1);

namespace App\Module\User\Contract\Exception;

use App\Shared\Message\Message;

/**
 * Base class for every error raised by the User module, safe to show to users. Its message is the
 * English text, for the logs and the console; $text is the same as a Message, which a page shows in
 * the user's language (MessageTranslator, translations/errors.<locale>.yaml, keys under "user.").
 */
abstract class UserException extends \DomainException
{
    public function __construct(
        public readonly Message $text,
        ?\Throwable $previous = null,
    ) {
        parent::__construct((string) $text, 0, $previous);
    }
}
