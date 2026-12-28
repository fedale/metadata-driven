<?php

declare(strict_types=1);

namespace App\Module\Messaging\Domain\Exception;

/**
 * No such conversation, or message, for who asks: someone else's is told apart from an unknown one
 * nowhere.
 */
final class ConversationNotFound extends \DomainException
{
}
