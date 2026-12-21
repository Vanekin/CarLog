<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Core\Exception\DisabledException;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\TokenDeauthenticatedEvent;

final readonly class LoginLogListener
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    #[AsEventListener]
    public function success(LoginSuccessEvent $event): void
    {
        // Stateless Basic проверяет пароль заново на каждом запросе.
        $user = $event->getUser();
        if ($user instanceof User) {
            $this->logger->info('Пользователь вошёл в систему', ['userId' => $user->getId()]);
        }
    }

    #[AsEventListener]
    public function revoked(TokenDeauthenticatedEvent $event): void
    {
        // В токене есть прежние данные. Причину отзыва без запроса к БД не угадываем.
        $user = $event->getOriginalToken()->getUser();
        if ($user instanceof User) {
            $this->logger->warning('Доступ по прежней сессии отклонён', ['userId' => $user->getId()]);
        }
    }

    #[AsEventListener]
    public function failure(LoginFailureEvent $event): void
    {
        if ($event->getFirewallName() === 'admin') {
            $this->logger->warning('Неудачная попытка входа Root');

            return;
        }

        $error = $event->getException();
        if ($error instanceof DisabledException || $error->getPrevious() instanceof DisabledException) {
            $this->logger->warning('Вход заблокированного пользователя отклонён');

            return;
        }

        $this->logger->warning('Неудачная попытка входа пользователя');
    }
}
