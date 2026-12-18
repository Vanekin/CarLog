<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Car;
use App\Entity\Record;
use App\Entity\User;
use App\Repository\CategoryRepository;
use App\Repository\CarRepository;
use App\Repository\RecordRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final readonly class CarService
{
    public const MAX_MILEAGE = 2_147_483_647; // PostgreSQL INTEGER
    private const DUPLICATE_VIN = 'В вашем гараже уже есть автомобиль с таким VIN.';

    public function __construct(
        private CarRepository $cars,
        private RecordRepository $records,
        private CategoryRepository $categories,
        private EntityManagerInterface $em,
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
        if ($mileage <= 0 || $mileage > self::MAX_MILEAGE) {
            return false;
        }

        return $this->em->wrapInTransaction(function () use ($car, $mileage): bool {
            if (!$this->cars->increaseMileage($car, $mileage)) {
                return false;
            }

            $this->logMileage($car, null);

            return true;
        });
    }

    private function logMileage(Car $car, ?string $description): void
    {
        $this->em->persist(new Record(
            $car,
            $this->categories->mileage(),
            new DateTimeImmutable('today'),
            $car->getCurrentMileage(),
            '0.00',
            $description,
        ));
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

        if ($data['ownershipStartDate']->setTime(0, 0) > new DateTimeImmutable('today')) {
            $errors['ownershipStartDate'] = 'Дата покупки не может быть в будущем.';
        }
        if ($data['serviceIntervalKm'] <= 0) {
            $errors['serviceIntervalKm'] = 'Интервал ТО должен быть больше нуля.';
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

        try {
            return $this->em->wrapInTransaction(function () use ($owner, $data, $car): array {
                if ($car === null) {
                    $car = new Car($owner, ...$data);
                    $this->em->persist($car);
                    if ($car->getCurrentMileage() > $car->getInitialMileage()) {
                        $this->logMileage($car, 'При добавлении автомобиля');
                    }
                } else {
                    $previous = $car->getCurrentMileage();
                    $this->em->refresh($car, LockMode::PESSIMISTIC_WRITE);
                    if ($car->getCurrentMileage() !== $previous) {
                        return ['currentMileage' => 'Пробег уже изменился. Откройте форму заново.'];
                    }

                    $car->updateDetails(...$data);
                    if ($previous !== $car->getCurrentMileage()) {
                        $this->logMileage($car, 'Корректировка пробега');
                    }
                }

                return [];
            });
        } catch (UniqueConstraintViolationException) {
            // Параллельное сохранение могло занять VIN после проверки.
            return ['vin' => self::DUPLICATE_VIN];
        }
    }

    public function delete(Car $car): void
    {
        $this->cars->remove($car);
    }
}
