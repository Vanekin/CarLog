<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class LoginRequestListener
{
    public function __construct(private UrlGeneratorInterface $urls)
    {
    }

    // Form Login перехватывает POST до контроллера. Обрабатываем его перед firewall (приоритет 8).
    #[AsEventListener(priority: 9)]
    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (
            !$event->isMainRequest()
            || !$request->isMethod('POST')
            || $request->attributes->get('_route') !== 'app_login'
        ) {
            return;
        }

        // Не заменяем текущую сессию повторной отправкой формы из другой вкладки.
        if ($request->hasPreviousSession() && $request->getSession()->has('_security_main')) {
            $event->setResponse(new RedirectResponse($this->urls->generate('app_home')));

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
    }
}
