<?php

declare(strict_types=1);

namespace App\Security;

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

final readonly class ApiExceptionListener
{
    public function __construct(private TokenStorageInterface $tokens, private LoggerInterface $logger)
    {
    }

    // До обработчика Security, который перенаправляет гостя на HTML-форму входа.
    #[AsEventListener(priority: 10)]
    public function __invoke(ExceptionEvent $event): void
    {
        if (!str_starts_with(rawurldecode($event->getRequest()->getPathInfo()), '/api/')) {
            return;
        }

        $error = $event->getThrowable();
        $status = match (true) {
            $error instanceof AuthenticationException => 401,
            $error instanceof AccessDeniedException => $this->tokens->getToken()?->getUser() === null ? 401 : 403,
            $error instanceof HttpExceptionInterface => $error->getStatusCode(),
            default => 500,
        };
        // setResponse останавливает событие до штатного логгера Symfony.
        // В сообщении исключения и параметрах запроса могут быть секреты.
        if ($status >= 500) {
            $this->logger->error('Ошибка API {route} — {type} в {file}, строка {line}', [
                'route' => $event->getRequest()->attributes->get('_route'),
                'type' => $error::class,
                'file' => basename($error->getFile()),
                'line' => $error->getLine(),
            ]);
        }

        [$code, $message] = match ($status) {
            400 => ['bad_request', 'Некорректный запрос.'],
            401 => ['unauthorized', 'Ваша сессия завершена. Войдите в систему повторно.'],
            403 => ['access_denied', 'Доступ запрещён.'],
            404 => ['not_found', 'Объект не найден.'],
            405 => ['method_not_allowed', 'Метод не поддерживается.'],
            409 => ['conflict', 'Запись уже изменилась. Обновите страницу.'],
            422 => ['invalid_filters', 'Проверьте параметры фильтра.'],
            default => ['server_error', 'Внутренняя ошибка сервера.'],
        };
        $headers = $status === 405 && $error instanceof HttpExceptionInterface ? $error->getHeaders() : [];
        $event->setResponse(new JsonResponse(['error' => compact('code', 'message')], $status, $headers));
    }
}
