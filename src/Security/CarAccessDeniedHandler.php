<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Authorization\AccessDeniedHandlerInterface;
use Twig\Environment;

final readonly class CarAccessDeniedHandler implements AccessDeniedHandlerInterface
{
    public function __construct(private Environment $twig)
    {
    }

    public function handle(Request $request, AccessDeniedException $accessDeniedException): ?Response
    {
        $route = $request->attributes->getString('_route');
        if (!str_starts_with($route, 'app_car_') && !str_starts_with($route, 'app_record_')) {
            return null;
        }

        // Не выводим трассировку с данными формы даже при включённой отладке.
        return new Response($this->twig->render('car/denied.html.twig'), Response::HTTP_FORBIDDEN);
    }
}
