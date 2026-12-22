<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Reminder;
use App\Message\SendReminderEmail;
use App\Repository\ReminderRepository;
use App\Service\ReminderRules;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\ExceptionInterface as MailerException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Exception\ExceptionInterface as MimeException;
use Throwable;

#[AsMessageHandler]
final readonly class SendReminderEmailHandler
{
    public function __construct(
        private ReminderRepository $reminders,
        private EntityManagerInterface $em,
        private MailerInterface $mailer,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(SendReminderEmail $message): void
    {
        try {
            $result = $this->em->getConnection()->transactional(fn () => $this->deliver($message));
        } catch (MailerException | MimeException $error) {
            // В ErrorDetailsStamp не должны попасть адрес и ответ SMTP.
            throw new TransportException('Ошибка отправки напоминания (' . $error::class . ').', (int) $error->getCode());
        } catch (Throwable $error) {
            // PostgreSQL при ошибке ограничения может вернуть содержимое строки.
            throw new \RuntimeException('Ошибка обработки напоминания (' . $error::class . ').');
        }
        $context = ['reminderId' => $message->reminderId, 'version' => $message->version];
        if ($result === 'sent') {
            $this->logger->info('Письмо-напоминание передано почтовому транспорту', $context);
        } elseif ($result === 'stale') {
            $this->logger->info('Устаревшая задача напоминания пропущена', $context);
        } else {
            $this->logger->warning('Отправка напоминания отклонена', $context + ['reason' => $result]);
        }
    }

    private function deliver(SendReminderEmail $message): string
    {
        $reminder = $this->reminders->forDelivery($message->reminderId, $message->version);
        if (!$reminder?->isQueued($message->version)) {
            return 'stale';
        }
        $owner = $reminder->getCar()->getOwner();
        if ($owner->isBlocked() || !$owner->isVerified()) {
            $reminder->finish(false);
            $this->em->flush();

            return $owner->isBlocked() ? 'blocked' : 'unverified';
        }
        $this->send($reminder);
        $reminder->finish(true);
        $this->em->flush();

        return 'sent';
    }

    private function send(Reminder $reminder): void
    {
        $car = $reminder->getCar();
        $owner = $car->getOwner();
        $remaining = ReminderRules::remaining(
            new DateTimeImmutable('today'),
            $car->getCurrentMileage(),
            $reminder->getDueDate(),
            $reminder->getDueMileage(),
        );
        $email = (new TemplatedEmail())
            ->from(new Address('noreply@bortjournal.local', 'Бортжурнал'))
            ->to($owner->getEmail())
            ->subject('Бортжурнал — напоминание об автомобиле')
            ->htmlTemplate('email/reminder.html.twig')
            ->textTemplate('email/reminder.txt.twig')
            ->context(compact('car', 'reminder', 'remaining') + ['name' => $owner->getName()]);
        $this->mailer->send($email);
    }
}
