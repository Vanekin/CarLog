<?php

declare(strict_types=1);

namespace App\Controller\Web;

use App\Entity\Car;
use App\Entity\User;
use App\Form\CarType;
use App\Form\MileageType;
use App\Form\RecordFilterType;
use App\Repository\RecordRepository;
use App\Repository\CarRepository;
use App\Security\CarVoter;
use App\Service\CarService;
use App\Service\StatisticsService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/cars', name: 'app_car_', requirements: ['id' => '\d{1,10}'])]
final class CarController extends AbstractController
{
    public function __construct(
        private readonly CarRepository $cars,
        private readonly CarService $service,
        private readonly FormFactoryInterface $forms,
        private readonly RecordRepository $records,
        private readonly StatisticsService $statistics,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(#[CurrentUser] User $user): Response
    {
        $items = [];
        $lastServices = $this->records->garageMaintenance($user);
        foreach ($this->cars->garage($user) as $car) {
            $items[] = [
                'car' => $car,
                'maintenance' => $this->statistics->maintenance($car, $lastServices[$car->getId()] ?? null),
                'distance' => $this->service->ownershipMileage($car),
                'mileage' => $this->mileageForm($car)->createView(),
            ];
        }

        return $this->render('car/index.html.twig', ['items' => $items]);
    }

    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function create(Request $request, #[CurrentUser] User $user): Response
    {
        return $this->detailsForm($request, $user, null);
    }

    #[Route('/{id}', name: 'show', methods: ['GET'])]
    #[IsGranted(CarVoter::ACCESS, 'car')]
    public function show(Request $request, Car $car): Response
    {
        return $this->details($request, $car, $this->mileageForm($car));
    }

    #[Route('/{id}/edit', name: 'edit', methods: ['GET', 'POST'])]
    #[IsGranted(CarVoter::ACCESS, 'car')]
    public function edit(Request $request, #[CurrentUser] User $user, Car $car): Response
    {
        return $this->detailsForm($request, $user, $car);
    }

    #[Route('/{id}/mileage', name: 'mileage', methods: ['POST'])]
    #[IsGranted(CarVoter::ACCESS, 'car')]
    public function mileage(Request $request, Car $car): Response
    {
        $form = $this->mileageForm($car);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($this->service->increaseMileage($car, $form->get('currentMileage')->getData())) {
                $this->addFlash('success', 'Пробег обновлён.');

                return $this->redirectToRoute('app_car_show', ['id' => $car->getId()], Response::HTTP_SEE_OTHER);
            }

            $form->get('currentMileage')->addError(new FormError('Новый пробег должен быть больше текущего.'));
        } elseif (!$form->isSubmitted()) {
            $form->addError(new FormError('Обновите страницу и отправьте форму ещё раз.'));
        }

        return $this->details($request, $car, $form, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    #[Route('/{id}/delete', name: 'delete', methods: ['POST'])]
    #[IsGranted(CarVoter::ACCESS, 'car')]
    public function delete(Request $request, Car $car): Response
    {
        $token = $request->request->all()['_token'] ?? null;
        if (!is_string($token) || !$this->isCsrfTokenValid('delete_' . $car->getId(), $token)) {
            throw $this->createAccessDeniedException('Обновите страницу и повторите удаление.');
        }

        $this->service->delete($car);
        $this->addFlash('success', 'Автомобиль удалён.');

        return $this->redirectToRoute('app_car_index', status: Response::HTTP_SEE_OTHER);
    }

    private function detailsForm(Request $request, User $user, ?Car $car): Response
    {
        $form = $this->createForm(CarType::class, CarType::initialData($car), [
            'csrf_token_id' => $car === null ? 'car_new' : 'car_' . $car->getId() . '_' . $car->getCurrentMileage(),
        ]);
        $form->handleRequest($request);
        if ($request->isMethod('POST') && !$form->isSubmitted()) {
            $form->submit([]);
        }

        if ($form->isSubmitted() && $form->isValid()) {
            $errors = $this->service->save($user, $form->getData(), $car);
            if ($errors === []) {
                $this->addFlash('success', $car === null ? 'Автомобиль добавлен.' : 'Изменения сохранены.');

                return $car === null
                    ? $this->redirectToRoute('app_car_index', status: Response::HTTP_SEE_OTHER)
                    : $this->redirectToRoute('app_car_show', ['id' => $car->getId()], Response::HTTP_SEE_OTHER);
            }

            foreach ($errors as $field => $message) {
                $form->get($field)->addError(new FormError($message));
            }
        }

        return $this->render('car/form.html.twig', ['car' => $car, 'form' => $form]);
    }

    private function mileageForm(Car $car): FormInterface
    {
        $name = 'mileage_' . $car->getId();

        return $this->forms->createNamed($name, MileageType::class, null, [
            'action' => $this->generateUrl('app_car_mileage', ['id' => $car->getId()]),
            'csrf_token_id' => $name,
        ]);
    }

    private function details(Request $request, Car $car, FormInterface $form, int $status = Response::HTTP_OK): Response
    {
        $filters = $this->forms->createNamed('', RecordFilterType::class, null, [
            'action' => $this->generateUrl('app_car_show', ['id' => $car->getId()]),
        ]);
        $query = $request->query->all();
        $filters->submit(array_intersect_key($query, $filters->all()));
        $page = filter_var($query['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1;
        $history = $filters->isValid() ? $this->records->history($car, $page, ...$filters->getData()) : null;

        return $this->render('car/show.html.twig', [
            'filters' => $filters,
            'history' => $history,
            'car' => $car,
            'stats' => $this->statistics->forCar($car),
            'conflicts' => $this->service->hasMileageConflicts($car),
            'mileage' => $form,
            'showErrors' => $status === Response::HTTP_UNPROCESSABLE_ENTITY,
        ], new Response(status: $status));
    }
}
