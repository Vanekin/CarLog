<?php

declare(strict_types=1);

namespace App\Controller\Web;

use App\Entity\User;
use App\Service\EmailVerificationService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class EmailVerificationController extends AbstractController
{
    public function __construct(private readonly EmailVerificationService $verification)
    {
    }

    #[Route('/verify/email', name: 'app_verify_email', methods: ['GET'])]
    public function verify(Request $request): Response
    {
        $user = $this->getUser();
        $result = $this->verification->verify($request);
        if ($result === EmailVerificationService::INVALID || $result === EmailVerificationService::EXPIRED) {
            $this->addFlash('warning', $result);
        } elseif ($user instanceof User && $user->getId() !== $request->query->getInt('id')) {
            $this->addFlash('info', 'Ссылка обработана. Ваш аккаунт не изменён.');
        } else {
            $this->addFlash('success', $result);
        }

        $response = $this->redirectToRoute($user instanceof User ? 'app_car_index' : 'app_login');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
