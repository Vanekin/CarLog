<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use App\Message\SendVerificationEmail;
use LogicException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

final readonly class VerificationEmailQueue
{
    public function __construct(
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
        #[Autowire('%kernel.secret%')]
        private string $secret,
    ) {
    }

    public function enqueue(User $user, string $actor): void
    {
        $id = $user->getId() ?? throw new LogicException('Сначала сохраните аккаунт.');
        $context = ['userId' => $id, 'actor' => $actor];
        $message = new SendVerificationEmail($id, $this->fingerprint($user));

        try {
            $this->bus->dispatch($message);
        } catch (Throwable $error) {
            $failure = new VerificationQueueException();
            $this->logger->error($failure->getMessage(), $context + ['type' => $error::class]);
            throw $failure;
        }

        $this->logger->info('Письмо подтверждения поставлено в очередь', $context);
    }

    public function fingerprint(User $user): string
    {
        // Отпечаток нужен только для сравнения адреса в очереди. Ссылку подписывает VerifyEmailBundle.
        return hash_hmac('sha256', 'queue:' . $user->getId() . ':' . $user->getEmail(), $this->secret);
    }
}
