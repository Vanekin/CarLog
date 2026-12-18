<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\MaintenancePredictor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MaintenancePredictorTest extends TestCase
{
    /** @return iterable<array{int, int, ?int, int, int}> */
    public static function readings(): iterable
    {
        yield [120000, 130000, 125000, 135000, 5000];
        yield [120000, 125000, null, 130000, 5000];
        yield [0, 3000, null, 10000, 7000];
        yield [120000, 123000, 115000, 125000, 2000];
        yield [100, 200, 0, 10000, 9800];
        yield [120000, 132500, 120000, 130000, -2500];
        yield [2147483647, 2147483647, null, 2147493647, 10000];
    }

    #[DataProvider('readings')]
    public function testBase(int $initial, int $current, ?int $last, int $next, int $remaining): void
    {
        $result = (new MaintenancePredictor())->predict($initial, $current, 10000, $last);
        self::assertSame($last, $result->last);
        self::assertSame($last === null, $result->fromPurchase);
        self::assertSame($next, $result->next);
        self::assertSame($remaining, $result->remaining);
    }

    /** @return iterable<array{int, int, string}> */
    public static function boundaries(): iterable
    {
        foreach ([5000, 7500, 10000, 15000, 20000, 7509] as $interval) {
            $limit = intdiv($interval, 10);
            yield [$interval, $limit + 1, 'normal'];
            yield [$interval, $limit, 'soon'];
        }
        yield [10000, 1, 'soon'];
        yield [10000, 0, 'due'];
        yield [10000, -1, 'overdue'];
        yield [10000, -50000, 'overdue'];
    }

    #[DataProvider('boundaries')]
    public function testState(int $interval, int $remaining, string $state): void
    {
        $result = (new MaintenancePredictor())->predict(0, $interval - $remaining, $interval, 0);
        self::assertSame($state, $result->state);
        self::assertSame($interval, $result->next);
        self::assertSame($remaining, $result->remaining);
        self::assertSame(max(0, -$remaining), $result->overdue);
    }
}
