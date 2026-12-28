<?php

declare(strict_types=1);

namespace App\Module\Messaging\Application;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\User\Contract\Dto\Member;
use App\Module\User\Contract\UserManagerInterface;
use App\Shared\Api\ApiCaller;
use App\Shared\Workspace\CurrentWorkspace;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Who writes to whom: the members holding messages.use, on the pages, or on the API through a personal
 * token or an application they gave their messages to (docs/internal/messaging-plan.md, decision 11).
 */
final class MessagingAccess implements ResetInterface
{
    /** @var array<string, string> email => user id, for the request: asked by every query */
    private array $ids = [];

    public function __construct(
        private readonly AccessCheckerInterface $access,
        private readonly UserManagerInterface $users,
        private readonly CurrentWorkspace $workspace,
        private readonly Security $security,
    ) {
    }

    public function available(): bool
    {
        $user = $this->security->getUser();

        return null !== $user && (!$user instanceof ApiCaller || $user->readsMessages()) && $this->workspace->isSelected() && $this->access->holds(Permissions::MESSAGES);
    }

    /** Whether what the messages name may be told: an application given the messages alone doesn't read the records. */
    public function readsRecords(): bool
    {
        $user = $this->security->getUser();

        return !$user instanceof ApiCaller || $user->reads();
    }

    /**
     * The id of who is signed in.
     *
     * @throws AccessDeniedException they may not use the messages
     */
    public function me(): string
    {
        $user = $this->security->getUser();
        if (null === $user || !$this->available()) {
            throw new AccessDeniedException('The messages take the permission messages.use.');
        }

        $email = $user->getUserIdentifier();

        return $this->ids[$email] ??= $this->users->profile($email)->userId ?? throw new AccessDeniedException('No account is signed in.');
    }

    public function reset(): void
    {
        $this->ids = [];
    }

    /**
     * Whom one may write to: the other members holding messages.use, their accounts active.
     *
     * @return array<string, Member> by user id, by name
     */
    public function others(): array
    {
        $me = $this->me();
        $others = [];
        foreach ($this->users->members($this->workspace->id()) as $member) {
            if (null !== $member->userId && $me !== $member->userId && $member->active && $this->takesPart($member->email)) {
                $others[$member->userId] = $member;
            }
        }

        return $others;
    }

    /**
     * How members are called in a list: by name, with the email of those who share it.
     *
     * @param array<string, Member> $members
     *
     * @return array<string, string> the same keys => name
     */
    public static function names(array $members): array
    {
        $same = array_count_values(array_map(static fn (Member $member): string => $member->displayName, $members));

        return array_map(static fn (Member $member): string => $member->displayName.($same[$member->displayName] > 1 ? ' ('.$member->email.')' : ''), $members);
    }

    /** Whether a member may read the messages sent to them. */
    public function takesPart(string $email): bool
    {
        return $this->access->userHolds($email, Permissions::MESSAGES);
    }
}
