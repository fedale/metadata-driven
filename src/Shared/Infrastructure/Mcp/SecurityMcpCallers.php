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
    /** The conversation the assistant runs the tools for and its model, null outside asAssistant(). */
    private ?string $conversation = null;

    private string $label = '';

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
                $user->readsMessages(),
                $user->writesMessages(),
            );
        }
        if (null !== $this->conversation && null !== $user) {
            return new McpCaller(true, true, $user->getUserIdentifier(), true, $this->conversation, $this->label, false, true);
        }

        return null;
    }

    public function asAssistant(string $conversation, string $label, callable $run): mixed
    {
        [$previous, $previousLabel] = [$this->conversation, $this->label];
        [$this->conversation, $this->label] = [$conversation, $label];
        try {
            return $run();
        } finally {
            [$this->conversation, $this->label] = [$previous, $previousLabel];
        }
    }
}
