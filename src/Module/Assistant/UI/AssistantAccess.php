<?php

declare(strict_types=1);

namespace App\Module\Assistant\UI;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Assistant\Application\AssistantSwitch;
use App\Module\Assistant\Application\ClaudeModel;
use App\Shared\Api\ApiCaller;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Who may talk to the assistant: a member signed in to the pages, holding assistant.use, in a
 * workspace whose admin turned it on, on an installation with a key to the Claude API.
 */
final readonly class AssistantAccess
{
    public function __construct(
        private AssistantSwitch $switch,
        private ClaudeModel $model,
        private AccessCheckerInterface $access,
        private Security $security,
    ) {
    }

    /** Turned on, and able to answer. */
    public function offered(): bool
    {
        return $this->model->configured() && $this->switch->enabled();
    }

    /** The member in the pages may use it. */
    public function available(): bool
    {
        $user = $this->security->getUser();

        return null !== $user && !$user instanceof ApiCaller && $this->offered() && $this->access->holds(Permissions::ASSISTANT);
    }

    /** The member's key to their conversations. */
    public function owner(): string
    {
        return $this->security->getUser()?->getUserIdentifier() ?? throw new \LogicException('No member is signed in.');
    }
}
