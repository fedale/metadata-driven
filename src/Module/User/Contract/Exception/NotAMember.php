<?php

declare(strict_types=1);

namespace App\Module\User\Contract\Exception;

use App\Shared\Message\Message;

final class NotAMember extends UserException
{
    public function __construct(public readonly string $email)
    {
        parent::__construct(new Message('user.not_a_member', '%email% is no active member of this workspace.', ['email' => $email]));
    }
}
