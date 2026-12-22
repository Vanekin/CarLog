<?php

declare(strict_types=1);

namespace App\Controller\Web;

use App\Entity\Car;
use App\Entity\Reminder;
use App\Form\ReminderType;
use App\Repository\ReminderRepository;
use App\Security\CarVoter;
use App\Service\ReminderRules;
use App\Service\ReminderService;
use DateTimeImmutable;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route(name: 'app_reminder_', requirements: ['id' => '\d{1,10}'])]
final class ReminderController extends AbstractController
{
    public function __construct(
        private readonly ReminderService $service,
        private readonly ReminderRepository $reminders,
    ) {
    }

    #[Route('/cars/{id}/reminders', name: 'index', methods: ['GET'])]
    #[IsGranted(CarVoter::ACCESS, 'car')]
    public function index(Request $request, Car $car): Response
    {
        if (!$car->getOwner()->isVerified()) {
            return $this->render('reminder/verification_required.html.twig', ['car' => $car]);
        }
        $page = filter_var($request->query->all()['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1;
        $list = $this->reminders->page($car, $page);
        $today = new DateTimeImmutable('today');
        $remaining = [];
        foreach ($list['items'] as $item) {
            if (in_array($item->getStatus()->value, ['PENDING', 'QUEUED'], true)) {
                $remaining[$item->getId()] = ReminderRules::remaining(
                    $today,
                    $car->getCurrentMileage(),
                    $item->getDueDate(),
                    $item->getDueMileage(),
                );
            }
        }

        return $this->render('reminder/index.html.twig', $list + compact('car', 'remaining'));
    }

    #[Route('/cars/{id}/reminders/new', name: 'new', methods: ['GET', 'POST'])]
    #[IsGranted(CarVoter::ACCESS, 'car')]
    public function create(Request $request, Car $car): Response
    {
        return $this->reminderForm($request, $car);
    }

    #[Route('/reminders/{id}/edit', name: 'edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, Reminder $reminder): Response
    {
        $car = $reminder->getCar();
        $this->denyAccessUnlessGranted(CarVoter::ACCESS, $car);

        return $this->reminderForm($request, $car, $reminder);
    }

    #[Route('/reminders/{id}/delete', name: 'delete', methods: ['POST'])]
    public function delete(Request $request, Reminder $reminder): Response
    {
        $car = $reminder->getCar();
        $this->denyAccessUnlessGranted(CarVoter::ACCESS, $car);
        $token = $request->request->all()['_token'] ?? null;
        if (
            !$car->getOwner()->isVerified() || !$reminder->getStatus()->deletable()
            || !is_string($token) || !$this->isCsrfTokenValid('delete_reminder_' . $reminder->getId(), $token)
        ) {
            throw $this->createAccessDeniedException();
        }
        $this->service->delete($reminder);
        $this->addFlash('success', 'Напоминание удалено.');

        return $this->redirectToRoute('app_reminder_index', ['id' => $car->getId()], Response::HTTP_SEE_OTHER);
    }

    private function reminderForm(Request $request, Car $car, ?Reminder $reminder = null): Response
    {
        if (!$car->getOwner()->isVerified() || ($reminder !== null && !$reminder->getStatus()->editable())) {
            throw $this->createAccessDeniedException();
        }
        $data = [];
        if ($reminder !== null) {
            $data = [
                'title' => $reminder->getTitle(),
                'dueDate' => $reminder->getDueDate(),
                'dueMileage' => $reminder->getDueMileage(),
            ];
        } elseif ($request->isMethod('GET') && ($request->query->all()['type'] ?? null) === 'maintenance') {
            $data = $this->service->maintenance($car);
        }
        $form = $this->createForm(ReminderType::class, $data, [
            'csrf_token_id' => $reminder ? 'reminder_edit_' . $reminder->getId() : 'reminder_new_' . $car->getId(),
        ]);
        $form->handleRequest($request);
        if ($request->isMethod('POST') && !$form->isSubmitted()) {
            $form->submit([]);
        }
        if ($form->isSubmitted() && $form->isValid()) {
            $values = $form->getData();
            $errors = $this->service->save(
                $car,
                $values['title'],
                $values['dueDate'] ?? null,
                $values['dueMileage'] ?? null,
                $reminder,
            );
            if ($errors === []) {
                $this->addFlash('success', 'Напоминание сохранено.');

                return $this->redirectToRoute('app_reminder_index', ['id' => $car->getId()], Response::HTTP_SEE_OTHER);
            }
            foreach ($errors as $field => $message) {
                $form->get($field)->addError(new FormError($message));
            }
        }

        return $this->render('reminder/form.html.twig', compact('car', 'form', 'reminder'));
    }
}
