<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Car;
use App\Entity\Record;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Record> */
class RecordRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Record::class);
    }

    public function hasMileageOutside(Car $car, int $initial, int $current): bool
    {
        return $this->createQueryBuilder('r')
            ->select('r.id')
            ->where('r.car = :car')
            ->andWhere('r.mileage < :initial OR r.mileage > :current')
            ->setParameter('car', $car)
            ->setParameter('initial', $initial)
            ->setParameter('current', $current)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult() !== null;
    }

    public function hasBefore(Car $car, DateTimeImmutable $date): bool
    {
        return $this->createQueryBuilder('r')
            ->select('r.id')
            ->where('r.car = :car AND r.date < :date')
            ->setParameter('car', $car)
            ->setParameter('date', $date, Types::DATE_IMMUTABLE)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult() !== null;
    }
}
