<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\Car;
use App\Entity\Category;
use App\Entity\Record;
use App\Entity\User;
use App\Service\RecordService;
use App\Repository\RecordRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RecordServiceTest extends TestCase
{
    private Car $car;
    private Category $category;
    private DateTimeImmutable $date;
    private ?Record $created = null;

    protected function setUp(): void
    {
        $this->date = new DateTimeImmutable('2022-01-01');
        $this->category = new Category('Ремонт', 'repair', false);
        $owner = new User('owner@example.test', 'Тест', bin2hex(random_bytes(16)));
        $this->car = new Car($owner, 'А', 'Б', 2020, 'Газ', $this->date, 120000, 130000, 10000);
    }

    private function service(?int $maximum = null): RecordService
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(static fn (callable $work): mixed => $work());
        $em->method('persist')->willReturnCallback(function (Record $record): void {
            $this->created = $record;
        });
        $records = $this->createStub(RecordRepository::class);
        $records->method('refreshForEdit')->willReturn(true);
        $records->method('maximumAtMost')->willReturn($maximum);

        return new RecordService($records, $em);
    }

    /** @return iterable<array{?int, ?int, ?int, int}> */
    public static function readings(): iterable
    {
        yield [null, 125000, null, 130000];
        yield [null, 130000, null, 130000];
        yield [null, 135000, null, 135000];
        yield [125000, 135000, null, 135000];
        yield [125000, 0, null, 130000];
        yield [180000, 180000, null, 130000];
        yield [180000, 150000, null, 130000];
        yield [130000, 125000, 128000, 128000];
        yield [130000, 115000, 115000, 120000];
        yield [130000, null, 130000, 130000];
        yield [130000, null, 125000, 125000];
        yield [130000, null, null, 120000];
        yield [130000, null, 115000, 120000];
        yield [180000, null, null, 130000];
        yield [125000, null, null, 130000];
    }

    #[DataProvider('readings')]
    public function testSynchronization(?int $old, ?int $new, ?int $maximum, int $expected): void
    {
        $record = $old === null ? null : new Record($this->car, $this->category, $this->date, $old, '0.00');
        $service = $this->service($maximum);
        if ($new === null) {
            self::assertNotNull($record);
            self::assertTrue($service->delete($record));
        } else {
            self::assertSame([], $service->save($this->car, [
                'category' => $this->category, 'date' => $this->date, 'mileage' => $new,
                'amount' => '0', 'liters' => '12', 'description' => 'Правка',
            ], $record));
            self::assertSame($new, ($record ?? $this->created)?->getMileage());
            self::assertNull(($record ?? $this->created)->getLiters());
        }
        self::assertSame($expected, $this->car->getCurrentMileage());
    }

    public function testPurchaseDayIgnoresTime(): void
    {
        $car = new Car(
            $this->car->getOwner(), 'А', 'Б', 2020, 'Газ', $this->date->setTime(15, 30), 120000, 130000, 10000,
        );
        $record = new Record($car, $this->category, $this->date, 120000, '0.00');
        self::assertFalse($record->isBeforePurchase());
        self::assertSame([], $this->service()->save($car, [
            'category' => $this->category, 'date' => new DateTimeImmutable(), 'mileage' => 130000,
            'amount' => '0', 'liters' => null, 'description' => null,
        ]));
    }

    public function testCategoriesAndPurchaseBoundary(): void
    {
        $data = [
            'category' => new Category('Топливо', 'fuel', true), 'date' => $this->date, 'mileage' => 130000,
            'amount' => '99999999,99', 'liters' => '00.00', 'description' => null,
        ];
        $service = $this->service();
        self::assertArrayHasKey('liters', $service->save($this->car, $data));
        self::assertNull($this->created);
        $data['liters'] = '1,2';
        self::assertSame([], $service->save($this->car, $data));
        self::assertNotNull($this->created);
        $record = $this->created;
        self::assertSame('99999999.99', $record->getAmount());
        self::assertSame('1.20', $record->getLiters());
        self::assertFalse($record->isBeforePurchase());
        $data['category'] = new Category('Обновление пробега', 'mileage', false);
        $data['date'] = $this->date->modify('-1 day');
        self::assertSame([], $service->save($this->car, $data, $record));
        self::assertTrue($record->isBeforePurchase());
        self::assertSame('0.00', $record->getAmount());
        self::assertNull($record->getLiters());
    }
}
