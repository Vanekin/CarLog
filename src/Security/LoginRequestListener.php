<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Firewall\AbstractListener;
use Symfony\Component\Security\Http\Firewall\FirewallListenerInterface;

#[AsDecorator(decorates: 'security.firewall.authenticator.main', priority: -1)]
final class LoginRequestListener extends AbstractListener
{
    public function __construct(
        #[AutowireDecorated] private readonly FirewallListenerInterface $listener,
        private readonly TokenStorageInterface $tokens,
    ) {
    }

    public function supports(Request $request): ?bool
    {
        return $this->listener->supports($request);
    }

    public function authenticate(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if ($request->attributes->get('_route') !== 'app_login') {
            $this->listener->authenticate($event);

            return;
        }

        // Symfony уже обновил пользователя из БД. Для действующей сессии
        // пропускаем повторный вход, перенаправление выполнит контроллер.
        if ($this->tokens->getToken()?->getUser() !== null) {
            return;
        }

        $fields = $request->request->all();
        foreach (['email', 'password', '_csrf_token'] as $key) {
            $value = $fields[$key] ?? null;
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
                $request->request->set($key, '');
            }
        }

        if (str_contains($request->request->getString('email'), "\0")) {
            $request->request->set('email', '');
        }

        // Направление после ошибки задаёт приложение, а не поля запроса.
        $request->attributes->set('_failure_path', null);
        $this->listener->authenticate($event);
    }
}
