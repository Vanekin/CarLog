<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\SendVerificationEmail;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

final readonly class VerificationFailureListener
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    // Штатный обработчик с приоритетом 100 уже принял решение о повторе.
    #[AsEventListener]
    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        $envelope = $event->getEnvelope();
        $message = $envelope->getMessage();
        if (!$message instanceof SendVerificationEmail) {
            return;
        }

        $context = [
            'userId' => $message->userId,
            'queue' => $event->getReceiverName(),
            'attempt' => 1 + RedeliveryStamp::getRetryCountFromEnvelope($envelope),
            'type' => ($event->getThrowable()->getPrevious() ?? $event->getThrowable())::class,
        ];
        if ($event->willRetry()) {
            $this->logger->warning('Ошибка отправки подтверждения, назначен повтор', $context);
        } else {
            $this->logger->error('Попытки отправки подтверждения исчерпаны', $context);
        }
    }
}
