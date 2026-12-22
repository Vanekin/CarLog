<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Car;
use App\Entity\Category;
use App\Entity\Record;
use App\Entity\User;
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

    /**
     * PostgreSQL FILTER разделяет платные литры и все литры в одной выборке.
     * @return array<string, array{expenses: string, entries: int, liters: string,
     *     paid_expenses: string, paid_liters: string, last_service: ?int}>
     */
    public function aggregates(Car $car): array
    {
        return $this->getEntityManager()->getConnection()->fetchAllAssociativeIndexed(
            <<<'SQL'
                SELECT k.slug, SUM(r.amount) AS expenses, COUNT(*) AS entries,
                       COALESCE(SUM(r.liters) FILTER (WHERE k.slug = 'fuel'), 0.00) AS liters,
                       COALESCE(SUM(r.amount) FILTER (WHERE k.slug = 'fuel' AND r.amount > 0), 0.00)
                           AS paid_expenses,
                       COALESCE(SUM(r.liters) FILTER (WHERE k.slug = 'fuel' AND r.amount > 0), 0.00)
                           AS paid_liters,
                       MAX(r.mileage) FILTER (WHERE k.slug = 'maintenance' AND r.mileage <= :current) AS last_service
                FROM record r JOIN category k ON k.id = r.category_id
                WHERE r.car_id = :car AND k.slug <> 'mileage'
                GROUP BY k.slug
                SQL,
            ['car' => $car->getId(), 'current' => $car->getCurrentMileage()],
        );
    }

    /** @return array<string, string> Суммы по ключу YYYY-MM */
    public function monthlyExpenses(Car $car, DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        return $this->getEntityManager()->getConnection()->fetchAllKeyValue(
            <<<'SQL'
                SELECT to_char(r.date, 'YYYY-MM'), SUM(r.amount)
                FROM record r JOIN category k ON k.id = r.category_id
                WHERE r.car_id = :car AND k.slug <> 'mileage'
                  AND r.date >= :start AND r.date < :end
                GROUP BY 1
                SQL,
            ['car' => $car->getId(), 'start' => $start->format('Y-m-d'), 'end' => $end->format('Y-m-d')],
        );
    }

    /** @return array<int, int> Пробег последнего подходящего ТО по ID машины */
    public function garageMaintenance(User $owner, ?Car $car = null): array
    {
        return $this->getEntityManager()->getConnection()->fetchAllKeyValue(
            <<<'SQL'
                SELECT c.id, MAX(r.mileage)
                FROM car c
                JOIN record r ON r.car_id = c.id
                JOIN category k ON k.id = r.category_id
                WHERE c.owner_id = :owner AND k.slug = 'maintenance' AND r.mileage <= c.current_mileage
                  AND (CAST(:car AS INTEGER) IS NULL OR c.id = :car)
                GROUP BY c.id
                SQL,
            ['owner' => $owner->getId(), 'car' => $car?->getId()],
        );
    }

    /** @return array{items: list<Record>, total: int, expenses: string, page: int, pages: int} */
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

        $query->join('r.category', 'k');
        $summary = (clone $query)
            ->select('COUNT(r.id) AS total')
            ->addSelect("SUM(CASE WHEN k.slug = 'mileage' THEN 0 ELSE r.amount END) AS expenses")
            ->getQuery()
            ->getSingleResult();
        $total = (int) $summary['total'];
        $expenses = bcadd($summary['expenses'] ?? '0', '0', 2);
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = max(1, min($pages, $page));
        $items = $query->addSelect('k')
            ->orderBy('r.date', 'DESC')->addOrderBy('r.mileage', 'DESC')->addOrderBy('r.id', 'DESC')
            ->setFirstResult(($page - 1) * self::PAGE_SIZE)
            ->setMaxResults(self::PAGE_SIZE)
            ->getQuery()
            ->getResult();

        return compact('items', 'total', 'expenses', 'page', 'pages');
    }
}
