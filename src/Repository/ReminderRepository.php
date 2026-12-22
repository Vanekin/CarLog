<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Car;
use App\Entity\Reminder;
use App\Service\ReminderRules;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Reminder> */
final class ReminderRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Reminder::class);
    }

    public function find(mixed $id, LockMode|int|null $lockMode = null, ?int $lockVersion = null): ?Reminder
    {
        if (is_numeric($id) && $id > 2_147_483_647) {
            return null;
        }

        return parent::find($id, $lockMode, $lockVersion);
    }

    /** @return array{items: list<Reminder>, page: int, pages: int} */
    public function page(Car $car, int $page): array
    {
        $size = 25;
        $pages = max(1, (int) ceil($this->count(['car' => $car]) / $size));
        $page = max(1, min($pages, $page));
        $items = $this->createQueryBuilder('r')
            ->where('r.car = :car')->setParameter('car', $car)
            ->addSelect("CASE WHEN r.status = 'PENDING' THEN 1 WHEN r.status = 'QUEUED' THEN 2
                         WHEN r.status = 'FAILED' THEN 3 ELSE 4 END AS HIDDEN priority")
            ->orderBy('priority')->addOrderBy('r.createdAt', 'DESC')->addOrderBy('r.id', 'DESC')
            ->setFirstResult(($page - 1) * $size)->setMaxResults($size)
            ->getQuery()->getResult();

        return compact('items', 'page', 'pages');
    }

    public function lockCar(Car $car): bool
    {
        return $this->getEntityManager()->createQuery(
            'SELECT c, u FROM App\Entity\Car c JOIN c.owner u WHERE c.id = :id',
        )->setParameter('id', $car->getId())
            ->setHint(Query::HINT_REFRESH, true)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult() === $car;
    }

    public function locked(int $id): ?Reminder
    {
        return $this->withOwner($id)->setLockMode(LockMode::PESSIMISTIC_WRITE)->getOneOrNullResult();
    }

    public function forDelivery(int $id, int $version): ?Reminder
    {
        // До ответа SMTP защищаем от второй отправки и смены адреса.
        // Остальные письма владельца могут читать аккаунт, одометр остаётся доступен для записи.
        $locked = $this->getEntityManager()->getConnection()->fetchOne(
            "SELECT r.id FROM reminder r JOIN car c ON c.id = r.car_id JOIN app_user u ON u.id = c.owner_id
             WHERE r.id = ? AND r.status = 'QUEUED' AND r.dispatch_version = ?
             FOR UPDATE OF r FOR SHARE OF u",
            [$id, $version],
        );

        return $locked === false ? null : $this->withOwner($id)->getOneOrNullResult();
    }

    /** @return Query<null, Reminder> */
    private function withOwner(int $id): Query
    {
        return $this->createQueryBuilder('r')
            ->join('r.car', 'c')->join('c.owner', 'u')->addSelect('c', 'u')
            ->where('r.id = :id')->setParameter('id', $id)
            ->getQuery()->setHint(Query::HINT_REFRESH, true);
    }

    public function failQueued(int $id, int $version): bool
    {
        // После ошибки flush EntityManager может быть закрыт. DBAL проверяет попытку одним UPDATE.
        return $this->getEntityManager()->getConnection()->executeStatement(
            "UPDATE reminder SET status = 'FAILED'
             WHERE id = ? AND status = 'QUEUED' AND dispatch_version = ? AND sent_at IS NULL",
            [$id, $version],
        ) === 1;
    }

    /** @return list<int> */
    public function candidates(DateTimeImmutable $today, int $after): array
    {
        return $this->getEntityManager()->getConnection()->fetchFirstColumn(
            "SELECT r.id FROM reminder r JOIN car c ON c.id = r.car_id
             WHERE r.status = 'PENDING' AND r.id > ?
               AND (r.due_date <= ? OR r.due_mileage <= c.current_mileage::bigint + ?)
             ORDER BY r.id LIMIT 100",
            [$after, ReminderRules::deadline($today)->format('Y-m-d'), ReminderRules::MILEAGE_BEFORE],
        );
    }

    /**
     * @return array{current_mileage:int, due_date:?string, due_mileage:?int,
     *     is_blocked:bool, is_verified:bool, dispatch_version:int}|false
     */
    public function lockPending(int $id): array|false
    {
        return $this->getEntityManager()->getConnection()->fetchAssociative(
            "SELECT c.current_mileage, r.due_date, r.due_mileage, u.is_blocked, u.is_verified, r.dispatch_version
             FROM reminder r JOIN car c ON c.id = r.car_id JOIN app_user u ON u.id = c.owner_id
             WHERE r.id = ? AND r.status = 'PENDING' FOR UPDATE",
            [$id],
        );
    }

    public function setDispatch(int $id, ?int $version): void
    {
        $values = $version === null
            ? ['status' => 'FAILED']
            : ['status' => 'QUEUED', 'dispatch_version' => $version];
        $this->getEntityManager()->getConnection()->update('reminder', $values, ['id' => $id]);
    }
}
