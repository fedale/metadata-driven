<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Rule;

use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Rule\Contract\RuleVariablesInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\SecurityUser;
use App\Module\User\Infrastructure\Security\UserProvider;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * $CURRENT_USER and its properties: the member signed in, their roles down the hierarchy, and
 * nothing for no one.
 */
final class CurrentUserVariablesTest extends KernelTestCase
{
    public function testTheMemberSignedInAndTheirRoles(): void
    {
        $container = self::getContainer();
        $container->get(UserManagerInterface::class)->createUser('ada@example.com', 'correct horse battery staple', 'Ada', 'Lovelace');
        $roles = $container->get(WorkspaceRolesInterface::class);
        $roles->createRole('ROLE_SALES', null, []);
        $roles->createRole('ROLE_MANAGER', null, []);
        $roles->setChildRoles('ROLE_MANAGER', ['ROLE_SALES']);
        $container->get(RbacManagerInterface::class)->assign('ada@example.com', 'ROLE_MANAGER');
        $variables = $container->get(RuleVariablesInterface::class);

        $nobody = $variables->values();
        self::assertNull($nobody->get('CURRENT_USER'));
        self::assertNull($nobody->get('CURRENT_USER.roles'));

        $user = $container->get(UserProvider::class)->loadUserByIdentifier('ada@example.com');
        self::assertInstanceOf(SecurityUser::class, $user);
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        $values = $variables->values();
        self::assertSame($user->getId(), $values->get('CURRENT_USER'));
        self::assertSame('ada@example.com', $values->get('CURRENT_USER.email'));
        self::assertSame(['ROLE_MANAGER', 'ROLE_SALES'], $values->get('CURRENT_USER.roles'));
    }
}
