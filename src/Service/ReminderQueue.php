<?php

declare(strict_types=1);

namespace App\Service;

use App\Message\SendReminderEmail;
use App\Repository\ReminderRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Throwable;

final readonly class ReminderQueue
{
    public function __construct(
        private Connection $db,
        private ReminderRepository $reminders,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    /** @return array{found:int, queued:int, rejected:int, errors:int} */
    public function run(DateTimeImmutable $today): array
    {
        $stats = ['found' => 0, 'queued' => 0, 'rejected' => 0, 'errors' => 0];
        $cursor = 0;
        while (true) {
            try {
                $ids = $this->reminders->candidates($today, $cursor);
            } catch (Throwable $error) {
                ++$stats['errors'];
                $this->logger->error('Ошибка поиска напоминаний', ['type' => $error::class]);
                break;
            }
            if ($ids === []) {
                break;
            }
            foreach ($ids as $id) {
                $cursor = $id;
                ++$stats['found'];
                $context = ['reminderId' => $id];
                try {
                    $result = $this->db->transactional(fn () => $this->enqueue($id, $today));
                } catch (Throwable $error) {
                    ++$stats['errors'];
                    $this->logger->error('Ошибка постановки напоминания в очередь', $context + ['type' => $error::class]);
                    continue;
                }
                if ($result === null) {
                    // Пока ждали блокировку, состояние изменилось.
                    --$stats['found'];
                } elseif ($result === 'queued') {
                    ++$stats['queued'];
                    $this->logger->info('Напоминание поставлено в очередь', $context);
                } else {
                    ++$stats['rejected'];
                    $this->logger->warning('Отправка напоминания отклонена', $context + ['reason' => $result]);
                }
            }
        }
        $this->logger->info('Проверка напоминаний выполнена', $stats);

        return $stats;
    }

    private function enqueue(int $id, DateTimeImmutable $today): ?string
    {
        $row = $this->reminders->lockPending($id);
        if (!$row) {
            return null;
        }
        $date = $row['due_date'] === null ? null : new DateTimeImmutable($row['due_date']);
        if (!ReminderRules::reached($today, $row['current_mileage'], $date, $row['due_mileage'])) {
            return null;
        }
        if ($row['is_blocked'] || !$row['is_verified']) {
            $this->reminders->setDispatch($id, null);

            return $row['is_blocked'] ? 'blocked' : 'unverified';
        }

        // Doctrine Transport использует то же соединение. Обе записи фиксируются вместе.
        $version = $row['dispatch_version'] + 1;
        $this->reminders->setDispatch($id, $version);
        $envelope = $this->bus->dispatch(new SendReminderEmail($id, $version));
        if (!$envelope->last(TransportMessageIdStamp::class)) {
            throw new \RuntimeException('Транспорт не подтвердил постановку.');
        }

        return 'queued';
    }
}
