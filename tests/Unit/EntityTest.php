<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\Car;
use App\Entity\Category;
use App\Entity\Record;
use App\Entity\Reminder;
use App\Entity\User;
use App\Enum\ReminderStatus;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class EntityTest extends TestCase
{
    private function car(?string $vin): Car
    {
        $owner = new User('owner@example.test', 'Владелец', bin2hex(random_bytes(32)));

        return new Car($owner, 'Марка', 'Модель', 2025, 'Бензин', new DateTimeImmutable(), 0, 0, 10000, $vin);
    }

    public function testVinIsNormalized(): void
    {
        self::assertNull($this->car(null)->getVin());
        self::assertNull($this->car('   ')->getVin());
        self::assertSame('ABC12345678901234', $this->car(' abc12345678901234 ')->getVin());
    }

    public function testInitialStateAndRelations(): void
    {
        $car = $this->car(null);
        $owner = $car->getOwner();
        self::assertNull($owner->getId());
        self::assertSame(['ROLE_USER'], $owner->getRoles());
        self::assertFalse($owner->isVerified());
        self::assertFalse($owner->isBlocked());
        self::assertNull($car->getLastServiceMileageAtPurchase());

        $reminder = new Reminder($car, 'ТО', dueMileage: 0);
        self::assertSame($car, $reminder->getCar());
        self::assertSame(ReminderStatus::Pending, $reminder->getStatus());
        self::assertNull($reminder->getSentAt());

        $category = new Category('Прочее', 'other', false);
        $record = new Record($car, $category, new DateTimeImmutable(), 0, '0.10');
        self::assertSame($car, $record->getCar());
        self::assertSame($category, $record->getCategory());
        self::assertSame('0.10', $record->getAmount());
        self::assertNull($record->getLiters());
    }
}
