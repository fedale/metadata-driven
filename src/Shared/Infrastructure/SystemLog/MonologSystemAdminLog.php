<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\SystemLog;

use App\Shared\SystemLog\SystemAdminLog;
use App\Shared\SystemLog\SystemAdminOutcome;
use App\Shared\Workspace\Workspace;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Writes the system admins' log on Monolog's `system_admin` channel (config/packages/monolog.yaml
 * says where the lines go). The request and the token are read per call, never kept: the service
 * lives across requests in a worker.
 */
final class MonologSystemAdminLog implements SystemAdminLog
{
    public function __construct(
        #[Target('system_admin')]
        private readonly LoggerInterface $logger,
        private readonly RequestStack $requests,
        private readonly TokenStorageInterface $tokens,
    ) {
    }

    public function record(
        string $action,
        ?Workspace $workspace = null,
        array $subject = [],
        SystemAdminOutcome $outcome = SystemAdminOutcome::Done,
        array $details = [],
    ): void {
        $request = $this->requests->getMainRequest();
        if (null !== $request) {
            $actor = $this->tokens->getToken()?->getUserIdentifier() ?? 'anonymous';
            $source = ['ip' => $request->getClientIp(), 'userAgent' => $request->headers->get('User-Agent')];
        } else {
            // A command from the shell: no one is signed in, so the operating system's user
            // and the machine say who ran it.
            $actor = 'cli';
            $source = ['osUser' => self::osUser(), 'host' => gethostname() ?: null];
        }

        $this->logger->log(
            SystemAdminOutcome::Done === $outcome ? 'notice' : 'warning',
            'System admin {actor}: {action} {outcome}{onWorkspace}',
            [
                'actor' => $actor,
                'action' => $action,
                'outcome' => $outcome->value,
                'onWorkspace' => null === $workspace ? '' : ' on '.$workspace->slug,
                'workspace' => null === $workspace ? null : ['id' => $workspace->id, 'slug' => $workspace->slug],
                'subject' => $subject,
                'details' => $details,
                'source' => $source,
            ],
        );
    }

    private static function osUser(): ?string
    {
        if (\function_exists('posix_geteuid') && \function_exists('posix_getpwuid')) {
            $user = posix_getpwuid(posix_geteuid());
            if (\is_array($user)) {
                return $user['name'];
            }
        }

        return get_current_user() ?: null;
    }
}
