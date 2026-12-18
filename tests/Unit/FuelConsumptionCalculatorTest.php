<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\FuelConsumptionCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FuelConsumptionCalculatorTest extends TestCase
{
    /** @return iterable<string, array{string, int, ?string}> */
    public static function volumes(): iterable
    {
        yield 'обычный' => ['750.00', 10000, '7.50'];
        yield 'округление вверх' => ['650.00', 8500, '7.65'];
        yield 'дробные литры' => ['750.50', 10000, '7.51'];
        yield 'нет пробега' => ['1.00', 0, null];
        yield 'нет заправок' => ['0.00', 100, null];
        yield 'минимум' => ['0.01', 100, '0.01'];
        yield 'малый результат' => ['0.01', 201, '0.00'];
        yield 'без ограничения сверху' => ['9999.99', 1, '999999.00'];
    }

    #[DataProvider('volumes')]
    public function testConsumption(string $liters, int $distance, ?string $expected): void
    {
        self::assertSame($expected, (new FuelConsumptionCalculator())->consumption($liters, $distance));
    }

    public function testFreeAndMixedRefuelings(): void
    {
        $calculator = new FuelConsumptionCalculator();
        self::assertSame('5.00', $calculator->consumption('50.00', 1000));
        self::assertNull($calculator->averagePrice('0.00', '0.00'));
        self::assertSame('15.00', $calculator->consumption('150.00', 1000));
        self::assertSame('60.00', $calculator->averagePrice('6000.00', '100.00'));
    }

    public function testWeightedPriceAndPrecision(): void
    {
        $calculator = new FuelConsumptionCalculator();
        self::assertSame('66.67', $calculator->averagePrice('4000.00', '60.00'));
        self::assertSame('1.01', $calculator->averagePrice('2.01', '2.00'));
        self::assertSame('0.00', $calculator->averagePrice('0.01', '9999.99'));
        self::assertSame('9999999999.00', $calculator->averagePrice('99999999.99', '0.01'));
    }
}
