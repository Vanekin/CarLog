<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final readonly class UserAdminService
{
    public function __construct(
        private UserRepository $users,
        private UserPasswordHasherInterface $hasher,
        private LoggerInterface $logger,
        private EntityManagerInterface $em,
        private VerificationEmailQueue $queue,
    ) {
    }

    public function resendVerification(User $user): bool
    {
        if ($user->isVerified()) {
            return false;
        }

        $this->logger->info('Root запросил повторную отправку письма', [
            'userId' => $user->getId(),
            'actor' => 'root',
        ]);
        $this->queue->enqueue($user, 'root');

        return true;
    }

    /** @return array<string, string> Ошибки по полям или пустой массив при успехе. */
    public function update(
        User $user,
        string $name,
        string $email,
        #[SensitiveParameter] ?string $password,
        bool $verified,
        bool $blocked,
    ): array {
        $name = trim($name);
        $email = User::normalizeEmail($email);
        $emailChanged = $email !== $user->getEmail();
        if ($emailChanged) {
            if ($this->users->loadUserByIdentifier($email) !== null) {
                return ['email' => 'Этот адрес уже зарегистрирован.'];
            }
            $verified = false;
        }

        $events = [];
        if ($name !== $user->getName() || $emailChanged) {
            $events[] = 'Данные пользователя изменены администратором';
        }
        $hash = null;
        if ($password !== null && $password !== '') {
            $hash = $this->hasher->hashPassword($user, $password);
            $events[] = 'Пароль пользователя изменён администратором';
        }
        if ($blocked !== $user->isBlocked()) {
            $events[] = $blocked ? 'Пользователь заблокирован администратором'
                : 'Пользователь разблокирован администратором';
        }
        if ($verified !== $user->isVerified()) {
            $events[] = $verified ? 'Email подтверждён администратором' : 'Подтверждение email снято администратором';
        }
        if ($events === []) {
            return [];
        }

        try {
            $saved = $this->em->wrapInTransaction(function () use ($user, $name, $email, $hash, $verified, $blocked): bool {
                // Параллельное подтверждение старого адреса не должно перейти на новый.
                $before = clone $user;
                $this->em->refresh($user, LockMode::PESSIMISTIC_WRITE);
                if (
                    $before->getEmail() !== $user->getEmail()
                    || $before->isVerified() !== $user->isVerified()
                    || $before->isBlocked() !== $user->isBlocked()
                    || $before->getName() !== $user->getName()
                    || $before->getPassword() !== $user->getPassword()
                ) {
                    return false;
                }

                $user->updateAccount($name, $email, $hash, $verified, $blocked);

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            // Адрес могли занять между проверкой и UPDATE.
            return ['email' => 'Этот адрес уже зарегистрирован.'];
        }

        if (!$saved) {
            return ['' => 'Аккаунт уже изменился. Откройте форму заново.'];
        }

        foreach ($events as $message) {
            $this->logger->info($message, ['targetUserId' => $user->getId(), 'actor' => 'root']);
        }

        if ($emailChanged) {
            $this->queue->enqueue($user, 'root');
        }

        return [];
    }
}
