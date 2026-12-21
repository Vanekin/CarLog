<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Security\User\UserLoaderInterface;

/** @extends ServiceEntityRepository<User> */
class UserRepository extends ServiceEntityRepository implements UserLoaderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    public function loadUserByIdentifier(string $identifier): ?User
    {
        return $this->findOneBy(['email' => User::normalizeEmail($identifier)]);
    }

    /**
     * @return list<array{id: int, name: string, email: string, createdAt: \DateTimeImmutable,
     *     isVerified: bool, isBlocked: bool}>
     */
    public function adminPage(int $page, int $size): array
    {
        // Дополнительная строка показывает, нужна ли ссылка на следующую страницу.
        return $this->createQueryBuilder('u')
            ->select('u.id, u.name, u.email, u.createdAt, u.isVerified, u.isBlocked')
            ->orderBy('u.id', 'DESC')
            ->setFirstResult(($page - 1) * $size)
            ->setMaxResults($size + 1)
            ->getQuery()
            ->getArrayResult();
    }

    public function forVerification(int $id, bool $lock = false): ?User
    {
        // В сессии или долгоживущем worker уже может быть старая версия объекта.
        $query = $this->createQueryBuilder('u')
            ->where('u.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true);
        if ($lock) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        return $query->getOneOrNullResult();
    }

    public function save(User $user): void
    {
        $manager = $this->getEntityManager();
        $manager->persist($user);
        $manager->flush();
    }
}
