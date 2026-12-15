<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Security;

use App\Module\Rule\Contract\ValueType;
use App\Module\Rule\Contract\VariableDefinition;
use App\Module\Rule\Contract\VariableProviderInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The rules' $CURRENT_USER: the id (a UUID) and the email of the member signed in. Whoever else
 * acts (an API key, the worker with no one signed in) has neither: a rule about the user fails
 * for them, as the evaluators make a variable without a value fail. The roles are the Access
 * module's (CurrentRolesVariables).
 */
#[AutoconfigureTag(VariableProviderInterface::TAG)]
final class CurrentUserVariables implements VariableProviderInterface
{
    public function __construct(private readonly Security $security)
    {
    }

    public function variables(): array
    {
        return [
            new VariableDefinition('CURRENT_USER', 'rule.variable.current_user', ValueType::Id),
            new VariableDefinition('CURRENT_USER.email', 'rule.variable.current_user_email', ValueType::Text),
        ];
    }

    public function value(string $name): mixed
    {
        $user = $this->security->getUser();
        if (!$user instanceof SecurityUser) {
            return null;
        }

        return match ($name) {
            'CURRENT_USER' => $user->getId(),
            'CURRENT_USER.email' => $user->getUserIdentifier(),
            default => null,
        };
    }
}
