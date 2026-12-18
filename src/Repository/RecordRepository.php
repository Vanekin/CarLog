<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Car;
use App\Entity\Category;
use App\Entity\Record;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Record> */
class RecordRepository extends ServiceEntityRepository
{
    private const PAGE_SIZE = 25;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Record::class);
    }

    public function find(mixed $id, LockMode|int|null $lockMode = null, ?int $lockVersion = null): ?Record
    {
        if (is_numeric($id) && $id > 2_147_483_647) {
            return null;
        }

        return parent::find($id, $lockMode, $lockVersion);
    }

    public function refreshForEdit(Record $record): bool
    {
        // Автомобиль уже заблокирован. За время ожидания запись могли изменить или удалить.
        return $this->createQueryBuilder('r')
            ->where('r.id = :id AND r.car = :car')
            ->setParameter('id', $record->getId())
            ->setParameter('car', $record->getCar())
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult() !== null;
    }

    public function hasMileageOutside(Car $car, int $initial, int $current): bool
    {
        return $this->createQueryBuilder('r')
            ->select('r.id')
            ->where('r.car = :car')
            ->andWhere('r.mileage > :current OR (r.date >= :purchase AND r.mileage < :initial)')
            ->setParameter('car', $car)
            ->setParameter('purchase', $car->getOwnershipStartDate(), Types::DATE_IMMUTABLE)
            ->setParameter('initial', $initial)
            ->setParameter('current', $current)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult() !== null;
    }

    public function maximumAtMost(Car $car, int $limit): ?int
    {
        $value = $this->createQueryBuilder('r')
            ->select('MAX(r.mileage)')
            ->where('r.car = :car AND r.mileage <= :limit')
            ->setParameter('car', $car)
            ->setParameter('limit', $limit)
            ->getQuery()
            ->getSingleScalarResult();

        return $value === null ? null : (int) $value;
    }

    /** @return array{items: list<Record>, total: int, page: int, pages: int} */
    public function history(
        Car $car,
        int $page,
        ?Category $category = null,
        ?DateTimeImmutable $from = null,
        ?DateTimeImmutable $to = null,
    ): array {
        $query = $this->createQueryBuilder('r')->where('r.car = :car')->setParameter('car', $car);
        if ($category !== null) {
            $query->andWhere('r.category = :category')->setParameter('category', $category);
        }
        if ($from !== null) {
            $query->andWhere('r.date >= :from')->setParameter('from', $from, Types::DATE_IMMUTABLE);
        }
        if ($to !== null) {
            $query->andWhere('r.date <= :to')->setParameter('to', $to, Types::DATE_IMMUTABLE);
        }

        $total = (int) (clone $query)->select('COUNT(r.id)')->getQuery()->getSingleScalarResult();
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = max(1, min($pages, $page));
        $items = $query->join('r.category', 'k')->addSelect('k')
            ->orderBy('r.date', 'DESC')->addOrderBy('r.mileage', 'DESC')->addOrderBy('r.id', 'DESC')
            ->setFirstResult(($page - 1) * self::PAGE_SIZE)
            ->setMaxResults(self::PAGE_SIZE)
            ->getQuery()
            ->getResult();

        return compact('items', 'total', 'page', 'pages');
    }
}
