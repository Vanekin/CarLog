<?php

declare(strict_types=1);

namespace App\Controller\Web;

use App\Form\RegistrationType;
use App\Service\UserRegistrationService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

final class SecurityController extends AbstractController
{
    public function __construct(
        private readonly UserRegistrationService $registration,
        private readonly AuthenticationUtils $authentication,
    ) {
    }

    #[Route('/register', name: 'app_register', methods: ['GET', 'POST'])]
    public function register(Request $request): Response
    {
        if ($this->getUser() !== null) {
            return $this->redirectToRoute('app_home');
        }

        $form = $this->createForm(RegistrationType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            $user = $this->registration->register($data['name'], $data['email'], $data['password']);
            if ($user !== null) {
                $this->addFlash('success', 'Регистрация прошла успешно. Войдите в свой аккаунт.');

                return $this->redirectToRoute('app_login', status: Response::HTTP_SEE_OTHER);
            }

            $form->get('email')->addError(new FormError('Этот адрес уже зарегистрирован.'));
        }

        return $this->render('security/register.html.twig', ['form' => $form]);
    }

    #[Route('/login', name: 'app_login', methods: ['GET', 'POST'])]
    public function login(): Response
    {
        if ($this->getUser() !== null) {
            return $this->redirectToRoute('app_home');
        }

        return $this->render('security/login.html.twig', [
            'email' => $this->authentication->getLastUsername(),
            'failed' => $this->authentication->getLastAuthenticationError() !== null,
        ]);
    }
}
