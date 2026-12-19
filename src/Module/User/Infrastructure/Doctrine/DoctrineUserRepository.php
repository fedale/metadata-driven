<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Doctrine;

use App\Module\User\Domain\Model\User;
use App\Module\User\Domain\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

final class DoctrineUserRepository implements UserRepository
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function save(User $user): void
    {
        $this->entityManager->persist($user);
        if (null !== $user->getProfile()) {
            $this->entityManager->persist($user->getProfile());
        }
        $this->entityManager->flush();
    }

    public function delete(User $user): void
    {
        if (null !== $user->getProfile()) {
            $this->entityManager->remove($user->getProfile());
        }
        $this->entityManager->remove($user);
        $this->entityManager->flush();
    }

    public function search(string $term, int $offset, int $limit): array
    {
        /** @var list<User> $users */
        $users = $this->matching($term)
            ->select('u', 'p')
            ->orderBy('u.email', 'ASC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $users;
    }

    public function countMatching(string $term): int
    {
        $count = $this->matching($term)->select('COUNT(u.id)')->getQuery()->getSingleScalarResult();

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * The accounts whose email, first or last name holds the term, any case; LIKE's wildcards in
     * the term are taken as they are.
     */
    private function matching(string $term): QueryBuilder
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->from(User::class, 'u')
            ->leftJoin('u.profile', 'p');
        $term = mb_strtolower(trim($term));
        if ('' !== $term) {
            $qb->andWhere("LOWER(u.email) LIKE :term ESCAPE '!' OR LOWER(p.firstName) LIKE :term ESCAPE '!' OR LOWER(p.lastName) LIKE :term ESCAPE '!'")
                ->setParameter('term', '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%');
        }

        return $qb;
    }

    public function systemAdmins(): array
    {
        return $this->entityManager->getRepository(User::class)->findBy(['isSystemAdmin' => true], ['email' => 'ASC']);
    }

    public function findByEmail(string $email): ?User
    {
        return $this->entityManager->getRepository(User::class)->findOneBy(['email' => mb_strtolower(trim($email))]);
    }
}
