<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\Car;
use App\Entity\Reminder;
use App\Entity\User;
use App\Enum\ReminderStatus;
use App\Service\ReminderRules;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReminderRulesTest extends TestCase
{
    /** @return iterable<array{string, ?string, ?int, bool}> */
    public static function conditions(): iterable
    {
        foreach ([4 => false, 3 => true, 2 => true, 0 => true, -1 => true] as $days => $expected) {
            yield ['2026-12-22', "$days days", null, $expected];
        }
        foreach ([501 => false, 500 => true, 499 => true, 0 => true, -1 => true] as $km => $expected) {
            yield ['2026-12-22', null, 130000 + $km, $expected];
        }
        yield ['2026-12-22', null, null, false];
        yield ['2026-12-22', '+4 days', 130501, false];
        yield ['2026-12-22', '+3 days', 130501, true];
        yield ['2026-12-22', '+4 days', 130500, true];
        yield ['2026-12-22', '+3 days', 130500, true];
        yield ['2026-12-30', '2027-01-02', null, true];
        yield ['2026-04-29', '2026-05-02', null, true];
        yield ['2028-02-26', '2028-02-29', null, true];
        yield ['2028-02-26', '2028-03-01', null, false];
    }

    #[DataProvider('conditions')]
    public function testConditions(string $today, ?string $date, ?int $mileage, bool $expected): void
    {
        $now = new DateTimeImmutable("$today 23:59");
        $due = $date === null ? null : $now->modify($date);
        self::assertSame($expected, ReminderRules::reached($now, 130000, $due, $mileage));
    }

    public function testBoundariesAndRussianText(): void
    {
        $now = new DateTimeImmutable('2026-12-22 12:00');
        self::assertSame([], ReminderRules::errors($now, 0, $now->setTime(0, 0), 0));
        self::assertTrue(ReminderRules::reached($now->setTime(0, 0), 0, $now->modify('+3 days'), null));
        self::assertTrue(ReminderRules::reached($now, 2147483647, null, 2147483647));
        self::assertSame([], ReminderRules::errors($now, 500, null, 500));
        self::assertCount(1, ReminderRules::errors($now, 0, null, null));
        self::assertCount(1, ReminderRules::errors($now, 0, null, -1));
        self::assertCount(2, ReminderRules::errors($now, 10, $now->modify('-1 day'), 9));
        self::assertSame(['Сегодня', 'Пробег достигнут'], ReminderRules::remaining($now, 0, $now, 0));
        foreach ([-2 => 'Просрочено на 2 дня', 3 => 'Осталось 3 дня', 11 => 'Осталось 11 дней',
            21 => 'Остался 21 день', 112 => 'Осталось 112 дней'] as $days => $line) {
            self::assertSame(
                [$line, 'Просрочено на 150 км'],
                ReminderRules::remaining($now, 150, $now->modify("$days days"), 0),
            );
        }
    }

    public function testEditingAndHistory(): void
    {
        $now = new DateTimeImmutable('2026-12-22');
        $owner = new User('owner@example.test', 'Тест', bin2hex(random_bytes(16)));
        $car = new Car($owner, 'А', 'Б', 2020, 'Газ', $now, 0, 0, 10000);
        $item = new Reminder($car, 'ТО', null, 0);
        self::assertEquals(ReminderStatus::Pending, $item->getStatus());
        self::assertNull($item->getSentAt());
        self::assertNotSame($item, new Reminder($car, 'ТО', null, 0));
        $status = new \ReflectionProperty(Reminder::class, 'status');
        foreach (ReminderStatus::cases() as $state) {
            $status->setValue($item, $state);
            self::assertSame($state !== ReminderStatus::Queued, $state->deletable());
            if (in_array($state, [ReminderStatus::Pending, ReminderStatus::Failed], true)) {
                $item->edit('Замена', $now, 100);
                self::assertSame(['Замена', $now, 100], [$item->getTitle(), $item->getDueDate(), $item->getDueMileage()]);
                self::assertSame(ReminderStatus::Pending, $item->getStatus());
                self::assertNull($item->getSentAt());
            } else {
                try {
                    $item->edit('Другое', null, 500);
                    self::fail('Недоступная правка');
                } catch (\LogicException) {
                    self::assertSame($state, $item->getStatus());
                }
            }
        }
    }
}
