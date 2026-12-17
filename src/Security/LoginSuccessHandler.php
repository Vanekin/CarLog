<?php

declare(strict_types=1);

namespace App\Security;

use App\Repository\CarRepository;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

final class LoginSuccessHandler implements AuthenticationSuccessHandlerInterface
{
    use TargetPathTrait;

    public function __construct(
        private readonly UrlGeneratorInterface $urls,
        private readonly CarRepository $cars,
        private readonly AccessDecisionManagerInterface $access,
    ) {
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token): RedirectResponse
    {
        $session = $request->getSession();
        $target = $this->getTargetPath($session, 'main');
        $this->removeTargetPath($session, 'main');

        // Используем только локальные страницы из сессии, игнорируя поля POST.
        $path = parse_url($target ?? '', PHP_URL_PATH);
        if ($path === $this->urls->generate('app_car_new')) {
            return new RedirectResponse($path);
        }
        if (is_string($path) && preg_match('~^/cars/([0-9]{1,10})(/edit)?$~D', $path, $parts)) {
            $car = $this->cars->find((int) $parts[1]);
            if ($car !== null && $this->access->decide($token, [CarVoter::ACCESS], $car)) {
                return new RedirectResponse($path);
            }
        }

        return new RedirectResponse($this->urls->generate('app_car_index'));
    }
}
