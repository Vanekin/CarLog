<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\SendReminderEmail;
use App\Repository\ReminderRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

final readonly class ReminderFailureListener
{
    public function __construct(
        private ReminderRepository $reminders,
        private LoggerInterface $logger,
    ) {
    }

    #[AsEventListener]
    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        $envelope = $event->getEnvelope();
        $message = $envelope->getMessage();
        if (!$message instanceof SendReminderEmail) {
            return;
        }
        $context = [
            'reminderId' => $message->reminderId,
            'version' => $message->version,
            'attempt' => 1 + RedeliveryStamp::getRetryCountFromEnvelope($envelope),
            'type' => ($event->getThrowable()->getPrevious() ?? $event->getThrowable())::class,
        ];
        if ($event->willRetry()) {
            $this->logger->warning('Ошибка отправки напоминания, назначен повтор', $context);

            return;
        }
        if ($this->reminders->failQueued($message->reminderId, $message->version)) {
            $this->logger->error('Попытки отправки напоминания исчерпаны', $context);
        }
    }
}
