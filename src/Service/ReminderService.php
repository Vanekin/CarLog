<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Car;
use App\Entity\Reminder;
use App\Repository\RecordRepository;
use App\Repository\ReminderRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class ReminderService
{
    public function __construct(
        private EntityManagerInterface $em,
        private ReminderRepository $reminders,
        private RecordRepository $records,
        private StatisticsService $statistics,
        private LoggerInterface $logger,
    ) {
    }

    /** @return array{title: string, dueMileage: ?int} */
    public function maintenance(Car $car): array
    {
        $last = $this->records->garageMaintenance($car->getOwner(), $car);
        $next = $this->statistics->maintenance($car, $last[$car->getId()] ?? null)->next;

        return [
            'title' => 'Техническое обслуживание',
            'dueMileage' => $next >= $car->getCurrentMileage() && $next <= CarService::MAX_MILEAGE ? $next : null,
        ];
    }

    /** @return array<string, string> */
    public function save(
        Car $car,
        string $title,
        ?DateTimeImmutable $dueDate,
        ?int $dueMileage,
        ?Reminder $reminder = null,
    ): array {
        $new = $reminder === null;
        $errors = $this->em->wrapInTransaction(function () use ($car, $title, $dueDate, $dueMileage, &$reminder): array {
            $this->checkAccess($car, $reminder);
            if ($reminder !== null && !$reminder->getStatus()->editable()) {
                throw new AccessDeniedException();
            }
            $errors = ReminderRules::errors(new DateTimeImmutable('today'), $car->getCurrentMileage(), $dueDate, $dueMileage);
            if ($errors !== []) {
                return $errors;
            }
            if ($reminder === null) {
                $reminder = new Reminder($car, $title, $dueDate, $dueMileage);
                $this->em->persist($reminder);
            } else {
                $reminder->edit($title, $dueDate, $dueMileage);
            }

            return [];
        });
        if ($errors === [] && $reminder !== null) {
            $this->logger->info($new ? 'Напоминание создано' : 'Напоминание изменено', [
                'carId' => $car->getId(), 'reminderId' => $reminder->getId(),
            ]);
        }

        return $errors;
    }

    public function delete(Reminder $reminder): void
    {
        $id = $reminder->getId();
        $this->em->wrapInTransaction(function () use ($reminder): void {
            $this->checkAccess($reminder->getCar(), $reminder);
            if (!$reminder->getStatus()->deletable()) {
                throw new AccessDeniedException();
            }
            $this->em->remove($reminder);
        });
        $this->logger->info('Напоминание удалено', ['reminderId' => $id]);
    }

    private function checkAccess(Car $car, ?Reminder $reminder): void
    {
        $owner = $car->getOwner();
        if ($reminder === null) {
            if (!$this->reminders->lockCar($car)) {
                throw new AccessDeniedException();
            }
        } elseif ($this->reminders->locked((int) $reminder->getId()) !== $reminder || $reminder->getCar() !== $car) {
            throw new AccessDeniedException();
        }
        if ($car->getOwner() !== $owner || $owner->isBlocked() || !$owner->isVerified()) {
            throw new AccessDeniedException();
        }
    }
}
