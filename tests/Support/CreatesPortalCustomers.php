<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Metadata\Application\Command\CreateFieldCommand;
use App\Module\Metadata\Application\Command\CreateObjectCommand;
use App\Module\Metadata\Application\Handler\CreateFieldHandler;
use App\Module\Metadata\Application\Handler\CreateObjectHandler;
use App\Module\Portal\Application\PortalLinks;
use App\Module\Portal\Application\PortalObjects;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use PHPUnit\Framework\Assert;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * Portal objects, "customer" (a name and an email) and "employee", whose records sign in to
 * their portals; and the token of a link mailed to a portal identity.
 */
trait CreatesPortalCustomers
{
    private static function createCustomers(ContainerInterface $container, bool $portal = true): void
    {
        $container->get(CreateObjectHandler::class)(new CreateObjectCommand('customer', 'Customer', 'Customers'));
        $createField = $container->get(CreateFieldHandler::class);
        $createField(new CreateFieldCommand('customer', 'name', 'text', 'Name'));
        $createField(new CreateFieldCommand('customer', 'email', 'email', 'Email'));
        if ($portal) {
            $container->get(PortalObjects::class)->enable('customer', 'email');
        }
    }

    /**
     * A second portal object, "employee" (an email), whose records sign in to their own portal.
     */
    private static function createEmployees(ContainerInterface $container): void
    {
        $container->get(CreateObjectHandler::class)(new CreateObjectCommand('employee', 'Employee', 'Employees'));
        $container->get(CreateFieldHandler::class)(new CreateFieldCommand('employee', 'email', 'email', 'Email'));
        $container->get(PortalObjects::class)->enable('employee', 'email');
    }

    private static function createEmployee(ContainerInterface $container, string $email): string
    {
        return $container->get(RecordManagerInterface::class)->create(new RecordInput('employee', ['email' => $email]))->id;
    }

    private static function createCustomer(ContainerInterface $container, string $name, ?string $email): string
    {
        return $container->get(RecordManagerInterface::class)->create(new RecordInput('customer', ['name' => $name, 'email' => $email]))->id;
    }

    /**
     * The token of the portal link a mail carries (PortalMails).
     */
    private static function portalToken(?RawMessage $message): string
    {
        Assert::assertInstanceOf(Email::class, $message);
        if (1 !== preg_match('~https?://\S+/portal/link/([A-Za-z0-9_-]{43})~', (string) $message->getTextBody(), $match)) {
            Assert::fail('The email carries no portal link.');
        }

        return $match[1];
    }

    private static function choosePortalPassword(ContainerInterface $container, ?RawMessage $invitation, string $password): void
    {
        $container->get(PortalLinks::class)->choosePassword(self::portalToken($invitation), $password);
    }
}
