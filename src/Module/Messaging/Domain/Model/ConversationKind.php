<?php

declare(strict_types=1);

namespace App\Module\Messaging\Domain\Model;

enum ConversationKind: string
{
    /** Between two members: one conversation for each pair, whoever writes first. */
    case Direct = 'direct';
    /** Between several, with a name; members come and go. */
    case Group = 'group';
}
