<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Car;
use App\Security\CarVoter;
use App\Service\CarService;
use App\Service\StatisticsService;
use DateTimeImmutable;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
final readonly class StatisticsController
{
    public function __construct(private StatisticsService $statistics, private CarService $cars)
    {
    }

    #[Route('/api/cars/{id}/stats', name: 'api_car_stats', requirements: ['id' => '\d{1,10}'], methods: ['GET'])]
    #[IsGranted(CarVoter::ACCESS, 'car')]
    public function __invoke(Car $car): JsonResponse
    {
        return new JsonResponse($this->statistics->forCar($car) + [
            'car' => [
                'id' => $car->getId(),
                'initialMileage' => $car->getInitialMileage(),
                'currentMileage' => $car->getCurrentMileage(),
                'hasMileageConflict' => $this->cars->hasMileageConflicts($car),
            ],
            'monthlyExpenses' => $this->statistics->monthlyExpenses($car, new DateTimeImmutable('today')),
        ]);
    }
}
