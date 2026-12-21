<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Form\AdminUserType;
use App\Repository\UserRepository;
use App\Service\UserAdminService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/users', name: 'admin_user_', schemes: ['https'])]
#[IsGranted('ROLE_ADMIN')]
final class UserController extends AbstractController
{
    private const PAGE_SIZE = 25;

    public function __construct(
        private readonly UserRepository $users,
        private readonly UserAdminService $admin,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $page = max(1, $request->query->getInt('page', 1));
        if ($page > intdiv(PHP_INT_MAX, self::PAGE_SIZE)) {
            throw $this->createNotFoundException();
        }
        $users = $this->users->adminPage($page, self::PAGE_SIZE);

        return $this->render('admin/user/index.html.twig', [
            'users' => array_slice($users, 0, self::PAGE_SIZE),
            'page' => $page,
            'hasNext' => count($users) > self::PAGE_SIZE,
        ]);
    }

    #[Route('/{id}/edit', name: 'edit', requirements: ['id' => '\d{1,10}'], methods: ['GET', 'POST'])]
    public function edit(int $id, Request $request): Response
    {
        $user = $id <= 2_147_483_647 ? $this->users->find($id) : null;
        if ($user === null) {
            throw $this->createNotFoundException('Пользователь не найден.');
        }

        $form = $this->createForm(AdminUserType::class, [
            'name' => $user->getName(),
            'email' => $user->getEmail(),
            'verified' => $user->isVerified(),
            'blocked' => $user->isBlocked(),
        ], ['csrf_token_id' => 'admin_user_' . $id]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            $errors = $this->admin->update(
                $user,
                $data['name'],
                $data['email'],
                $data['password'] ?? null,
                $data['verified'],
                $data['blocked'],
            );
            if ($errors === []) {
                $this->addFlash('success', 'Пользователь успешно обновлён');

                return $this->redirectToRoute('admin_user_index', status: Response::HTTP_SEE_OTHER);
            }
            foreach ($errors as $field => $message) {
                $target = $field === '' ? $form : $form->get($field);
                $target->addError(new FormError($message));
            }
        }

        return $this->render('admin/user/edit.html.twig', ['form' => $form]);
    }
}
