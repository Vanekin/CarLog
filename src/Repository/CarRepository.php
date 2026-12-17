<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Car;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Car> */
class CarRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Car::class);
    }

    public function find(mixed $id, LockMode|int|null $lockMode = null, ?int $lockVersion = null): ?Car
    {
        // Числовой параметр URL может выходить за диапазон PostgreSQL INTEGER.
        if (is_numeric($id) && $id > 2_147_483_647) {
            return null;
        }

        return parent::find($id, $lockMode, $lockVersion);
    }

    /** @return list<Car> */
    public function garage(User $owner): array
    {
        return $this->findBy(['owner' => $owner], ['id' => 'DESC']);
    }

    public function vinTaken(User $owner, string $vin, ?Car $except): bool
    {
        $match = $this->findOneBy(['owner' => $owner, 'vin' => $vin]);

        return $match !== null && $match->getId() !== $except?->getId();
    }

    public function save(Car $car): void
    {
        $manager = $this->getEntityManager();
        $manager->persist($car);
        $manager->flush();
    }

    public function remove(Car $car): void
    {
        $manager = $this->getEntityManager();
        $manager->remove($car);
        $manager->flush();
    }

    public function increaseMileage(Car $car, int $mileage): bool
    {
        // Условие проверяется и при конкурирующих запросах в момент записи.
        $updated = $this->createQueryBuilder('c')
            ->update()
            ->set('c.currentMileage', ':mileage')
            ->where('c.id = :id AND c.currentMileage < :mileage')
            ->setParameter('id', $car->getId())
            ->setParameter('mileage', $mileage)
            ->getQuery()
            ->execute();

        // Массовый UPDATE обходит отслеживание изменений Doctrine.
        $this->getEntityManager()->refresh($car);

        return $updated === 1;
    }
}
