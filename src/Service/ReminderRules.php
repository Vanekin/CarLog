<?php

declare(strict_types=1);

namespace App\Service;

use DateTimeImmutable;

final class ReminderRules
{
    public const DAYS_BEFORE = 3;
    public const MILEAGE_BEFORE = 500;

    public static function deadline(DateTimeImmutable $today): DateTimeImmutable
    {
        return $today->setTime(0, 0)->modify('+' . self::DAYS_BEFORE . ' days');
    }

    public static function reached(
        DateTimeImmutable $today,
        int $current,
        ?DateTimeImmutable $date,
        ?int $mileage,
    ): bool {
        return ($date !== null && $date->setTime(0, 0) <= self::deadline($today))
            || ($mileage !== null && $mileage <= $current + self::MILEAGE_BEFORE);
    }

    /** @return array<string, string> */
    public static function errors(
        DateTimeImmutable $today,
        int $current,
        ?DateTimeImmutable $date,
        ?int $mileage,
    ): array {
        $errors = [];
        if ($date === null && $mileage === null) {
            $errors['dueDate'] = 'Укажите дату события или пробег автомобиля.';
        }
        if ($date !== null && $date < $today->setTime(0, 0)) {
            $errors['dueDate'] = 'Дата события не может быть раньше сегодняшнего дня.';
        }
        if ($mileage !== null && $mileage < $current) {
            $errors['dueMileage'] = 'Пробег события не может быть меньше текущего пробега автомобиля.';
        }

        return $errors;
    }

    /** @return list<string> */
    public static function remaining(
        DateTimeImmutable $today,
        int $current,
        ?DateTimeImmutable $date,
        ?int $mileage,
    ): array {
        $lines = [];
        if ($date !== null) {
            $days = (int) $today->setTime(0, 0)->diff($date->setTime(0, 0))->format('%r%a');
            $n = abs($days);
            $unit = match (true) {
                $n % 100 >= 11 && $n % 100 <= 14 => 'дней',
                $n % 10 === 1 => 'день',
                $n % 10 >= 2 && $n % 10 <= 4 => 'дня',
                default => 'дней',
            };
            $lines[] = match (true) {
                $days === 0 => 'Сегодня',
                $days < 0 => "Просрочено на $n $unit",
                $unit === 'день' => "Остался $n день",
                default => "Осталось $n $unit",
            };
        }
        if ($mileage !== null) {
            $km = number_format(abs($mileage - $current), 0, ',', ' ');
            $lines[] = match (true) {
                $mileage === $current => 'Пробег достигнут',
                $mileage < $current => "Просрочено на $km км",
                default => "Осталось $km км",
            };
        }

        return $lines;
    }
}
