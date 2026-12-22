<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Record;

use App\Module\Metadata\Application\Command\CreateFieldCommand;
use App\Module\Metadata\Application\Command\CreateObjectCommand;
use App\Module\Metadata\Application\Handler\CreateFieldHandler;
use App\Module\Metadata\Application\Handler\CreateObjectHandler;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Record\Contract\RecordUniqueValuesInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The system's lookup of a unique value: whoever reads (a member who may read nothing finds it
 * too), only on a unique field, and never a deleted record.
 */
final class RecordUniqueValuesTest extends KernelTestCase
{
    public function testFindsTheRecordOfAUniqueValueWhoeverReads(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->get(CreateObjectHandler::class)(new CreateObjectCommand('customer', 'Customer', 'Customers'));
        $createField = $container->get(CreateFieldHandler::class);
        $createField(new CreateFieldCommand('customer', 'username', 'text', 'Username', isUnique: true));
        $createField(new CreateFieldCommand('customer', 'city', 'text', 'City'));
        $records = $container->get(RecordManagerInterface::class);
        $mario = $records->create(new RecordInput('customer', ['username' => 'mario', 'city' => 'Rome']))->id;
        $bea = $records->create(new RecordInput('customer', ['username' => 'bea', 'city' => 'Milan']))->id;
        $records->delete('customer', $bea);

        // Signed in with no permission at all: the lookup reads with no scope.
        $container->get(UserManagerInterface::class)->createUser('nobody@example.com', 'correct horse battery staple', 'No', 'Body');
        $user = $container->get(UserProvider::class)->loadUserByIdentifier('nobody@example.com');
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        $values = $container->get(RecordUniqueValuesInterface::class);

        self::assertSame($mario, $values->idOf('customer', 'username', 'mario'));
        self::assertNull($values->idOf('customer', 'username', 'MARIO'));
        self::assertNull($values->idOf('customer', 'username', 'bea'));
        self::assertNull($values->idOf('customer', 'city', 'Rome'));
    }
}
