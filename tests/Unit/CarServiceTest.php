<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\Car;
use App\Entity\Category;
use App\Entity\Record;
use App\Repository\CategoryRepository;
use App\Entity\User;
use App\Repository\CarRepository;
use App\Repository\RecordRepository;
use App\Service\CarService;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CarServiceTest extends TestCase
{
    private Car $car;
    private EntityManagerInterface&\PHPUnit\Framework\MockObject\Stub $em;
    /** @var list<object> */
    private array $saved = [];

    private function service(CarRepository $cars, RecordRepository $records): CarService
    {
        $categories = $this->createStub(CategoryRepository::class);
        $categories->method('mileage')->willReturn(new Category('Обновление пробега', 'mileage', false));

        return new CarService($cars, $records, $categories, $this->em);
    }

    protected function setUp(): void
    {
        $this->em = $this->createStub(EntityManagerInterface::class);
        $this->em->method('wrapInTransaction')->willReturnCallback(static fn (callable $work): mixed => $work());
        $this->em->method('persist')->willReturnCallback(function (object $entity): void {
            $this->saved[] = $entity;
        });
        $owner = new User('owner@example.test', 'Тест', bin2hex(random_bytes(32)));
        $this->car = new Car(
            $owner,
            'Марка',
            'Модель',
            2020,
            'Бензин',
            new DateTimeImmutable('2022-01-01'),
            120000,
            150000,
            7500,
        );
    }

    /** @return iterable<string, array{int, int, int}> */
    public static function readings(): iterable
    {
        yield 'новая' => [0, 0, 0];
        yield 'с нуля' => [0, 15000, 15000];
        yield 'с пробегом' => [120000, 128500, 8500];
        yield 'без поездок' => [100000, 100000, 0];
        yield 'оба вниз' => [80000, 100000, 20000];
        yield 'оба вверх' => [200000, 250000, 50000];
    }

    #[DataProvider('readings')]
    public function testFullEditAndOwnershipMileage(int $initial, int $current, int $distance): void
    {
        $cars = $this->createStub(CarRepository::class);
        $records = $this->createMock(RecordRepository::class);
        $records->expects(self::never())->method('hasMileageOutside');
        $service = $this->service($cars, $records);
        $errors = $service->save($this->car->getOwner(), $this->data($initial, $current), $this->car);
        self::assertSame([], $errors);
        self::assertSame($initial, $this->car->getInitialMileage());
        self::assertSame($current, $this->car->getCurrentMileage());
        self::assertSame($distance, $service->ownershipMileage($this->car));
        self::assertCount(1, $this->saved);
        $log = $this->saved[0];
        self::assertInstanceOf(Record::class, $log);
        self::assertSame('Корректировка пробега', $log->getDescription());
        self::assertSame($current, $log->getMileage());
    }

    public function testInvalidEditLeavesBothReadingsIntact(): void
    {
        $cars = $this->createStub(CarRepository::class);
        $service = $this->service($cars, $this->createStub(RecordRepository::class));
        foreach ([[-1, 0], [1, 0], [0, -1], [1, 2147483648]] as [$initial, $current]) {
            self::assertNotEmpty($service->save($this->car->getOwner(), $this->data($initial, $current), $this->car));
            self::assertSame(120000, $this->car->getInitialMileage());
            self::assertSame(150000, $this->car->getCurrentMileage());
        }
    }

    public function testQuickUpdateAndConcurrentIncrease(): void
    {
        $cars = $this->createMock(CarRepository::class);
        $cars->expects(self::exactly(4))->method('increaseMileage')
            ->with($this->car, self::logicalAnd(self::greaterThan(0), self::lessThanOrEqual(2147483647)))
            ->willReturnCallback(static fn (Car $car, int $value): bool => $value > 150001);
        $service = $this->service($cars, $this->createStub(RecordRepository::class));
        foreach ([-1, 0, 149999, 150000, 2147483648] as $mileage) {
            self::assertFalse($service->increaseMileage($this->car, $mileage));
        }
        // Первое допустимое значение устарело к моменту UPDATE.
        self::assertFalse($service->increaseMileage($this->car, 150001));
        self::assertTrue($service->increaseMileage($this->car, 2147483647));
        self::assertCount(1, $this->saved);
        $log = $this->saved[0];
        self::assertInstanceOf(Record::class, $log);
        self::assertNull($log->getDescription());
        self::assertSame('mileage', $log->getCategory()->getSlug());
        self::assertSame('0.00', $log->getAmount());
        self::assertNull($log->getLiters());
    }

    public function testWarningReflectsCurrentRepositoryResult(): void
    {
        $records = $this->createMock(RecordRepository::class);
        $records->expects(self::exactly(2))->method('hasMileageOutside')
            ->with($this->car, 120000, 150000)->willReturn(true, false);
        $service = $this->service($this->createStub(CarRepository::class), $records);
        self::assertTrue($service->hasMileageConflicts($this->car));
        self::assertFalse($service->hasMileageConflicts($this->car));
    }

    public function testUnchangedNormalizedVinSkipsDuplicateLookup(): void
    {
        $data = $this->data(120000, 150000);
        $data['vin'] = 'ABC12345678901234';
        $car = new Car($this->car->getOwner(), ...$data);
        $data['vin'] = ' abc12345678901234 ';
        $cars = $this->createMock(CarRepository::class);
        $cars->expects(self::never())->method('vinTaken');
        $service = $this->service($cars, $this->createStub(RecordRepository::class));
        self::assertSame([], $service->save($car->getOwner(), $data, $car));
        self::assertSame([], $this->saved);
    }

    public function testPurchaseTodayWithTimeIsAllowed(): void
    {
        $service = $this->service($this->createStub(CarRepository::class), $this->createStub(RecordRepository::class));
        $data = $this->data(0, 0);
        $data['ownershipStartDate'] = new DateTimeImmutable('today 15:30');
        self::assertSame([], $service->save($this->car->getOwner(), $data));
        self::assertCount(1, $this->saved);
        self::assertInstanceOf(Car::class, $this->saved[0]);
    }

    public function testConcurrentVinDuplicateIsAFieldError(): void
    {
        $cars = $this->createStub(CarRepository::class);
        $cars->method('vinTaken')->willReturn(false);
        $this->em->method('persist')->willThrowException($this->createStub(UniqueConstraintViolationException::class));
        $service = $this->service($cars, $this->createStub(RecordRepository::class));
        $data = $this->data(0, 0);
        $data['vin'] = 'ABC12345678901234';
        self::assertArrayHasKey('vin', $service->save($this->car->getOwner(), $data));
    }

    /**
     * @return array{brand: string, model: string, year: int, fuelType: string, ownershipStartDate: DateTimeImmutable,
     *     initialMileage: int, currentMileage: int, serviceIntervalKm: int, vin: null, lastServiceMileageAtPurchase: null}
     */
    private function data(int $initial, int $current): array
    {
        return [
            'brand' => 'Марка',
            'model' => 'Модель',
            'year' => 2020,
            'fuelType' => 'Бензин',
            'ownershipStartDate' => $this->car->getOwnershipStartDate(),
            'initialMileage' => $initial,
            'currentMileage' => $current,
            'serviceIntervalKm' => 7500,
            'vin' => null,
            'lastServiceMileageAtPurchase' => null,
        ];
    }
}
