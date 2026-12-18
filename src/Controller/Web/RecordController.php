<?php

declare(strict_types=1);

namespace App\Controller\Web;

use App\Entity\Car;
use App\Entity\Record;
use App\Form\RecordType;
use App\Security\CarVoter;
use App\Service\RecordService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route(name: 'app_record_', requirements: ['id' => '\d{1,10}'])]
final class RecordController extends AbstractController
{
    public function __construct(private readonly RecordService $service)
    {
    }

    #[Route('/cars/{id}/records/new', name: 'new', methods: ['GET', 'POST'])]
    #[IsGranted(CarVoter::ACCESS, 'car')]
    public function create(Request $request, Car $car): Response
    {
        return $this->recordForm($request, $car);
    }

    #[Route('/records/{id}/edit', name: 'edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, Record $record): Response
    {
        $car = $record->getCar();
        $this->denyAccessUnlessGranted(CarVoter::ACCESS, $car);

        return $this->recordForm($request, $car, $record);
    }

    #[Route('/records/{id}/delete', name: 'delete', methods: ['POST'])]
    public function delete(Request $request, Record $record): Response
    {
        $car = $record->getCar();
        $this->denyAccessUnlessGranted(CarVoter::ACCESS, $car);
        $token = $request->request->all()['_token'] ?? null;
        $key = 'delete_record_' . $record->getId() . '_' . $record->getMileage();
        if (!is_string($token) || !$this->isCsrfTokenValid($key, $token)) {
            throw $this->createAccessDeniedException();
        }

        if ($this->service->delete($record)) {
            $this->addFlash('success', 'Запись удалена.');
        } else {
            $this->addFlash('danger', 'Запись уже изменилась. Проверьте историю.');
        }

        return $this->redirectToRoute('app_car_show', ['id' => $car->getId()], Response::HTTP_SEE_OTHER);
    }

    private function recordForm(Request $request, Car $car, ?Record $record = null): Response
    {
        // Форма работает с копией значений. Токен правки привязан к показанию при открытии.
        $key = $record === null
            ? 'record_new_' . $car->getId()
            : 'record_' . $record->getId() . '_' . $record->getMileage();
        $form = $this->createForm(RecordType::class, RecordType::initialData($car, $record), [
            'csrf_token_id' => $key,
        ]);
        $form->handleRequest($request);
        if ($request->isMethod('POST') && !$form->isSubmitted()) {
            $form->submit([]);
        }

        if ($form->isSubmitted() && $form->isValid()) {
            $errors = $this->service->save($car, $form->getData(), $record);
            if ($errors === []) {
                $this->addFlash('success', $record === null ? 'Запись добавлена.' : 'Запись изменена.');

                return $this->redirectToRoute('app_car_show', ['id' => $car->getId()], Response::HTTP_SEE_OTHER);
            }

            foreach ($errors as $field => $message) {
                $form->get($field)->addError(new FormError($message));
            }
        }

        $date = $form->get('date')->getData();

        return $this->render('record/form.html.twig', [
            'form' => $form,
            'car' => $car,
            'record' => $record,
            'beforePurchase' => $date !== null && $car->isBeforePurchase($date),
        ]);
    }
}
