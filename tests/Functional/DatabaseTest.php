<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Car;
use App\Entity\Category;
use App\Entity\Record;
use App\Entity\Reminder;
use App\Entity\User;
use App\Enum\ReminderStatus;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DatabaseTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $db;

    protected function setUp(): void
    {
        self::assertSame('test', self::bootKernel()->getEnvironment());
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->db = $this->em->getConnection();
        self::assertSame('bortjournal_test', $this->db->fetchOne('SELECT current_database()'));
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->isTransactionActive()) {
            $this->db->rollBack();
        }

        parent::tearDown();
    }

    private function owner(): User
    {
        $email = bin2hex(random_bytes(8)) . '@example.test';
        $user = new User($email, 'Владелец', bin2hex(random_bytes(32)));
        $this->em->persist($user);

        return $user;
    }

    private function car(User $owner, ?string $vin = null): Car
    {
        $car = new Car($owner, 'Марка', 'Модель', 2020, 'Бензин', new DateTimeImmutable(), 100, 150, 10000, $vin);
        $this->em->persist($car);

        return $car;
    }

    public function testServiceColumnAndConstraintRemoved(): void
    {
        self::assertFalse($this->db->fetchOne(
            "SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema()
             AND table_name = 'car' AND column_name = 'last_service_mileage_at_purchase'",
        ));
        self::assertFalse($this->db->fetchOne(
            "SELECT 1 FROM pg_constraint WHERE conrelid = 'car'::regclass AND conname = 'chk_car_service'",
        ));
    }

    public function testSystemCategories(): void
    {
        $categories = $this->em->getRepository(Category::class)->findBy([], ['slug' => 'ASC']);
        $actual = [];
        foreach ($categories as $category) {
            $actual[$category->getSlug()] = [$category->getName(), $category->isFuel()];
        }

        self::assertSame([
            'fine' => ['Штраф', false],
            'fuel' => ['Топливо', true],
            'insurance' => ['Страховка', false],
            'maintenance' => ['ТО', false],
            'mileage' => ['Обновление пробега', false],
            'other' => ['Прочее', false],
            'repair' => ['Ремонт', false],
        ], $actual);
    }

    public function testVinPerOwnerAndCascades(): void
    {
        $owner = $this->owner();
        $car = $this->car($owner, ' abc12345678901234 ');
        $other = $this->car($this->owner(), 'ABC12345678901234');
        $this->car($owner);
        $this->car($owner, ' ');
        $fuel = $this->em->getRepository(Category::class)->findOneBy(['slug' => 'fuel']);
        self::assertInstanceOf(Category::class, $fuel);
        $record = new Record($car, $fuel, new DateTimeImmutable(), 150, '123.40', liters: '2.05');
        $reminder = new Reminder($car, 'ТО', dueMileage: 200);
        $this->em->persist($record);
        $this->em->persist($reminder);
        $this->em->flush();
        $this->em->clear();

        $loaded = $this->em->find(Record::class, $record->getId());
        self::assertInstanceOf(Record::class, $loaded);
        self::assertSame('123.40', $loaded->getAmount());
        self::assertSame('2.05', $loaded->getLiters());
        self::assertSame(10000, $loaded->getCar()->getServiceIntervalKm());
        self::assertSame($owner->getId(), $loaded->getCar()->getOwner()->getId());
        self::assertSame(ReminderStatus::Pending, $this->em->find(Reminder::class, $reminder->getId())?->getStatus());

        $this->db->delete('app_user', ['id' => $owner->getId()]);
        $this->em->clear();
        self::assertSame([], $this->em->getRepository(Car::class)->findBy(['owner' => $owner]));
        self::assertNull($this->em->find(Record::class, $record->getId()));
        self::assertNull($this->em->find(Reminder::class, $reminder->getId()));
        self::assertNotNull($this->em->find(Car::class, $other->getId()));
        self::assertSame(7, $this->em->getRepository(Category::class)->count([]));
    }

    public function testReferencedCategoryCannotBeDeleted(): void
    {
        $car = $this->car($this->owner());
        $category = new Category('Проверка', 'test-' . bin2hex(random_bytes(6)), false);
        $this->em->persist($category);
        $this->em->persist(new Record($car, $category, new DateTimeImmutable(), 100, '0.00'));
        $this->em->flush();

        $this->expectException(ForeignKeyConstraintViolationException::class);
        $this->db->delete('category', ['id' => $category->getId()]);
    }

    public function testDuplicateVinIsRejected(): void
    {
        $owner = $this->owner();
        $this->car($owner, 'ABC12345678901234');
        $this->car($owner, ' abc12345678901234 ');
        $this->expectException(UniqueConstraintViolationException::class);
        $this->em->flush();
    }

    public function testDuplicateEmailIsRejected(): void
    {
        $owner = $this->owner();
        $this->em->persist(new User($owner->getEmail(), 'Другой', bin2hex(random_bytes(32))));
        $this->expectException(UniqueConstraintViolationException::class);
        $this->em->flush();
    }

    public function testDuplicateSlugIsRejected(): void
    {
        $this->em->persist(new Category('Дубликат', 'fuel', true));
        $this->expectException(UniqueConstraintViolationException::class);
        $this->em->flush();
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidChanges(): iterable
    {
        yield 'пробег ниже начального' => ['UPDATE car SET current_mileage = 99 WHERE id = ?', 'chk_car_mileage'];
        yield 'нулевой интервал' => ['UPDATE car SET service_interval_km = 0 WHERE id = ?', 'chk_car_interval'];
        yield 'ошибка VIN' => ["UPDATE car SET vin = 'I123' WHERE id = ?", 'chk_car_vin'];
        yield 'нет условия' => ['UPDATE reminder SET due_mileage = NULL WHERE car_id = ?', 'chk_reminder_due'];
        yield 'пробег ниже нуля' => ['UPDATE reminder SET due_mileage = -1 WHERE car_id = ?', 'chk_reminder_mileage'];
        yield 'неизвестный статус' => [
            "UPDATE reminder SET status = 'UNKNOWN' WHERE car_id = ?",
            'chk_reminder_status',
        ];
        yield 'нет времени отправки' => [
            "UPDATE reminder SET status = 'SENT' WHERE car_id = ?",
            'chk_reminder_sent',
        ];
        yield 'пустой заголовок' => ["UPDATE reminder SET title = ' ' WHERE car_id = ?", 'chk_reminder_title'];
        yield 'отрицательный пробег записи' => [
            'UPDATE record SET mileage = -1 WHERE car_id = ?',
            'chk_record_mileage',
        ];
        yield 'сумма ниже нуля' => ['UPDATE record SET amount = -1 WHERE car_id = ?', 'chk_record_amount'];
        yield 'нулевой объём' => ['UPDATE record SET liters = 0 WHERE car_id = ?', 'chk_record_liters'];
    }

    #[DataProvider('invalidChanges')]
    public function testDatabaseChecks(string $sql, string $constraint): void
    {
        $car = $this->car($this->owner());
        $fuel = $this->em->getRepository(Category::class)->findOneBy(['slug' => 'fuel']);
        self::assertInstanceOf(Category::class, $fuel);
        $this->em->persist(new Reminder($car, 'ТО', dueMileage: 0));
        $this->em->persist(new Record($car, $fuel, new DateTimeImmutable(), 100, '0.00', liters: '0.01'));
        $this->em->flush();

        $this->expectException(DriverException::class);
        $this->expectExceptionMessage($constraint);
        $this->db->executeStatement($sql, [$car->getId()]);
    }
}
