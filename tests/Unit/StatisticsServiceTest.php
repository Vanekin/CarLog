<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\Car;
use App\Entity\User;
use App\Repository\CarRepository;
use App\Repository\CategoryRepository;
use App\Repository\RecordRepository;
use App\Service\CarService;
use App\Service\FuelConsumptionCalculator;
use App\Service\MaintenancePredictor;
use App\Service\StatisticsService;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class StatisticsServiceTest extends TestCase
{
    /** @param array<string, array<string, mixed>> $rows
     *  @return array<string, mixed>
     */
    private function calculate(array $rows, int $current = 130000): array
    {
        $records = $this->createStub(RecordRepository::class);
        $records->method('aggregates')->willReturn($rows);
        $cars = new CarService(
            $this->createStub(CarRepository::class),
            $records,
            $this->createStub(CategoryRepository::class),
            $this->createStub(EntityManagerInterface::class),
        );
        $service = new StatisticsService($records, $cars, new FuelConsumptionCalculator(), new MaintenancePredictor());
        $owner = new User('owner@example.test', 'Тест', bin2hex(random_bytes(32)));
        $car = new Car($owner, 'А', 'Б', 2020, 'Газ', new DateTimeImmutable(), 120000, $current, 10000);

        return $service->forCar($car);
    }

    public function testFullExample(): void
    {
        $amounts = [
            'maintenance' => '15000.00', 'repair' => '25000.00', 'fuel' => '45000.00',
            'insurance' => '10000.00', 'fine' => '2000.00', 'other' => '3000.00',
        ];
        $rows = [];
        foreach ($amounts as $slug => $amount) {
            $rows[$slug] = ['expenses' => $amount];
        }
        $rows['maintenance']['last_service'] = 125000;
        $rows['fuel'] += ['liters' => '750.00', 'entries' => 1, 'paid_expenses' => '45000.00', 'paid_liters' => '750.00'];
        $rows['mileage'] = ['expenses' => '100.00'];
        $stats = $this->calculate($rows);
        self::assertSame('100000.00', $stats['total']);
        self::assertSame(10000, $stats['distance']);
        self::assertSame('10.00', $stats['costPerKilometer']);
        self::assertSame('7.50', $stats['consumption']);
        self::assertSame('60.00', $stats['averagePrice']);
        self::assertSame(135000, $stats['maintenance']->next);
        self::assertSame(5000, $stats['maintenance']->remaining);
        self::assertSame('normal', $stats['maintenance']->state);
        self::assertSame(array_values($amounts), array_column($stats['categories'], 'amount'));
        self::assertSame(
            ['15.00', '25.00', '45.00', '10.00', '2.00', '3.00'],
            array_column($stats['categories'], 'percentage'),
        );
    }

    public function testEmptyHistory(): void
    {
        $stats = $this->calculate([], 120000);
        self::assertNull($stats['costPerKilometer']);
        self::assertNull($stats['consumption']);
        self::assertNull($stats['averagePrice']);
        self::assertNull($stats['maintenance']->last);
        self::assertSame('0.00', $stats['total']);
        self::assertSame(0, $stats['refuelings']);
        self::assertCount(6, $stats['categories']);
        foreach ($stats['categories'] as $row) {
            self::assertSame('0.00', $row['amount']);
            self::assertSame('0.00', $row['percentage']);
        }
    }

    public function testFreeFuel(): void
    {
        $stats = $this->calculate(['fuel' => ['expenses' => '0.00', 'entries' => 2, 'liters' => '75.00']]);
        self::assertSame(2, $stats['refuelings']);
        self::assertNull($stats['averagePrice']);
        self::assertSame('0.75', $stats['consumption']);
        self::assertSame('0.00', $stats['costPerKilometer']);
    }

    public function testExactTotalsAndRounding(): void
    {
        $stats = $this->calculate([
            'fine' => ['expenses' => '99999999999999999.99'], 'other' => ['expenses' => '0.02'],
        ], 120001);
        self::assertSame('100000000000000000.01', $stats['costPerKilometer']);
        self::assertSame('100.00', $stats['categories']['fine']['percentage']);
        $stats = $this->calculate(['repair' => ['expenses' => '80000.00']], 128500);
        self::assertSame('9.41', $stats['costPerKilometer']);
        $stats = $this->calculate(['fine' => ['expenses' => '0.01'], 'other' => ['expenses' => '1.99']]);
        self::assertSame('0.50', $stats['categories']['fine']['percentage']);
    }
}
