<?php

declare(strict_types=1);

namespace App\Module\User\Application\Session;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Signing sessions out: their records revoked in the registry, and their "keep me signed in"
 * tokens deleted, so that neither the session nor its cookie signs in again.
 */
final class UserSessions
{
    public function __construct(
        private readonly SessionRegistry $registry,
        private readonly RememberMeTokens $tokens,
        private readonly SessionPolicy $policy,
        #[Autowire(param: 'app.session.keep_days')]
        private readonly int $keepDays,
    ) {
    }

    public function revoke(string $id): void
    {
        $this->deleteTokens($this->registry->revoke($id, $this->policy->now()));
    }

    /**
     * Every session of the account, or every one but $keepId.
     */
    public function revokeAll(string $userId, ?string $keepId = null): void
    {
        $this->deleteTokens($this->registry->revokeAllExcept($userId, $keepId, $this->policy->now()));
    }

    public function revokeInWorkspace(string $userId, string $workspaceId): void
    {
        $this->deleteTokens($this->registry->revokeInWorkspace($userId, $workspaceId, $this->policy->now()));
    }

    /**
     * Deletes the records ended more than $days ago (app.session.keep_days), and the tokens of
     * the cookies that have expired.
     *
     * @return array{int, int} the records and the tokens deleted
     */
    public function collect(?int $days = null): array
    {
        $now = $this->policy->now();

        return [
            $this->registry->purge($now->modify(\sprintf('-%d days', $days ?? $this->keepDays))),
            $this->tokens->deleteUnusedSince($now->modify(\sprintf('-%d seconds', $this->policy->rememberMeLifetime()))),
        ];
    }

    /**
     * @param list<string> $series
     */
    private function deleteTokens(array $series): void
    {
        foreach ($series as $one) {
            $this->tokens->delete($one);
        }
    }
}
