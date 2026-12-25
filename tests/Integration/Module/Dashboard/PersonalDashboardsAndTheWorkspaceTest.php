<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Dashboard;

use App\Module\Dashboard\Contract\WorkspaceDashboardsInterface;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Repository\PersonalDashboardRepository;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Shared\Workspace\CurrentWorkspace;
use App\Tests\Support\CreatesPetObject;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The members' own dashboards along the life of the model and of the members.
 */
final class PersonalDashboardsAndTheWorkspaceTest extends KernelTestCase
{
    use CreatesPetObject;

    private const string ADA = 'ada@example.com';
    private const string BOB = 'bob@example.com';
    private const string PETS = "# Mine\nlabel: My pets\ntiles: [{ type: number, label: Heaviest, object: pet, value: max.weight }]";

    private PersonalDashboardRepository $repository;
    private MetadataManagerInterface $metadata;
    private UserManagerInterface $users;

    protected function setUp(): void
    {
        $container = self::getContainer();
        self::createPetObject($container);
        $this->metadata = $container->get(MetadataManagerInterface::class);
        $this->repository = $container->get(PersonalDashboardRepository::class);
        $this->users = $container->get(UserManagerInterface::class);
        $now = new \DateTimeImmutable();
        foreach ([self::ADA, self::BOB] as $email) {
            $this->users->createUser($email, 'correct horse battery staple');
            $this->repository->add($email, Dashboard::personal(Uuid::v7()->toRfc4122(), self::PETS, $now, $now));
        }
    }

    public function testEveryMembersFollowTheRenames(): void
    {
        self::assertStringNotContainsString('dashboard', implode("\n", array_map(strval(...), $this->metadata->renameField('pet', 'weight', 'mass'))));
        $this->metadata->renameObject('pet', 'animal');
        foreach ([self::ADA, self::BOB] as $email) {
            $source = $this->repository->ownedBy($email)[0]->source;
            self::assertStringContainsString('max.mass', $source);
            self::assertStringContainsString('object: animal', $source);
        }
    }

    public function testTheyHoldNoArchivingBack(): void
    {
        $this->metadata->archiveField('pet', 'weight');
        $this->metadata->archiveObject('pet');
        self::assertSame(self::PETS, $this->repository->ownedBy(self::ADA)[0]->source);
    }

    public function testTheyAreNotTheWorkspaces(): void
    {
        self::assertSame([], self::getContainer()->get(WorkspaceDashboardsInterface::class)->all());
    }

    public function testTheyGoWithTheMember(): void
    {
        $workspace = self::getContainer()->get(CurrentWorkspace::class)->id();
        self::assertTrue($this->users->removeFromWorkspace(self::ADA, $workspace));
        self::assertCount(1, $this->repository->all());
        // Coming back, they start again.
        $this->users->addToWorkspace(self::ADA, $workspace);
        self::assertSame([], $this->repository->ownedBy(self::ADA));

        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM core.app_user WHERE email = ?', [self::BOB]);
        self::assertSame([], $this->repository->all());
    }

    public function testOnlyAMemberHasThem(): void
    {
        $now = new \DateTimeImmutable();
        $this->expectException(\LogicException::class);
        $this->repository->add('nobody@example.com', Dashboard::personal(Uuid::v7()->toRfc4122(), self::PETS, $now, $now));
    }
}
