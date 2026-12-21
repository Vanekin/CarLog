<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

final readonly class UserRegistrationService
{
    public function __construct(
        private UserRepository $users,
        private PasswordHasherFactoryInterface $hashers,
        private LoggerInterface $logger,
        private VerificationEmailQueue $queue,
    ) {
    }

    /** Возвращает null, если адрес уже занят. */
    public function register(string $name, string $email, #[SensitiveParameter] string $plainPassword): ?User
    {
        if ($this->users->loadUserByIdentifier($email) !== null) {
            return null;
        }

        $hash = $this->hashers->getPasswordHasher(User::class)->hash($plainPassword);
        $user = new User($email, trim($name), $hash);

        try {
            $this->users->save($user);
        } catch (UniqueConstraintViolationException) {
            // Другой запрос мог зарегистрировать тот же email после проверки.
            return null;
        }

        $this->logger->info('Пользователь зарегистрирован', ['userId' => $user->getId()]);
        $this->queue->enqueue($user, 'registration');

        return $user;
    }
}
