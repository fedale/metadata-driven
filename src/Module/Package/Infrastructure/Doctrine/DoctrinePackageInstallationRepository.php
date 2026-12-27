<?php

declare(strict_types=1);

namespace App\Module\Package\Infrastructure\Doctrine;

use App\Module\Package\Domain\Model\PackageInstallation;
use App\Module\Package\Domain\Repository\PackageInstallationRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final class DoctrinePackageInstallationRepository implements PackageInstallationRepository
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function findByName(string $name): ?PackageInstallation
    {
        return $this->entityManager->getRepository(PackageInstallation::class)->findOneBy(['name' => $name]);
    }

    public function lockByName(string $name): ?PackageInstallation
    {
        $installation = $this->findByName($name);
        if (null !== $installation) {
            $this->entityManager->refresh($installation, LockMode::PESSIMISTIC_WRITE);
        }

        return $installation;
    }

    public function all(): array
    {
        return $this->entityManager->getRepository(PackageInstallation::class)->findBy([], ['name' => 'ASC']);
    }

    public function save(PackageInstallation $installation): void
    {
        $this->entityManager->persist($installation);
        $this->entityManager->flush();
    }

    public function remove(PackageInstallation $installation): void
    {
        $this->entityManager->remove($installation);
        $this->entityManager->flush();
    }
}
