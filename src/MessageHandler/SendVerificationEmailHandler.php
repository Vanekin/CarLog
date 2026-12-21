<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\SendVerificationEmail;
use App\Repository\UserRepository;
use App\Service\VerificationEmailQueue;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\ExceptionInterface as MailerException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Exception\ExceptionInterface as MimeException;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

#[AsMessageHandler]
final readonly class SendVerificationEmailHandler
{
    public function __construct(
        private UserRepository $users,
        private VerificationEmailQueue $queue,
        private VerifyEmailHelperInterface $helper,
        private MailerInterface $mailer,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(SendVerificationEmail $message): void
    {
        $user = $this->users->forVerification($message->userId);
        $context = ['userId' => $message->userId];
        if (
            $user === null || $user->isVerified()
            || !hash_equals($message->emailFingerprint, $this->queue->fingerprint($user))
        ) {
            $this->logger->info('Устаревшая задача подтверждения пропущена', $context);

            return;
        }

        $signature = $this->helper->generateSignature(
            'app_verify_email',
            (string) $message->userId,
            $user->getEmail(),
            ['id' => $message->userId],
        );
        try {
            $email = (new TemplatedEmail())
                ->from(new Address('noreply@bortjournal.local', 'Бортжурнал'))
                ->to($user->getEmail())
                ->subject('Подтверждение электронной почты — Бортжурнал')
                ->htmlTemplate('email/verification.html.twig')
                ->textTemplate('email/verification.txt.twig')
                ->context(['name' => $user->getName(), 'url' => $signature->getSignedUrl()]);

            $this->mailer->send($email);
        } catch (MailerException | MimeException $error) {
            // Messenger сохраняет текст и цепочку исключений в очереди. Ответ SMTP может содержать адрес.
            throw new TransportException('Ошибка отправки письма (' . $error::class . ').', (int) $error->getCode());
        }

        $this->logger->info('Письмо подтверждения передано почтовому транспорту', $context);
    }
}
