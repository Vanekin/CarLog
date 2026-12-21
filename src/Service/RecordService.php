<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Car;
use App\Entity\Category;
use App\Entity\Record;
use App\Repository\RecordRepository;
use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

final readonly class RecordService
{
    public function __construct(
        private RecordRepository $records,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param array{category: Category, date: DateTimeImmutable, mileage: int, amount: ?string,
     *     liters: ?string, description: ?string, prefilledMileage?: string} $data
     * @return array<string, string> Ошибки по полям
     */
    public function save(Car $car, array $data, ?Record $record = null): array
    {
        $category = $data['category'];
        $amount = $category->isMileage() ? '0.00' : $this->decimal($data['amount'], 8);
        $liters = $category->isFuel() ? $this->decimal($data['liters'], 4) : null;
        $errors = [];
        if ($amount === null) {
            $errors['amount'] = 'Введите сумму от 0 до 99 999 999,99 ₽ с точностью до двух знаков.';
        }
        if ($category->isFuel() && ($liters === null || $liters === '0.00')) {
            $errors['liters'] = 'Введите от 0,01 до 9 999,99 л с точностью до двух знаков.';
        }
        if ($data['date']->setTime(0, 0) > new DateTimeImmutable('today')) {
            $errors['date'] = 'Дата события не может быть в будущем.';
        }
        if ($data['mileage'] < 0 || $data['mileage'] > CarService::MAX_MILEAGE) {
            $errors['mileage'] = 'Недопустимый пробег.';
        }
        if ($amount === null || $errors !== []) {
            return $errors;
        }

        $prefilled = (int) ($data['prefilledMileage'] ?? $car->getCurrentMileage());
        unset($data['prefilledMileage']);
        $data['amount'] = $amount;
        $data['liters'] = $liters;

        $creating = $record === null;
        $errors = $this->em->wrapInTransaction(function () use ($car, &$record, $data, $prefilled): array {
            $this->em->refresh($car, LockMode::PESSIMISTIC_WRITE);
            $previous = $record?->getMileage();
            if ($record === null) {
                if ($data['mileage'] === $prefilled && $prefilled > $car->getCurrentMileage()) {
                    return ['mileage' => 'Пробег автомобиля уменьшился. Проверьте показание или откройте форму заново.'];
                }
                $record = new Record($car, ...$data);
                $this->em->persist($record);
            } else {
                if ($record->getCar() !== $car || !$this->unchanged($record)) {
                    return ['mileage' => 'Запись уже изменилась. Откройте бортжурнал заново.'];
                }
                $before = $this->details($record);
                $record->update(...$data);
                if ($before === $this->details($record)) {
                    $record = null;

                    return [];
                }
            }

            $new = $data['mileage'];
            if ($previous === null || $new > $previous) {
                $car->setCurrentMileage(max($car->getCurrentMileage(), $new));
            } elseif ($new < $previous) {
                $this->recalculate($car, $previous);
            }

            return [];
        });
        if ($errors === [] && $record !== null) {
            $this->logger->info($creating ? 'Запись создана' : 'Запись изменена', $this->context($record) + [
                'category' => $category->getSlug(),
            ]);
        }

        return $errors;
    }

    /** @return array{userId: ?int, carId: ?int, recordId: ?int} */
    private function context(Record $record): array
    {
        $car = $record->getCar();

        return ['userId' => $car->getOwner()->getId(), 'carId' => $car->getId(), 'recordId' => $record->getId()];
    }

    public function delete(Record $record): bool
    {
        $context = $this->context($record);
        $deleted = $this->em->wrapInTransaction(function () use ($record): bool {
            $car = $record->getCar();
            $this->em->refresh($car, LockMode::PESSIMISTIC_WRITE);
            if (!$this->unchanged($record)) {
                return false;
            }

            $previous = $record->getMileage();
            $this->em->remove($record);
            $this->recalculate($car, $previous);

            return true;
        });
        if ($deleted) {
            $this->logger->info('Запись удалена', $context);
        }

        return $deleted;
    }

    /** @return list<Category|int|string|null> */
    private function details(Record $record): array
    {
        // Категории одной транзакции загружены тем же EntityManager.
        return [
            $record->getCategory(), $record->getDate()->format('Y-m-d'), $record->getMileage(),
            $record->getAmount(), $record->getLiters(), $record->getDescription(),
        ];
    }

    private function unchanged(Record $record): bool
    {
        $previous = $record->getMileage();

        return $this->records->refreshForEdit($record) && $previous === $record->getMileage();
    }

    private function recalculate(Car $car, int $previous): void
    {
        if ($previous !== $car->getCurrentMileage()) {
            return;
        }

        // MAX должен видеть исправленную историю. Транзакция всё ещё открыта.
        $this->em->flush();
        $maximum = $this->records->maximumAtMost($car, $previous);
        $car->setCurrentMileage(max($car->getInitialMileage(), $maximum ?? 0));
    }

    private function decimal(?string $value, int $digits): ?string
    {
        if (!preg_match('/^([0-9]+)(?:[.,]([0-9]{1,2}))?$/D', $value ?? '', $parts)) {
            return null;
        }

        $whole = ltrim($parts[1], '0');
        if (strlen($whole) > $digits) {
            return null;
        }

        return ($whole === '' ? '0' : $whole) . '.' . str_pad($parts[2] ?? '', 2, '0');
    }
}
