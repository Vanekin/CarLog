<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Car;
use App\Entity\User;
use App\Repository\CarRepository;
use App\Repository\RecordRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

final readonly class CarService
{
    public const MAX_MILEAGE = 2_147_483_647; // PostgreSQL INTEGER
    private const DUPLICATE_VIN = 'В вашем гараже уже есть автомобиль с таким VIN.';

    public function __construct(
        private CarRepository $cars,
        private RecordRepository $records,
    ) {
    }

    public function ownershipMileage(Car $car): int
    {
        return $car->getCurrentMileage() - $car->getInitialMileage();
    }

    public function hasMileageConflicts(Car $car): bool
    {
        return $this->records->hasMileageOutside($car, $car->getInitialMileage(), $car->getCurrentMileage());
    }

    public function increaseMileage(Car $car, int $mileage): bool
    {
        // После полной правки в другом запросе показание в памяти может устареть.
        // Строгое увеличение проверяет сам UPDATE по значению в БД.
        return $mileage > 0
            && $mileage <= self::MAX_MILEAGE
            && $this->cars->increaseMileage($car, $mileage);
    }

    /**
     * @param array{brand: string, model: string, year: int, fuelType: string, ownershipStartDate: DateTimeImmutable,
     *     initialMileage: int, currentMileage: int, serviceIntervalKm: int, vin: ?string,
     *     lastServiceMileageAtPurchase: ?int} $data
     * @return array<string, string> Ошибки по полям. Пустой массив означает успешное сохранение.
     */
    public function save(User $owner, array $data, ?Car $car = null): array
    {
        $errors = [];
        $initial = $data['initialMileage'];
        $lastService = $data['lastServiceMileageAtPurchase'];
        if ($initial < 0 || $initial > self::MAX_MILEAGE) {
            $errors['initialMileage'] = 'Недопустимый пробег при покупке.';
        }
        if ($data['currentMileage'] < $initial) {
            $errors['currentMileage'] = 'Текущий пробег не может быть меньше пробега при покупке.';
        }
        if ($data['currentMileage'] > self::MAX_MILEAGE) {
            $errors['currentMileage'] = 'Пробег превышает диапазон целого числа.';
        }
        if ($lastService !== null && ($lastService < 0 || $lastService > $initial)) {
            $errors['lastServiceMileageAtPurchase'] = 'Укажите пробег от нуля до пробега при покупке включительно.';
        }

        // Из истории только даты ограничивают правку автомобиля.
        $date = $data['ownershipStartDate'];
        if ($car !== null && $date > $car->getOwnershipStartDate() && $this->records->hasBefore($car, $date)) {
            $errors['ownershipStartDate'] = 'В бортжурнале есть записи раньше выбранной даты покупки.';
        }

        $vin = Car::normalizeVin($data['vin']);
        if (
            $vin !== null
            && $vin !== $car?->getVin()
            && $this->cars->vinTaken($car?->getOwner() ?? $owner, $vin, $car)
        ) {
            $errors['vin'] = self::DUPLICATE_VIN;
        }
        if ($errors !== []) {
            return $errors;
        }

        // Поля проверенной формы совпадают с именованными аргументами.
        if ($car === null) {
            $car = new Car($owner, ...$data);
        } else {
            $car->updateDetails(...$data);
        }

        try {
            $this->cars->save($car);
        } catch (UniqueConstraintViolationException) {
            // Параллельное сохранение могло занять VIN после проверки.
            return ['vin' => self::DUPLICATE_VIN];
        }

        return [];
    }

    public function delete(Car $car): void
    {
        $this->cars->remove($car);
    }
}
