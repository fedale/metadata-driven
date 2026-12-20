<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Mcp;

use App\Shared\Api\ApiCaller;
use App\Shared\Mcp\McpCaller;
use App\Shared\Mcp\McpCallers;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * The caller from the security token: an ApiCaller on /mcp, the signed-in member inside
 * asAssistant().
 */
#[AsAlias(McpCallers::class)]
final class SecurityMcpCallers implements McpCallers
{
    /** The label the history gives the in-application assistant. */
    public const string ASSISTANT = 'Claude';

    /** The conversation the assistant runs the tools for, null outside asAssistant(). */
    private ?string $conversation = null;

    public function __construct(
        private readonly Security $security,
    ) {
    }

    public function current(): ?McpCaller
    {
        $user = $this->security->getUser();
        if ($user instanceof ApiCaller) {
            return new McpCaller(
                $user->writes(),
                $user->changesModel(),
                // A member's drafts are theirs whatever connects them; a key's are the key's.
                $user->personal() ? $user->getUserIdentifier() : 'key:'.$user->apiKeyId(),
                false,
                $user->apiKeyId(),
                $user->apiKeyName(),
            );
        }
        if (null !== $this->conversation && null !== $user) {
            return new McpCaller(true, true, $user->getUserIdentifier(), true, $this->conversation, self::ASSISTANT);
        }

        return null;
    }

    public function asAssistant(string $conversation, callable $run): mixed
    {
        $previous = $this->conversation;
        $this->conversation = $conversation;
        try {
            return $run();
        } finally {
            $this->conversation = $previous;
        }
    }
}
